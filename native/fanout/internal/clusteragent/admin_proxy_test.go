package clusteragent

import (
	"fmt"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"
)

func TestAdminPreviewProxyIPRequiresAssignedEnabledEdge(t *testing.T) {
	rig := newLiveRig(t, &liveFanout{id: "42", hasData: true, playlist: []byte("#EXTM3U\n#EXTINF:6,\n1.ts\n")})
	rig.writeStream(t, 0)
	for _, test := range []struct {
		name, parents, peer, forwarded string
		enabled, kind, want            int
	}{
		{"assigned", `"[3]"`, "192.0.2.9", rig.clientIP, 1, 1, 200},
		{"array parents", `[3]`, "192.0.2.9", rig.clientIP, 1, 1, 200},
		{"untrusted peer", `"[3]"`, "192.0.2.88", rig.clientIP, 1, 1, 404},
		{"unassigned", `"[8]"`, "192.0.2.9", rig.clientIP, 1, 1, 404},
		{"disabled", `"[3]"`, "192.0.2.9", rig.clientIP, 0, 1, 404},
		{"ordinary server", `"[3]"`, "192.0.2.9", rig.clientIP, 1, 0, 404},
		{"wrong client IP", `"[3]"`, "192.0.2.9", "203.0.113.98", 1, 1, 404},
		{"malformed IP", `"[3]"`, "192.0.2.9", "127.0.0.1, 203.0.113.9", 1, 1, 404},
		{"invalid parent JSON", `"broken"`, "192.0.2.9", rig.clientIP, 1, 1, 404},
	} {
		t.Run(test.name, func(t *testing.T) {
			doc := fmt.Sprintf(`{"data":{"servers":[{"id":9,"server_type":%d,"enabled":%d,"server_ip":"192.0.2.9","private_ip":"","parent_id":%s}]}}`, test.kind, test.enabled, test.parents)
			if err := os.WriteFile(filepath.Join(rig.dir, "servers.json"), []byte(doc), 0600); err != nil {
				t.Fatal(err)
			}
			request := rig.uitokenReq(t, 42, "")
			request.Header.Set("X-XC-Client-IP", test.peer)
			request.Header.Set("X-Real-IP", test.forwarded)
			response := httptest.NewRecorder()
			rig.a.serveAdminLive(response, request)
			if response.Code != test.want {
				t.Fatalf("status %d, want %d", response.Code, test.want)
			}
		})
	}
}
