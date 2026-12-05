package front

import (
	"encoding/json"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/Vateron-Media/XC_VM_Fanout/internal/gateway"
)

// Exercise the public native front and real gateway together, without a PHP
// backend. A registered proxy may forward a viewer, but that viewer cannot
// impersonate the proxy by copying headers (even from a trusted CDN range).
func TestProxyOriginProbeOnNativeOnlyFront(t *testing.T) {
	file := filepath.Join(t.TempDir(), "policy.json")
	doc := map[string]any{"v": 1, "server_id": 2, "written_at": time.Now().Unix(), "serve_only": true, "proxy_origins": map[string][]int{"192.0.2.90": {1, 2}}}
	b, _ := json.Marshal(doc)
	if err := os.WriteFile(file, b, 0o600); err != nil {
		t.Fatal(err)
	}
	trusted := LoadTrustedProxies()
	trusted.add("198.51.100.0/24")
	f := NewServer(gateway.NewServer(file, nil, nil), nil, "", trusted)
	for _, tc := range []struct {
		name, peer, method, forwarded string
		want                          int
	}{
		{"real proxy", "192.0.2.90:40000", "GET", "198.51.100.7", 200},
		{"direct spoof", "203.0.113.5:40000", "GET", "192.0.2.90", 404},
		{"trusted CDN spoof", "198.51.100.5:40000", "GET", "192.0.2.90", 404},
		{"POST", "192.0.2.90:40000", "POST", "", 404},
		{"HEAD", "192.0.2.90:40000", "HEAD", "", 404},
		{"DELETE", "192.0.2.90:40000", "DELETE", "", 404},
	} {
		t.Run(tc.name, func(t *testing.T) {
			r := httptest.NewRequest(tc.method, "/.well-known/horus-proxy-origin?nonce="+strings.Repeat("a", 32), nil)
			r.RemoteAddr = tc.peer
			r.Header.Set("X-Horus-Proxy-Revision", strings.Repeat("b", 64))
			r.Header.Set("X-Forwarded-For", tc.forwarded)
			r.Header.Set("X-Real-IP", tc.forwarded)
			r.Header.Set("X-XC-Client-IP", tc.forwarded)
			w := httptest.NewRecorder()
			f.ServeHTTP(w, r)
			if w.Code != tc.want {
				t.Fatalf("status=%d, want%d: %s", w.Code, tc.want, w.Body.String())
			}
			if tc.want == 200 {
				var got map[string]any
				if err := json.Unmarshal(w.Body.Bytes(), &got); err != nil {
					t.Fatal(err)
				}
				if got["protocol"] != "horus-origin-v1" || got["origin_id"] != float64(2) {
					t.Fatalf("wrong native origin: %+v", got)
				}
			}
		})
	}
}
