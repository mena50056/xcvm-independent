// Package horussource validates protected source handles without resolving their
// origin for public configuration. Only private native readers or the custom
// FFmpeg/FFprobe protocol open their encrypted payload.
package horussource

import (
	"bytes"
	"context"
	"encoding/base64"
	"errors"
	"io"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"syscall"
	"time"
)

const DefaultKeyDir = "/etc/horus/source-keys"

var keyID = regexp.MustCompile(`^[0-9a-f]{16}$`)
var sourceName = regexp.MustCompile(`^source\.[a-z0-9]{1,12}$`)

// Protected also recognises malformed or differently cased horus handles so
// callers never send one through the legacy HTTP probe or plaintext fallback.
func Protected(raw string) bool {
	return strings.HasPrefix(strings.ToLower(strings.TrimSpace(raw)), "horus:")
}

// KeyID validates the canonical framing. It never returns decoded payload data.
func KeyID(raw string) (string, error) {
	if raw != strings.TrimSpace(raw) || len(raw) >= 65536 || !strings.HasPrefix(raw, "horus://v1/") || strings.ContainsAny(raw, "?#%") {
		return "", errors.New("horus: malformed protected source")
	}
	u, err := url.Parse(raw)
	if err != nil || u.Scheme != "horus" || u.Host != "v1" || u.User != nil || u.RawQuery != "" || u.Fragment != "" || u.RawPath != "" {
		return "", errors.New("horus: malformed protected source")
	}
	parts := strings.Split(strings.TrimPrefix(u.Path, "/"), "/")
	if len(parts) != 3 || !keyID.MatchString(parts[0]) || !sourceName.MatchString(parts[2]) || parts[2] == "." || parts[2] == ".." {
		return "", errors.New("horus: malformed protected source")
	}
	// A 12-byte nonce, at least a descriptor header, and a 16-byte GCM tag.
	blob, err := base64.RawURLEncoding.Strict().DecodeString(parts[1])
	if err != nil || len(blob) < 32 || len(blob) > 32796 {
		return "", errors.New("horus: malformed protected source")
	}
	return parts[0], nil
}

// Validate verifies the handle and its node-local key file. Authentication and
// descriptor decoding happen only in a private reader. Decrypted metadata never
// becomes a public Source, persisted spec or plaintext process argument.
func Validate(raw string) error {
	kid, err := KeyID(raw)
	if err != nil {
		return err
	}
	return validateKey(kid)
}

func keyDirectory() string {
	dir := os.Getenv("HORUS_SOURCE_KEY_DIR")
	if dir == "" {
		dir = DefaultKeyDir
	}
	return dir
}

// Active is an explicit rollout switch. Staged keys work without this file;
// when present it must be safe and valid, never silently treated as disabled.
func Active() (bool, error) {
	path := filepath.Join(keyDirectory(), "active")
	info, err := os.Lstat(path)
	if errors.Is(err, os.ErrNotExist) {
		return false, nil
	}
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0077 != 0 || info.Size() > 32 {
		return true, errors.New("horus: unsafe active key configuration")
	}
	owner, ok := info.Sys().(*syscall.Stat_t)
	if !ok || (owner.Uid != 0 && owner.Uid != uint32(os.Geteuid())) {
		return true, errors.New("horus: unsafe active key owner")
	}
	f, err := os.Open(path)
	if err != nil {
		return true, errors.New("horus: active key unavailable")
	}
	defer f.Close()
	after, err := f.Stat()
	if err != nil || !os.SameFile(info, after) {
		return true, errors.New("horus: active key changed while opening")
	}
	b, err := io.ReadAll(io.LimitReader(f, 33))
	kid := strings.TrimSpace(string(b))
	if err != nil || !keyID.MatchString(kid) {
		return true, errors.New("horus: invalid active key configuration")
	}
	if err := validateKey(kid); err != nil {
		return true, err
	}
	return true, nil
}

func validateKey(kid string) error {
	dir := keyDirectory()
	if !filepath.IsAbs(dir) {
		return errors.New("horus: invalid key directory")
	}
	path := filepath.Join(dir, kid+".key")
	before, err := os.Lstat(path)
	if err != nil || !before.Mode().IsRegular() || before.Mode().Perm()&0077 != 0 || before.Mode().Perm()&0400 == 0 || before.Size() != 32 {
		return errors.New("horus: protected source key is unavailable or unsafe")
	}
	owner, ok := before.Sys().(*syscall.Stat_t)
	if !ok || (owner.Uid != 0 && owner.Uid != uint32(os.Geteuid())) {
		return errors.New("horus: protected source key has an unsafe owner")
	}
	f, err := os.Open(path)
	if err != nil {
		return errors.New("horus: protected source key is unavailable or unsafe")
	}
	defer f.Close()
	after, err := f.Stat()
	if err != nil || !os.SameFile(before, after) {
		return errors.New("horus: protected source key changed while opening")
	}
	// Verify readability and exact size without retaining key bytes in state.
	var key [33]byte
	n, err := io.ReadFull(f, key[:])
	for i := range key {
		key[i] = 0
	}
	if n != 32 || !errors.Is(err, io.ErrUnexpectedEOF) {
		return errors.New("horus: protected source key is unavailable or unsafe")
	}
	return nil
}

// ValidateURLs rejects mixed protected/plaintext candidates. Returning to a
// clear backup is a downgrade, even if a protected primary failed to start.
func ValidateURLs(urls []string) (bool, error) {
	protected := false
	for _, raw := range urls {
		protected = protected || Protected(raw)
	}
	if !protected {
		return false, nil
	}
	for _, raw := range urls {
		if !Protected(raw) {
			return true, errors.New("horus: protected sources cannot use a plaintext backup")
		}
		if err := Validate(raw); err != nil {
			return true, err
		}
	}
	return true, nil
}

type capability struct {
	info os.FileInfo
	err  error
}

var capabilityCache = struct {
	sync.Mutex
	files map[string]capability
}{files: make(map[string]capability)}

// RequireInputPair checks the exact chosen build, never another version or PATH
// fallback. If probe is omitted, only the chosen FFmpeg's sibling is accepted.
func RequireInputPair(ctx context.Context, ffmpeg, probe string) error {
	if ffmpeg == "" {
		return errors.New("horus: an explicit protected FFmpeg build is required")
	}
	resolved, err := exec.LookPath(ffmpeg)
	if err != nil {
		return errors.New("horus: protected FFmpeg build is unavailable")
	}
	if err := requireInput(ctx, resolved); err != nil {
		return errors.New("horus: FFmpeg lacks protected input protocol support")
	}
	if probe == "" {
		probe = filepath.Join(filepath.Dir(resolved), "ffprobe")
	}
	if err := requireInput(ctx, probe); err != nil {
		return errors.New("horus: FFprobe lacks protected input protocol support")
	}
	return nil
}

type boundedOutput struct{ bytes.Buffer }

func (b *boundedOutput) Write(p []byte) (int, error) {
	if b.Len()+len(p) > 65536 {
		return 0, errors.New("protocol capability output exceeds limit")
	}
	return b.Buffer.Write(p)
}

func requireInput(ctx context.Context, binary string) error {
	return requireProtocols(ctx, binary, []string{"-hide_banner", "-protocols"})
}

// RequireNative checks the chosen native remux binary, not a different daemon
// that might still be running during a staged binary update.
func RequireNative(ctx context.Context, binary string) error {
	if err := requireProtocols(ctx, binary, []string{"source-protocols"}); err != nil {
		return errors.New("horus: native remux lacks protected input protocol support")
	}
	return nil
}

func requireProtocols(ctx context.Context, binary string, args []string) error {
	path, err := exec.LookPath(binary)
	if err != nil {
		return errors.New("binary unavailable")
	}
	info, err := os.Stat(path)
	if err != nil || !info.Mode().IsRegular() {
		return errors.New("binary unavailable")
	}
	capabilityCache.Lock()
	defer capabilityCache.Unlock()
	cacheKey := path + "\x00" + strings.Join(args, "\x00")
	if old, ok := capabilityCache.files[cacheKey]; ok && os.SameFile(old.info, info) && old.info.Size() == info.Size() && old.info.ModTime() == info.ModTime() {
		return old.err
	}
	cctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	cmd := exec.CommandContext(cctx, path, args...)
	var output boundedOutput
	cmd.Stdout, cmd.Stderr = &output, io.Discard
	err = cmd.Run()
	if err == nil && !inputSupported(output.String()) {
		err = errors.New("protected input protocol unavailable")
	}
	// Cancellation is transient, not a statement about the binary's features.
	if cctx.Err() == nil {
		if len(capabilityCache.files) >= 128 {
			capabilityCache.files = make(map[string]capability)
		}
		capabilityCache.files[cacheKey] = capability{info: info, err: err}
	}
	return err
}

func inputSupported(output string) bool {
	input := false
	for _, line := range strings.Split(output, "\n") {
		line = strings.TrimSpace(line)
		switch line {
		case "Input:":
			input = true
		case "Output:":
			input = false
		case "horus":
			if input {
				return true
			}
		}
	}
	return false
}
