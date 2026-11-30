package clusteragent

import (
	"encoding/json"
	"net"
	"net/http"
	"os"
	"path/filepath"
)

// The public front overwrites X-XC-Client-IP with its resolved TCP peer. Older
// fronts do not dynamically load MAIN's proxy list. For scoped previews only,
// honor the edge's overwritten X-Real-IP if that authoritative peer is an
// enabled proxy assigned to this node in MAIN's signed replica. Never relax the
// sealed token's IP/expiry checks or the relay/password admission paths.
func (a *Agent) previewClientIP(r *http.Request, peer string) string {
	ip := net.ParseIP(r.Header.Get("X-Real-IP"))
	remote := net.ParseIP(peer)
	if ip == nil || remote == nil || a.ReplicaDir == "" || a.Client == nil || a.Client.State == nil {
		return peer
	}
	raw, err := os.ReadFile(filepath.Join(a.ReplicaDir, "servers.json"))
	if err != nil {
		return peer
	}
	var doc struct {
		Data struct {
			Servers []struct {
				ServerType int             `json:"server_type"`
				Enabled    int             `json:"enabled"`
				ServerIP   string          `json:"server_ip"`
				PrivateIP  string          `json:"private_ip"`
				ParentID   json.RawMessage `json:"parent_id"`
			} `json:"servers"`
		} `json:"data"`
	}
	if json.Unmarshal(raw, &doc) != nil {
		return peer
	}
	for _, server := range doc.Data.Servers {
		if server.ServerType != 1 || server.Enabled != 1 || (!remote.Equal(net.ParseIP(server.ServerIP)) && !remote.Equal(net.ParseIP(server.PrivateIP))) {
			continue
		}
		parentsRaw := server.ParentID
		var encoded string
		if json.Unmarshal(parentsRaw, &encoded) == nil {
			parentsRaw = []byte(encoded)
		}
		var parents []int64
		if json.Unmarshal(parentsRaw, &parents) != nil {
			continue
		}
		for _, parent := range parents {
			if parent == a.Client.State.ServerID {
				return ip.String()
			}
		}
	}
	return peer
}
