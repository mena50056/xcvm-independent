// SPDX-License-Identifier: AGPL-3.0-or-later
package clusteragent

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"net/url"
	"os/exec"
	"strings"
	"time"
)

const FeatureNativeSourceProbe = "native_source_probe"
const maxProbeOutput = 2 * 1024 * 1024

type probeOutput struct{ bytes.Buffer }

func (p *probeOutput) Write(b []byte) (int, error) {
	if p.Len()+len(b) > maxProbeOutput {
		return 0, errors.New("probe output too large")
	}
	return p.Buffer.Write(b)
}

// Only localExec calls this, after the command's signature, node, epoch,
// expiration, sequence and action have passed handleCommand's checks.
// It probes HTTP media through argv only; it cannot start or stop a stream.
func (a *Agent) nativeProbeExec(ctx context.Context, c *Command) (bool, bool, []byte) {
	if !a.NodeRootGo || c.Type != "node.rpc" || c.Action != "probe" {
		return false, false, nil
	}
	fail := func(code string) (bool, bool, []byte) {
		b, _ := json.Marshal(map[string]any{"result": false, "error": code})
		return true, false, b
	}
	if a.node.ffprobe == "" {
		return fail("PROBE_UNAVAILABLE")
	}
	if !a.nativeProbeMu.TryLock() {
		return fail("PROBE_BUSY")
	}
	defer a.nativeProbeMu.Unlock()
	input, ok := c.Args["url"].(string)
	u, err := url.Parse(input)
	if !ok || len(input) > 4096 || strings.ContainsAny(input, "\x00\r\n") || err != nil || u.Hostname() == "" || (u.Scheme != "http" && u.Scheme != "https") {
		return fail("INVALID_PROBE_URL")
	}
	args := []string{"-v", "error", "-rw_timeout", "8000000", "-analyzeduration", "5000000", "-probesize", "5000000", "-protocol_whitelist", "http,https,tcp,tls,crypto,httpproxy"}
	for _, field := range []struct {
		key, flag string
		max       int
	}{{"user_agent", "-user_agent", 1024}, {"http_proxy", "-http_proxy", 2048}, {"cookies", "-cookies", 4096}, {"headers", "-headers", 4096}} {
		raw, present := c.Args[field.key]
		if !present || raw == nil {
			continue
		}
		value, valid := raw.(string)
		if !valid || len(value) > field.max || strings.ContainsRune(value, 0) {
			return fail("INVALID_PROBE_ARGUMENT")
		}
		if value == "" {
			continue
		}
		if field.key == "headers" {
			value = strings.ReplaceAll(value, "\\r\\n", "\n")
			value = strings.ReplaceAll(value, "\r\n", "\n")
			value = strings.ReplaceAll(value, "\n", "\r\n")
			if !strings.HasSuffix(value, "\r\n") {
				value += "\r\n"
			}
		} else if strings.ContainsAny(value, "\r\n") {
			return fail("INVALID_PROBE_ARGUMENT")
		}
		args = append(args, field.flag, value)
	}
	args = append(args, "-show_streams", "-show_format", "-of", "json", "-i", input)
	bounded, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	process := exec.CommandContext(bounded, a.node.ffprobe, args...)
	var output probeOutput
	process.Stdout = &output
	if err := process.Run(); err != nil {
		if bounded.Err() != nil {
			return fail("PROBE_TIMEOUT")
		}
		return fail("PROBE_NO_MEDIA")
	}
	var media struct {
		Streams []json.RawMessage `json:"streams"`
	}
	if json.Unmarshal(output.Bytes(), &media) != nil || len(media.Streams) == 0 {
		return fail("PROBE_NO_MEDIA")
	}
	result, _ := json.Marshal(map[string]any{"result": true, "data": json.RawMessage(output.Bytes())})
	return true, true, result
}
