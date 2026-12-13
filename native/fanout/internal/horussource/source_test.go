package horussource

import (
	"bytes"
	"context"
	"encoding/base64"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

const testKid = "0123456789abcdef"

// This fixture tests opaque framing only. Actual GCM authentication and
// cross-language descriptors are exercised by the native engine integration.
func testSource(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	t.Setenv("HORUS_SOURCE_KEY_DIR", dir)
	if err := os.WriteFile(filepath.Join(dir, testKid+".key"), bytes.Repeat([]byte{7}, 32), 0600); err != nil {
		t.Fatal(err)
	}
	return "horus://v1/" + testKid + "/" + base64.RawURLEncoding.EncodeToString(make([]byte, 40)) + "/source.ts"
}

func fakePair(t *testing.T) (string, string) {
	t.Helper()
	dir := t.TempDir()
	for _, name := range []string{"ffmpeg", "ffprobe"} {
		if err := os.WriteFile(filepath.Join(dir, name), []byte("#!/bin/sh\nprintf 'Supported file protocols:\\nInput:\\n  horus\\nOutput:\\n  file\\n'\n"), 0755); err != nil {
			t.Fatal(err)
		}
	}
	return filepath.Join(dir, "ffmpeg"), filepath.Join(dir, "ffprobe")
}

func TestSourceFramingAndKeySafety(t *testing.T) {
	raw := testSource(t)
	if err := Validate(raw); err != nil {
		t.Fatal(err)
	}
	for _, bad := range []string{
		strings.Replace(raw, "horus:", "HORUS:", 1), raw + "?url=secret", raw + "#secret",
		strings.Replace(raw, testKid, "../../etc/passwd", 1), strings.Replace(raw, "source.ts", "..", 1),
		strings.Replace(raw, "/v1/", "/v2/", 1), "horus:opaque", "horus://v1/x/y/source.ts",
	} {
		if Validate(bad) == nil {
			t.Fatalf("accepted malformed framing")
		}
	}
	key := filepath.Join(os.Getenv("HORUS_SOURCE_KEY_DIR"), testKid+".key")
	if err := os.Chmod(key, 0644); err != nil {
		t.Fatal(err)
	}
	if Validate(raw) == nil {
		t.Fatal("accepted key readable by other users")
	}
	_ = os.Chmod(key, 0400)
	if err := Validate(raw); err != nil {
		t.Fatalf("read-only private key: %v", err)
	}
	_ = os.Rename(key, key+".real")
	if err := os.Symlink(key+".real", key); err != nil {
		t.Fatal(err)
	}
	if Validate(raw) == nil {
		t.Fatal("accepted a key symlink")
	}
	_ = os.Remove(key)
	if Validate(raw) == nil {
		t.Fatal("accepted missing key")
	}
}

func TestNoPlaintextBackupOrDisabledModeDependency(t *testing.T) {
	raw := testSource(t)
	if protected, err := ValidateURLs([]string{raw, "https://origin.invalid/private"}); !protected || err == nil {
		t.Fatal("plaintext fallback accepted")
	}
	if protected, err := ValidateURLs([]string{"https://origin.invalid/legacy"}); protected || err != nil {
		t.Fatal("legacy source depends on keys")
	}
	if err := RequireInputPair(context.Background(), "", ""); err == nil {
		t.Fatal("default binary fallback accepted")
	}
}

func TestInputProtocolCapabilityPairAndRefresh(t *testing.T) {
	ffmpeg, ffprobe := fakePair(t)
	if err := RequireInputPair(context.Background(), ffmpeg, ""); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(ffprobe, []byte("#!/bin/sh\nprintf 'Input:\\n file\\nOutput:\\n horus\\n'\n"), 0755); err != nil {
		t.Fatal(err)
	}
	stamp := time.Now().Add(time.Second)
	_ = os.Chtimes(ffprobe, stamp, stamp)
	if RequireInputPair(context.Background(), ffmpeg, ffprobe) == nil {
		t.Fatal("accepted output-only protocol or stale capability")
	}
}

func TestProtectedCommandsAreLiteralAndNeverDowngrade(t *testing.T) {
	raw := testSource(t)
	ffmpeg, ffprobe := fakePair(t)
	cmd := fmt.Sprintf("'%s' -nostdin -i '%s' -c copy -f tee '[f=mpegts]unix:/run/test.sock|[f=hls]/tmp/test.m3u8'", ffmpeg, raw)
	probe := fmt.Sprintf("timeout 5 '%s' -i '%s' -v quiet -show_format", ffprobe, raw)
	if err := ValidateCommands(context.Background(), []string{cmd, "", probe}); err != nil {
		t.Fatal(err)
	}
	if err := ValidateCommands(context.Background(), []string{cmd + " -i '/tmp/local-logo.png'"}); err != nil {
		t.Fatal("absolute local asset refused")
	}
	for _, bad := range []string{
		strings.Replace(cmd, raw, "https://origin.invalid/secret", 1),
		cmd + " -headers 'Authorization: secret'", cmd + " ; true", cmd + " $SECRET", cmd + " `id`",
	} {
		if ValidateCommands(context.Background(), []string{cmd, bad}) == nil {
			t.Fatal("accepted plaintext/expanded backup command")
		}
	}
	if err := ValidateCommands(context.Background(), []string{"legacy-command -i https://legacy.invalid/source"}); err != nil {
		t.Fatal("legacy command changed")
	}
}

func TestActiveIsExplicitAndFailsClosed(t *testing.T) {
	_ = testSource(t)
	dir := os.Getenv("HORUS_SOURCE_KEY_DIR")
	if on, err := Active(); on || err != nil {
		t.Fatal("staged key activated itself")
	}
	if err := os.WriteFile(filepath.Join(dir, "active"), []byte(testKid+"\n"), 0600); err != nil {
		t.Fatal(err)
	}
	if on, err := Active(); !on || err != nil {
		t.Fatal("valid active key rejected")
	}
	_ = os.Chmod(filepath.Join(dir, "active"), 0644)
	if on, err := Active(); !on || err == nil {
		t.Fatal("unsafe active configuration downgraded to off")
	}
}
