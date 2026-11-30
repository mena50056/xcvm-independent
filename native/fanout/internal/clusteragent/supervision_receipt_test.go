// SPDX-License-Identifier: AGPL-3.0-or-later
package clusteragent

import (
	"context"
	"encoding/json"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"sync/atomic"
	"testing"
)

func TestSupervisionReceiptRestoresDedupWithoutReplacingLiveEncoder(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("Linux process identity")
	}
	dir := t.TempDir()
	sock := filepath.Join(dir, "control.sock")
	var puts, gets atomic.Int64
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPut {
			puts.Add(1)
			w.WriteHeader(204)
			return
		}
		gets.Add(1)
		json.NewEncoder(w).Encode(map[string]any{"supervised": true, "daemon_pid": os.Getpid()})
	})}
	go srv.Serve(ln)
	defer srv.Close()
	makeAgent := func() *Agent {
		return &Agent{NodeRootGo: true, SeedFanout: true, ReplicaDir: dir, FanoutCtl: sock, SpoolDir: dir, node: agentNode{streams: "/streams/", serverID: "8", ffmpegCpu: "/usr/bin/ffmpeg"}}
	}
	first := makeAgent()
	spec := []byte(`{"sources":[{"cmd":"same command"}]}`)
	first.rememberSupervision(context.Background(), 13, spec)
	second := makeAgent()
	second.applyTranscode(context.Background(), 13, spec)
	if puts.Load() != 0 || string(second.supervisedSpec[13]) != string(spec) {
		t.Fatal("agent restart replaced the encoder")
	}
	if second.adoptSupervision(context.Background(), 13, []byte(`{"sources":[{"cmd":"changed command"}]}`)) {
		t.Fatal("adopted a changed spec")
	}
	second.node.ffmpegCpu = "/other/ffmpeg"
	if second.adoptSupervision(context.Background(), 13, spec) {
		t.Fatal("adopted changed node paths")
	}
	second = makeAgent()
	path := second.supervisionReceiptPath(13)
	data, _ := os.ReadFile(path)
	var record supervisionReceipt
	json.Unmarshal(data, &record)
	record.Daemon = "another-daemon"
	data, _ = json.Marshal(record)
	os.WriteFile(path, data, 0600)
	if second.adoptSupervision(context.Background(), 13, spec) {
		t.Fatal("adopted another daemon")
	}
	second.forgetSupervision(13)
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Fatal("stop retained adoption receipt")
	}
	if gets.Load() < 2 {
		t.Fatal("adoption did not verify live daemon state")
	}
}
