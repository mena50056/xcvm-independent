package main

import (
	"bufio"
	"encoding/binary"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"
)

const testKey = "0123456789abcdef01234567"
const testSecret = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"

func fixture(t *testing.T) *server {
	t.Helper()
	root := t.TempDir()
	dir := filepath.Join(root, "ui-runtime")
	os.MkdirAll(dir, 0700)
	data, _ := json.Marshal(map[string]grant{testKey: {Enabled: true, Secret: testSecret, Origin: "https://ui.example", Peers: []string{"192.0.2.10"}, Capabilities: []string{"ui.application"}}})
	os.WriteFile(filepath.Join(dir, "grants.json"), data, 0600)
	return &server{root: root, state: root, php: "php", capacity: make(chan struct{}, 1), now: time.Now}
}
func request(s *server, nonce string) *http.Request {
	r := httptest.NewRequest("GET", bridgePath, nil)
	r.RemoteAddr = "127.0.0.1:12345"
	stamp := strconv.FormatInt(s.now().Unix(), 10)
	session := strings.Repeat("a", 64)
	values := map[string]string{"Upgrade": upgradeProtocol, "Connection": "keep-alive, Upgrade", "X-Horus-Key": testKey, "X-Horus-Time": stamp, "X-Horus-Nonce": nonce, "X-Horus-Client": "198.51.100.12", "X-Horus-Session": session, "X-Horus-Origin": "https://ui.example", "X-Horus-Transport-Peer": "192.0.2.10"}
	for key, value := range values {
		r.Header.Set(key, value)
	}
	r.Header.Set("X-Horus-Signature", signed(testSecret, testKey, stamp, nonce, "198.51.100.12", session, "https://ui.example"))
	return r
}
func TestPrivateIdentityAndReplay(t *testing.T) {
	s := fixture(t)
	r := request(s, strings.Repeat("b", 32))
	if _, err := s.authenticate(r); err != nil {
		t.Fatal(err)
	}
	if _, err := s.authenticate(r); err == nil {
		t.Fatal("replay accepted")
	}
}
func TestTamperingAndTransportPeerFailBeforeWorker(t *testing.T) {
	for _, header := range []string{"X-Horus-Key", "X-Horus-Client", "X-Horus-Session", "X-Horus-Origin", "X-Horus-Transport-Peer", "X-Horus-Signature", "Upgrade"} {
		t.Run(header, func(t *testing.T) {
			s := fixture(t)
			r := request(s, strings.Repeat("c", 32))
			r.Header.Set(header, "forged")
			w := httptest.NewRecorder()
			s.ServeHTTP(w, r)
			if w.Code != 403 {
				t.Fatalf("got %d", w.Code)
			}
		})
	}
	s := fixture(t)
	r := request(s, strings.Repeat("c", 32))
	r.RemoteAddr = "198.51.100.5:22"
	if _, e := s.authenticate(r); e == nil {
		t.Fatal("non-loopback caller accepted")
	}
	r = request(s, strings.Repeat("c", 32))
	r.Header.Add("X-Horus-Key", testKey)
	if _, e := s.authenticate(r); e == nil {
		t.Fatal("duplicate identity header accepted")
	}
}
func TestExpiryRevocationAndPrivateConfiguration(t *testing.T) {
	for _, modify := range []func(*grant){func(g *grant) { g.Enabled = false }, func(g *grant) { g.Expires = time.Now().Unix() - 1 }, func(g *grant) { g.Capabilities = nil }} {
		s := fixture(t)
		file := filepath.Join(s.state, "ui-runtime", "grants.json")
		data, _ := os.ReadFile(file)
		grants := map[string]grant{}
		json.Unmarshal(data, &grants)
		g := grants[testKey]
		modify(&g)
		grants[testKey] = g
		data, _ = json.Marshal(grants)
		os.WriteFile(file, data, 0600)
		if _, e := s.authenticate(request(s, strings.Repeat("d", 32))); e == nil {
			t.Fatal("revoked grant accepted")
		}
	}
	s := fixture(t)
	os.Chmod(filepath.Join(s.state, "ui-runtime", "grants.json"), 0644)
	if _, e := s.authenticate(request(s, strings.Repeat("d", 32))); e == nil {
		t.Fatal("public credentials accepted")
	}
}
func TestDuplexWorkerUsesNativeFraming(t *testing.T) {
	php, err := exec.LookPath("php")
	if err != nil {
		t.Skip("PHP CLI required")
	}
	s := fixture(t)
	s.php = php
	dir := filepath.Join(s.root, "runtime", "ui-main")
	os.MkdirAll(dir, 0700)
	os.WriteFile(filepath.Join(s.root, "php.ini"), []byte("display_errors=stderr\n"), 0600)
	worker := `<?php $h=fread(STDIN,4);$n=unpack('N',$h)[1];$x='';while(strlen($x)<$n)$x.=fread(STDIN,$n-strlen($x));fwrite(STDOUT,pack('N',strlen($x)).$x);`
	os.WriteFile(filepath.Join(dir, "worker.php"), []byte(worker), 0600)
	httpServer := httptest.NewServer(s)
	defer httpServer.Close()
	address := strings.TrimPrefix(httpServer.URL, "http://")
	conn, e := net.Dial("tcp", address)
	if e != nil {
		t.Fatal(e)
	}
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(10 * time.Second))
	r := request(s, strings.Repeat("e", 32))
	r.URL.Scheme = ""
	r.URL.Host = ""
	r.Host = address
	if e = r.Write(conn); e != nil {
		t.Fatal(e)
	}
	reader := bufio.NewReader(conn)
	response, e := http.ReadResponse(reader, r)
	if e != nil {
		t.Fatal(e)
	}
	if response.StatusCode != 101 {
		t.Fatalf("status %d", response.StatusCode)
	}
	payload := []byte(`{"id":"one","operation":"health"}`)
	header := make([]byte, 4)
	binary.BigEndian.PutUint32(header, uint32(len(payload)))
	conn.Write(header)
	conn.Write(payload)
	if _, e = io.ReadFull(reader, header); e != nil {
		t.Fatal(e)
	}
	result := make([]byte, binary.BigEndian.Uint32(header))
	if _, e = io.ReadFull(reader, result); e != nil {
		t.Fatal(e)
	}
	if string(result) != string(payload) {
		t.Fatal("duplex data changed")
	}
}
