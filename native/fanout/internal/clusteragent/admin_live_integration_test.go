package clusteragent

import (
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/Vateron-Media/XC_VM_Fanout/internal/server"
	"github.com/Vateron-Media/XC_VM_Fanout/internal/tsfixture"
)

// Exercise the real fanout muxes: a combined mock masks sending media requests
// to the control socket, which answers /streams but deliberately 404s /hls.
func TestAdminLiveRealFanoutSeparateSockets(t *testing.T) {
	manager := server.NewManager(1<<20, 20000, 2, 6, time.Second)
	stream := manager.GetOrCreate("42")
	stream.Publish(tsfixture.PAT(0x100))
	stream.Publish(tsfixture.PMT(0x100, 0x101))
	for _, sec := range []int64{0, 2, 4} {
		stream.Publish(tsfixture.Keyframe(0x101, sec*90000))
	}
	dir, err := os.MkdirTemp("", "preview-sockets-")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	serve := func(name string, handler http.Handler) string {
		sock := filepath.Join(dir, name)
		listener, err := net.Listen("unix", sock)
		if err != nil {
			t.Fatal(err)
		}
		srv := &http.Server{Handler: handler}
		go srv.Serve(listener)
		t.Cleanup(func() { srv.Close() })
		return sock
	}
	rig := newLiveRig(t, &liveFanout{id: "42"})
	rig.a.FanoutCtl = serve("control.sock", manager.ControlHandler())
	rig.a.FanoutSock = serve("http.sock", manager.ClientHandler())
	rig.writeStream(t, 0)
	response := httptest.NewRecorder()
	rig.a.serveAdminLive(response, rig.uitokenReq(t, 42, ""))
	if response.Code != 200 || !strings.HasPrefix(response.Body.String(), "#EXTM3U") {
		t.Fatalf("preview from external producer: status %d, body %s", response.Code, response.Body.String())
	}
	var segment string
	for _, line := range strings.Split(response.Body.String(), "\n") {
		if strings.HasPrefix(line, "/admin/live?") {
			segment = line
			break
		}
	}
	if segment == "" {
		t.Fatal("no scoped segment in playlist")
	}
	request := httptest.NewRequest(http.MethodGet, segment, nil)
	request.Header.Set("X-XC-Client-IP", rig.clientIP)
	response = httptest.NewRecorder()
	rig.a.serveAdminLive(response, request)
	data, _ := io.ReadAll(response.Result().Body)
	if response.Code != 200 || len(data) == 0 || data[0] != 0x47 {
		t.Fatalf("segment: status %d, bytes %d", response.Code, len(data))
	}
}
