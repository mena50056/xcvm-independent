package gateway

import (
	"encoding/json"
	"net"
	"net/http"
	"net/url"
)

// proxyOriginHealth is a read-only nonce echo through the complete proxy route.
// A serve-only origin has no PHP backend, so it owns this endpoint in-process.
// Its only authority is fresh MAIN policy and the real transport peer: forwarded
// viewer addresses and caller-supplied proxy IDs cannot authorize a probe.
func (s *Server) proxyOriginHealth(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	w.Header().Set("X-Content-Type-Options", "nosniff")
	deny := func() { w.WriteHeader(http.StatusNotFound) }
	if r.Method != http.MethodGet {
		deny()
		return
	}
	now := s.now()
	p := s.policy.Get(now)
	if p == nil || p.ServerID < 1 || (p.ServeUntil != 0 && now.Unix() >= p.ServeUntil) {
		deny()
		return
	}
	peer, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		// In-process tests and adapters may provide an address without a port;
		// parse it as an IP only, never a hostname or forwarded chain.
		peer = r.RemoteAddr
	}
	ip := net.ParseIP(peer)
	if ip == nil {
		deny()
		return
	}
	allowed := false
	for _, origin := range p.ProxyOrigins[ip.String()] {
		if origin == p.ServerID {
			allowed = true
			break
		}
	}
	if !allowed {
		deny()
		return
	}
	query, err := url.ParseQuery(r.URL.RawQuery)
	nonces := query["nonce"]
	revisions := r.Header.Values("X-Horus-Proxy-Revision")
	if err != nil || len(nonces) != 1 || !lowerHex(nonces[0], 32) || len(revisions) != 1 || !lowerHex(revisions[0], 64) {
		deny()
		return
	}
	_ = json.NewEncoder(w).Encode(struct {
		Protocol string `json:"protocol"`
		OriginID int    `json:"origin_id"`
		Nonce    string `json:"nonce"`
		Revision string `json:"revision"`
	}{"horus-origin-v1", p.ServerID, nonces[0], revisions[0]})
}

func lowerHex(value string, size int) bool {
	if len(value) != size {
		return false
	}
	for _, b := range []byte(value) {
		if !(b >= '0' && b <= '9') && !(b >= 'a' && b <= 'f') {
			return false
		}
	}
	return true
}
