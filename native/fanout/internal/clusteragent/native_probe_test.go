// SPDX-License-Identifier: AGPL-3.0-or-later
package clusteragent

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func probeFixture(t *testing.T, body string) (*Agent, string) {
	t.Helper()
	dir := t.TempDir()
	bin := filepath.Join(dir, "ffprobe")
	if err := os.WriteFile(bin, []byte("#!/bin/sh\n"+body), 0700); err != nil {
		t.Fatal(err)
	}
	return &Agent{NodeRootGo: true, node: agentNode{ffprobe: bin}}, dir
}
func TestNativeProbeRoutesVerifiedRPCWithLiteralArguments(t *testing.T) {
	a, dir := probeFixture(t, "printf '%s\\n' \"$@\" > \"$0.args\"\nprintf '%s' '{\"streams\":[{\"codec_type\":\"video\",\"width\":1280}],\"format\":{}}'\n")
	ua := "literal; touch " + filepath.Join(dir, "must-not-exist")
	c := &Command{Type: "node.rpc", Action: "probe", Args: map[string]any{"url": "https://example.org/live.m3u8", "user_agent": ua, "headers": "X-Test: keep\nReferer: https://example.org/"}}
	handled, ok, result := a.nativeProbeExec(context.Background(), c)
	if !handled || !ok || !json.Valid(result) {
		t.Fatalf("probe failed: %s", result)
	}
	args, _ := os.ReadFile(a.node.ffprobe + ".args")
	if !strings.Contains(string(args), ua) || !strings.Contains(string(args), "Referer: https://example.org/\r\n") {
		t.Fatalf("lost literal headers or UA: %q", args)
	}
	if _, err := os.Stat(filepath.Join(dir, "must-not-exist")); !os.IsNotExist(err) {
		t.Fatal("argument reached a shell")
	}
	var reply struct {
		Result bool `json:"result"`
		Data   struct {
			Streams []any `json:"streams"`
		} `json:"data"`
	}
	json.Unmarshal(result, &reply)
	if !reply.Result || len(reply.Data.Streams) != 1 {
		t.Fatalf("wrong reply: %s", result)
	}
}
func TestNativeProbeRejectsUnsupportedAndInvalidInputs(t *testing.T) {
	a, _ := probeFixture(t, "exit 3\n")
	for _, args := range []map[string]any{{"url": "file:///etc/passwd"}, {"url": "http://example.org/\n"}, {"url": "https://example.org/", "user_agent": "a\r\nb"}, {"url": "https://example.org/", "headers": strings.Repeat("a", 4097)}} {
		handled, ok, result := a.nativeProbeExec(context.Background(), &Command{Type: "node.rpc", Action: "probe", Args: args})
		if !handled || ok {
			t.Fatalf("accepted invalid args: %s", result)
		}
	}
	for _, c := range []*Command{{Type: "node.rpc", Action: "stats"}, {Type: "stream.start"}} {
		if handled, _, _ := a.nativeProbeExec(context.Background(), c); handled {
			t.Fatal("intercepted another command")
		}
	}
	a.NodeRootGo = false
	if handled, _, _ := a.nativeProbeExec(context.Background(), &Command{Type: "node.rpc", Action: "probe"}); handled {
		t.Fatal("changed a PHP node")
	}
}
func TestNativeProbeHonorsCancellationAndOneProcessLimit(t *testing.T) {
	a, _ := probeFixture(t, "exec sleep 10\n")
	a.nativeProbeMu.Lock()
	_, ok, result := a.nativeProbeExec(context.Background(), &Command{Type: "node.rpc", Action: "probe"})
	a.nativeProbeMu.Unlock()
	if ok || !strings.Contains(string(result), "PROBE_BUSY") {
		t.Fatal("parallel probe was not refused")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 100*time.Millisecond)
	defer cancel()
	_, ok, result = a.nativeProbeExec(ctx, &Command{Type: "node.rpc", Action: "probe", Args: map[string]any{"url": "https://example.org/"}})
	if ok || !strings.Contains(string(result), "PROBE_TIMEOUT") {
		t.Fatalf("unbounded process: %s", result)
	}
}

func TestNativeProbeRejectsInvalidAndExcessiveOutput(t *testing.T) {
	for _, body := range []string{"printf 'invalid'\n", "printf '{\"streams\":[]}'\n", "head -c 2200000 /dev/zero\n"} {
		a, _ := probeFixture(t, body)
		_, ok, result := a.nativeProbeExec(context.Background(), &Command{Type: "node.rpc", Action: "probe", Args: map[string]any{"url": "https://example.org/"}})
		if ok || !strings.Contains(string(result), "PROBE_NO_MEDIA") {
			t.Fatalf("accepted unusable probe output: %s", result)
		}
	}
}
