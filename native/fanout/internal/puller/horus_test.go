package puller

import (
	"bytes"
	"context"
	"encoding/base64"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func protectedFixture(t *testing.T) (string, string, string) {
	t.Helper()
	dir := t.TempDir()
	t.Setenv("HORUS_SOURCE_KEY_DIR", dir)
	const kid = "0123456789abcdef"
	_ = os.WriteFile(filepath.Join(dir, kid+".key"), bytes.Repeat([]byte{1}, 32), 0600)
	raw := "horus://v1/" + kid + "/" + base64.RawURLEncoding.EncodeToString(make([]byte, 40)) + "/source.ts"
	args := filepath.Join(dir, "args.txt")
	ffmpeg := filepath.Join(dir, "ffmpeg")
	for _, name := range []string{"ffmpeg", "ffprobe"} {
		script := "#!/bin/sh\nif [ \"$2\" = '-protocols' ]; then printf 'Input:\\n horus\\nOutput:\\n file\\n'; exit 0; fi\nprintf '%s\\n' \"$@\" > '" + args + "'\nprintf 'https://private-origin.invalid/user/provider-secret/stream.ts\\n' >&2\nexit 2\n"
		if err := os.WriteFile(filepath.Join(dir, name), []byte(script), 0755); err != nil {
			t.Fatal(err)
		}
	}
	return raw, ffmpeg, args
}

func TestProtectedPullSkipsHTTPAndNativeWithOpaqueArgv(t *testing.T) {
	raw, bin, argPath := protectedFixture(t)
	src := Source{URLs: []string{raw}, FfmpegBin: bin, Backend: BackendFfmpeg}
	// A nil HTTP client catches any accidental probe. Native preference must not
	// turn this into an unsupported native fetch or expose a resolved source.
	err := pullOnce(context.Background(), nil, src, 12032, func([]byte) {})
	if err == nil {
		t.Fatal("synthetic failure was lost")
	}
	if strings.Contains(err.Error(), "private-origin") || strings.Contains(err.Error(), "provider-secret") {
		t.Fatal("protected stderr leaked into failure")
	}
	b, err := os.ReadFile(argPath)
	if err != nil {
		t.Fatal(err)
	}
	args := string(b)
	if !strings.Contains(args, "\n"+raw+"\n") {
		t.Fatal("opaque source was not passed unchanged")
	}
	for _, bad := range []string{"private-origin", "provider-secret", "-headers", "-http_proxy", "-user_agent"} {
		if strings.Contains(args, bad) {
			t.Fatalf("unexpected protected argument %s", bad)
		}
	}
	if !strings.Contains(args, "quiet") {
		t.Fatal("protected logging defense missing")
	}
}

func TestProtectedPullRefusesPlainBackupFetchOptionsAndMissingBuild(t *testing.T) {
	raw, bin, argPath := protectedFixture(t)
	for _, src := range []Source{
		{URLs: []string{raw, "https://origin.invalid/backup"}, FfmpegBin: bin},
		{URLs: []string{raw}, FfmpegBin: bin, Cookie: "secret-cookie"},
		{URLs: []string{raw}},
	} {
		if err := pullOnce(context.Background(), nil, src, 12032, func([]byte) {}); err == nil {
			t.Fatal("protected downgrade accepted")
		}
		if _, err := os.Stat(argPath); !os.IsNotExist(err) {
			t.Fatal("engine launched before protection checks")
		}
	}
}

func TestActiveNodeRefusesNewPlainOriginsButKeepsLocalRelay(t *testing.T) {
	_, _, _ = protectedFixture(t)
	if err := os.WriteFile(filepath.Join(os.Getenv("HORUS_SOURCE_KEY_DIR"), "active"), []byte("0123456789abcdef\n"), 0600); err != nil {
		t.Fatal(err)
	}
	if ValidateProtected(context.Background(), Source{URLs: []string{"https://origin.invalid/secret"}}) == nil {
		t.Fatal("active node accepted clear origin assignment")
	}
	if err := ValidateProtected(context.Background(), Source{URLs: []string{"http://127.0.0.1:31290/relay/localticket/123.ts"}}); err != nil {
		t.Fatal("existing node-local parent relay refused")
	}
}
