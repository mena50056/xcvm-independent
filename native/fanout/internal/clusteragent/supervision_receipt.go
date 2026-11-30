// SPDX-License-Identifier: AGPL-3.0-or-later
package clusteragent

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

type supervisionReceipt struct {
	Version   int    `json:"version"`
	SpecSHA   string `json:"spec_sha256"`
	LayoutSHA string `json:"layout_sha256"`
	Daemon    string `json:"daemon_instance"`
}
type supervisedDaemon struct {
	Supervised bool `json:"supervised"`
	DaemonPID  int  `json:"daemon_pid"`
}

func (a *Agent) supervisionReceiptPath(id int64) string {
	return filepath.Join(a.ReplicaDir, "supervision-receipts", strconv.FormatInt(id, 10)+".json")
}
func (a *Agent) layoutFingerprint() string {
	n := a.node
	sum := sha256.Sum256([]byte(strings.Join([]string{n.streams, n.logs, n.serverID, n.ffmpegCpu, n.ffmpegGpu, n.ffprobe, n.binary}, "\x00")))
	return hex.EncodeToString(sum[:])
}

// PID plus kernel boot ID and process start ticks prevents PID reuse from
// making a restarted daemon appear to be the one that accepted the spec.
func daemonInstance(pid int) string {
	if pid <= 0 {
		return ""
	}
	boot, err := os.ReadFile("/proc/sys/kernel/random/boot_id")
	if err != nil {
		return ""
	}
	stat, err := os.ReadFile("/proc/" + strconv.Itoa(pid) + "/stat")
	if err != nil {
		return ""
	}
	end := strings.LastIndexByte(string(stat), ')')
	if end < 0 {
		return ""
	}
	fields := strings.Fields(string(stat[end+1:]))
	if len(fields) < 20 {
		return ""
	}
	return strings.TrimSpace(string(boot)) + ":" + strconv.Itoa(pid) + ":" + fields[19]
}
func (a *Agent) supervisedDaemon(ctx context.Context, id int64) (supervisedDaemon, bool) {
	ctx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://fanout/monitor/"+strconv.FormatInt(id, 10), nil)
	if err != nil {
		return supervisedDaemon{}, false
	}
	response, err := fanoutClient(a.FanoutCtl).Do(req)
	if err != nil {
		return supervisedDaemon{}, false
	}
	defer response.Body.Close()
	var state supervisedDaemon
	if response.StatusCode != http.StatusOK || json.NewDecoder(io.LimitReader(response.Body, 1024*1024)).Decode(&state) != nil || !state.Supervised {
		return state, false
	}
	return state, true
}
func (a *Agent) rememberSupervision(ctx context.Context, id int64, spec []byte) {
	if !a.nativeStreamControls() {
		return
	}
	state, ok := a.supervisedDaemon(ctx, id)
	if !ok {
		return
	}
	instance := daemonInstance(state.DaemonPID)
	if instance == "" {
		return
	}
	sum := sha256.Sum256(spec)
	record := supervisionReceipt{1, hex.EncodeToString(sum[:]), a.layoutFingerprint(), instance}
	data, _ := json.Marshal(record)
	path := a.supervisionReceiptPath(id)
	if err := os.MkdirAll(filepath.Dir(path), 0700); err == nil {
		_ = writeFileMode(path, data, 0600)
	}
}

// Restore the deduplication memory only for the exact spec/layout and the
// same still-supervising daemon. A changed spec or new daemon gets a normal PUT.
func (a *Agent) adoptSupervision(ctx context.Context, id int64, spec []byte) bool {
	if !a.nativeStreamControls() {
		return false
	}
	data, err := os.ReadFile(a.supervisionReceiptPath(id))
	if err != nil {
		return false
	}
	var record supervisionReceipt
	if json.Unmarshal(data, &record) != nil || record.Version != 1 {
		return false
	}
	sum := sha256.Sum256(spec)
	if record.SpecSHA != hex.EncodeToString(sum[:]) || record.LayoutSHA != a.layoutFingerprint() {
		return false
	}
	state, ok := a.supervisedDaemon(ctx, id)
	return ok && record.Daemon != "" && record.Daemon == daemonInstance(state.DaemonPID)
}
func (a *Agent) forgetSupervision(id int64) {
	if a.ReplicaDir != "" {
		_ = os.Remove(a.supervisionReceiptPath(id))
	}
}
