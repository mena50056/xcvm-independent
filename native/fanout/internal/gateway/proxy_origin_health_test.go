package gateway

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

const probePath = "/.well-known/horus-proxy-origin"

func TestProxyOriginHealthRequiresRegisteredTransportPeer(t *testing.T) {
	nonce, revision := strings.Repeat("a", 32), strings.Repeat("b", 64)
	for _, tc := range []struct {
		name string
		edit func(map[string]any, *http.Request)
		want int
	}{
		{"registered enabled proxy", nil, 200},
		{"registered IPv6 proxy", func(p map[string]any, r *http.Request) {
			p["proxy_origins"] = map[string][]int{"2001:db8::90": {3}}
			r.RemoteAddr = "[2001:db8::90]:54321"
		}, 200},
		{"registered IPv4 mapped peer", func(_ map[string]any, r *http.Request) { r.RemoteAddr = "[::ffff:192.0.2.90]:54321" }, 200},
		{"direct client", func(_ map[string]any, r *http.Request) { r.RemoteAddr = "198.51.100.7:12345" }, 404},
		{"forwarded spoof", func(_ map[string]any, r *http.Request) {
			r.RemoteAddr = "198.51.100.7:12345"
			r.Header.Set("X-Forwarded-For", "192.0.2.90")
			r.Header.Set("X-XC-Client-IP", "192.0.2.90")
			r.Header.Set("X-Real-IP", "192.0.2.90")
		}, 404},
		{"proxy may forward a viewer", func(_ map[string]any, r *http.Request) {
			r.Header.Set("X-Forwarded-For", "198.51.100.7")
			r.Header.Set("X-XC-Client-IP", "198.51.100.7")
		}, 200},
		{"disabled or unregistered proxy", func(p map[string]any, _ *http.Request) { p["proxy_origins"] = map[string][]int{} }, 404},
		{"policy predates projection", func(p map[string]any, _ *http.Request) { delete(p, "proxy_origins") }, 404},
		{"wrong selected origin", func(p map[string]any, _ *http.Request) { p["proxy_origins"] = map[string][]int{"192.0.2.90": {4}} }, 404},
		{"no selected origins", func(p map[string]any, _ *http.Request) { p["proxy_origins"] = map[string][]int{"192.0.2.90": {}} }, 404},
		{"stale policy", func(p map[string]any, _ *http.Request) { p["written_at"] = time.Now().Unix() - StaleAfter - 10 }, 404},
		{"fenced lease", func(p map[string]any, _ *http.Request) { p["serve_until"] = time.Now().Unix() - 1 }, 404},
		{"missing origin identity", func(p map[string]any, _ *http.Request) { p["server_id"] = 0 }, 404},
		{"invalid transport peer", func(_ map[string]any, r *http.Request) { r.RemoteAddr = "proxy.example.test:443" }, 404},
		{"POST", func(_ map[string]any, r *http.Request) { r.Method = http.MethodPost }, 404},
		{"HEAD", func(_ map[string]any, r *http.Request) { r.Method = http.MethodHead }, 404},
		{"missing nonce", func(_ map[string]any, r *http.Request) { r.URL.RawQuery = "" }, 404},
		{"short nonce", func(_ map[string]any, r *http.Request) { r.URL.RawQuery = "nonce=abcd" }, 404},
		{"uppercase nonce", func(_ map[string]any, r *http.Request) { r.URL.RawQuery = "nonce=" + strings.Repeat("A", 32) }, 404},
		{"duplicate nonce", func(_ map[string]any, r *http.Request) { r.URL.RawQuery += "&nonce=" + nonce }, 404},
		{"bad query encoding", func(_ map[string]any, r *http.Request) { r.URL.RawQuery += "&broken=%ZZ" }, 404},
		{"missing revision", func(_ map[string]any, r *http.Request) { r.Header.Del("X-Horus-Proxy-Revision") }, 404},
		{"short revision", func(_ map[string]any, r *http.Request) { r.Header.Set("X-Horus-Proxy-Revision", "abc") }, 404},
		{"uppercase revision", func(_ map[string]any, r *http.Request) {
			r.Header.Set("X-Horus-Proxy-Revision", strings.Repeat("B", 64))
		}, 404},
		{"duplicate revision", func(_ map[string]any, r *http.Request) { r.Header.Add("X-Horus-Proxy-Revision", revision) }, 404},
	} {
		t.Run(tc.name, func(t *testing.T) {
			r := httptest.NewRequest(http.MethodGet, probePath+"?nonce="+nonce, nil)
			r.RemoteAddr = "192.0.2.90:12345"
			r.Header.Set("X-Horus-Proxy-Revision", revision)
			file := writeServePolicy(t, t.TempDir(), "off", func(p map[string]any) {
				p["serve_only"] = true
				p["proxy_origins"] = map[string][]int{"192.0.2.90": {3, 4}}
				if tc.edit != nil {
					tc.edit(p, r)
				}
			})
			s := NewServer(file, nil, nil) // No PHP, stream handler or agent exists.
			w := httptest.NewRecorder()
			s.ServeHTTP(w, r)
			if w.Code != tc.want {
				t.Fatalf("status=%d, want%d: %s", w.Code, tc.want, w.Body.String())
			}
			if w.Header().Get("Cache-Control") != "no-store" || w.Header().Get("X-Content-Type-Options") != "nosniff" {
				t.Fatal("diagnostic response may be cached or sniffed")
			}
			if tc.want == 200 {
				var got struct {
					Protocol string `json:"protocol"`
					OriginID int    `json:"origin_id"`
					Nonce    string `json:"nonce"`
					Revision string `json:"revision"`
				}
				if err := json.Unmarshal(w.Body.Bytes(), &got); err != nil {
					t.Fatal(err)
				}
				if got.Protocol != "horus-origin-v1" || got.OriginID != 3 || got.Nonce != nonce || got.Revision != revision {
					t.Fatalf("wrong origin proof: %+v", got)
				}
			} else if w.Body.Len() != 0 {
				t.Fatal("denial exposed a diagnostic payload")
			}
			if len(s.Stats()) != 0 {
				t.Fatal("diagnostic touched viewer or stream judgement")
			}
		})
	}
}

func TestProxyOriginHealthMissingPolicyDoesNotDefer(t *testing.T) {
	s := NewServer(t.TempDir()+"/missing.json", nil, nil)
	r := httptest.NewRequest(http.MethodGet, probePath+"?nonce="+strings.Repeat("a", 32), nil)
	r.RemoteAddr = "192.0.2.90:12345"
	r.Header.Set("X-Horus-Proxy-Revision", strings.Repeat("b", 64))
	w := httptest.NewRecorder()
	s.ServeHTTP(w, r)
	if w.Code != 404 || w.Header().Get("X-Accel-Redirect") != "" {
		t.Fatalf("missing policy did not fail closed: %d %+v", w.Code, w.Header())
	}
}
