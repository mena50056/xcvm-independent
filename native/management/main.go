// Horus private application backplane. It never serves a graphical page.
package main

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

const bridgePath = "/horus-connect/v2/runtime"
const upgradeProtocol = "horus-ui-core-v1"

var hex24 = regexp.MustCompile(`^[a-f0-9]{24}$`)
var hex32 = regexp.MustCompile(`^[a-f0-9]{32}$`)
var hex64 = regexp.MustCompile(`^[a-f0-9]{64}$`)

type grant struct {
	Enabled      bool     `json:"enabled"`
	Secret       string   `json:"secret"`
	Expires      int64    `json:"expires"`
	Origin       string   `json:"origin"`
	Peers        []string `json:"peers"`
	Capabilities []string `json:"capabilities"`
}
type identity struct{ Key, Client, Session string }
type server struct {
	state, root, php string
	capacity         chan struct{}
	workers          sync.WaitGroup
	now              func() time.Time
	sweepMu          sync.Mutex
	swept            map[string]int64
	lifeMu           sync.Mutex
	closing          bool
}

func privateFile(path string) ([]byte, error) {
	info, err := os.Lstat(path)
	if err != nil {
		return nil, err
	}
	if !info.Mode().IsRegular() || info.Mode().Perm()&0077 != 0 {
		return nil, errors.New("private regular config required")
	}
	return os.ReadFile(path)
}
func contains(values []string, wanted string) bool {
	for _, value := range values {
		if value == wanted {
			return true
		}
	}
	return false
}
func signed(secret, id, stamp, nonce, client, session, origin string) string {
	mac := hmac.New(sha256.New, []byte(secret))
	io.WriteString(mac, strings.Join([]string{"HORUS-UI-CORE-V1", "GET", bridgePath, id, stamp, nonce, client, session, origin}, "\n"))
	return hex.EncodeToString(mac.Sum(nil))
}
func one(r *http.Request, name string) string {
	values := r.Header.Values(name)
	if len(values) != 1 || len(values[0]) > 512 {
		return ""
	}
	return values[0]
}
func (s *server) authenticate(r *http.Request) (identity, error) {
	var empty identity
	if r.Method != "GET" || r.URL.Path != bridgePath || r.URL.RawQuery != "" || r.ProtoMajor != 1 {
		return empty, errors.New("invalid route")
	}
	if !strings.EqualFold(one(r, "Upgrade"), upgradeProtocol) {
		return empty, errors.New("upgrade required")
	}
	connection := strings.ToLower(r.Header.Get("Connection"))
	if !contains(strings.Split(strings.ReplaceAll(connection, " ", ""), ","), "upgrade") {
		return empty, errors.New("upgrade required")
	}
	peer, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil || net.ParseIP(peer) == nil || !net.ParseIP(peer).IsLoopback() {
		return empty, errors.New("local TLS relay required")
	}
	id, stamp, nonce := one(r, "X-Horus-Key"), one(r, "X-Horus-Time"), one(r, "X-Horus-Nonce")
	client, session, signature := one(r, "X-Horus-Client"), one(r, "X-Horus-Session"), one(r, "X-Horus-Signature")
	origin, remote := one(r, "X-Horus-Origin"), one(r, "X-Horus-Transport-Peer")
	when, err := strconv.ParseInt(stamp, 10, 64)
	if err != nil || !hex24.MatchString(id) || !hex32.MatchString(nonce) || !hex64.MatchString(session) || !hex64.MatchString(signature) || net.ParseIP(client) == nil || net.ParseIP(remote) == nil {
		return empty, errors.New("invalid identity")
	}
	now := s.now().Unix()
	if when < now-300 || when > now+300 {
		return empty, errors.New("stale identity")
	}
	data, err := privateFile(filepath.Join(s.state, "ui-runtime", "grants.json"))
	if err != nil {
		return empty, err
	}
	grants := map[string]grant{}
	if json.Unmarshal(data, &grants) != nil {
		return empty, errors.New("invalid grant config")
	}
	g, ok := grants[id]
	if !ok || !g.Enabled || !hex64.MatchString(g.Secret) || (g.Expires != 0 && g.Expires <= now) || origin != g.Origin || !contains(g.Peers, remote) || !contains(g.Capabilities, "ui.application") {
		return empty, errors.New("grant denied")
	}
	expected := signed(g.Secret, id, stamp, nonce, client, session, origin)
	if !hmac.Equal([]byte(signature), []byte(expected)) {
		return empty, errors.New("signature denied")
	}
	dir := filepath.Join(s.state, "ui-runtime", "nonces", id)
	if err = os.MkdirAll(dir, 0700); err != nil {
		return empty, err
	}
	file, err := os.OpenFile(filepath.Join(dir, nonce), os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0600)
	if err != nil {
		return empty, errors.New("nonce already consumed")
	}
	file.Close()
	s.sweepMu.Lock()
	if s.swept == nil {
		s.swept = make(map[string]int64)
	}
	shouldSweep := now-s.swept[id] >= 60
	if shouldSweep {
		s.swept[id] = now
	}
	s.sweepMu.Unlock()
	if shouldSweep {
		s.sweepNonces(dir, now)
	}
	return identity{Key: id, Client: client, Session: session}, nil
}
func (s *server) sweepNonces(dir string, now int64) {
	entries, _ := os.ReadDir(dir)
	for _, entry := range entries {
		if hex32.MatchString(entry.Name()) {
			info, e := entry.Info()
			if e == nil && info.ModTime().Unix() < now-600 {
				os.Remove(filepath.Join(dir, entry.Name()))
			}
		}
	}
}
func (s *server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	s.lifeMu.Lock()
	if s.closing {
		s.lifeMu.Unlock()
		http.Error(w, "Management is stopping.", 503)
		return
	}
	s.workers.Add(1)
	s.lifeMu.Unlock()
	defer s.workers.Done()
	w.Header().Set("Cache-Control", "no-store")
	w.Header().Set("X-Content-Type-Options", "nosniff")
	id, err := s.authenticate(r)
	if err != nil {
		http.Error(w, "Management link denied.", http.StatusForbidden)
		return
	}
	select {
	case s.capacity <- struct{}{}:
	default:
		http.Error(w, "Management capacity reached.", http.StatusServiceUnavailable)
		return
	}
	defer func() { <-s.capacity }()
	hijacker, ok := w.(http.Hijacker)
	if !ok {
		http.Error(w, "Upgrade unavailable.", 500)
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), 300*time.Second)
	defer cancel()
	worker := exec.CommandContext(ctx, s.php, "-c", filepath.Join(s.root, "php.ini"), filepath.Join(s.root, "runtime", "ui-main", "worker.php"))
	worker.Dir = s.root
	worker.Env = append(os.Environ(), "PHP_INI_SCAN_DIR=", "PHPRC="+filepath.Join(s.root, "php.ini"), "XCVM_LAB_STATE="+s.state, "HORUS_UI_GRANT="+id.Key, "HORUS_UI_CLIENT="+id.Client, "HORUS_UI_SESSION="+id.Session)
	stdin, e := worker.StdinPipe()
	if e != nil {
		http.Error(w, "Worker unavailable.", 503)
		return
	}
	stdout, e := worker.StdoutPipe()
	if e != nil {
		stdin.Close()
		http.Error(w, "Worker unavailable.", 503)
		return
	}
	worker.Stderr = os.Stderr
	if e = worker.Start(); e != nil {
		stdin.Close()
		http.Error(w, "Worker unavailable.", 503)
		return
	}
	conn, rw, e := hijacker.Hijack()
	if e != nil {
		stdin.Close()
		worker.Wait()
		return
	}
	defer conn.Close()
	fmt.Fprintf(rw, "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: %s\r\nCache-Control: no-store\r\n\r\n", upgradeProtocol)
	if rw.Flush() != nil {
		stdin.Close()
	}
	conn.SetDeadline(time.Now().Add(300 * time.Second))
	go func() { io.Copy(stdin, rw.Reader); stdin.Close() }()
	// Finish an in-flight operation after a lost UI connection; never retry it.
	io.Copy(conn, stdout)
	io.Copy(io.Discard, stdout)
	stdin.Close()
	if err = worker.Wait(); err != nil {
		log.Printf("UI data worker ended grant=%s status=%v", id.Key[:8], err)
	}
}

func main() {
	state := flag.String("state", "", "Private MAIN state")
	root := flag.String("root", "/opt/horus_xc", "MAIN deployment root")
	php := flag.String("php", "/opt/horus_xc/panel/src/bin/php/bin/php", "MAIN PHP executable")
	listen := flag.String("listen", "127.0.0.1:19081", "Loopback listener behind MAIN HTTPS")
	limit := flag.Int("max-workers", 16, "Maximum private data workers")
	flag.Parse()
	host, _, err := net.SplitHostPort(*listen)
	if err != nil || net.ParseIP(host) == nil || !net.ParseIP(host).IsLoopback() || !filepath.IsAbs(*state) || !filepath.IsAbs(*root) || !filepath.IsAbs(*php) || *limit < 1 || *limit > 64 {
		log.Fatal("Use absolute paths, loopback listener and 1..64 workers")
	}
	s := &server{state: *state, root: *root, php: *php, capacity: make(chan struct{}, *limit), now: time.Now}
	httpServer := &http.Server{Addr: *listen, Handler: s, ReadHeaderTimeout: 5 * time.Second, MaxHeaderBytes: 8192}
	stop := make(chan os.Signal, 1)
	signal.Notify(stop, syscall.SIGTERM, syscall.SIGINT)
	go func() { <-stop; s.lifeMu.Lock(); s.closing = true; s.lifeMu.Unlock(); httpServer.Close() }()
	if err = httpServer.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
		log.Fatal(err)
	}
	s.workers.Wait()
}
