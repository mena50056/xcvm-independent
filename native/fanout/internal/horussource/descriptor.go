package horussource

import (
	"crypto/aes"
	"crypto/cipher"
	"encoding/base64"
	"encoding/binary"
	"errors"
	"io"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"unicode/utf8"
)

// Descriptor lives only inside a native fetch attempt. It is never placed in a
// Source, replica, supervisor spec, public status or child-process argument.
type Descriptor struct {
	URL, Headers, UserAgent, Cookie, Proxy string
}

func (Descriptor) String() string               { return "[protected-source]" }
func (Descriptor) GoString() string             { return "[protected-source]" }
func (Descriptor) MarshalJSON() ([]byte, error) { return []byte(`"[protected-source]"`), nil }

func privateKey(kid string) ([32]byte, error) {
	var key [32]byte
	dir := keyDirectory()
	if !filepath.IsAbs(dir) {
		return key, errors.New("horus: invalid key directory")
	}
	f, err := os.OpenFile(filepath.Join(dir, kid+".key"), os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return key, errors.New("horus: protected source key is unavailable or unsafe")
	}
	defer f.Close()
	info, err := f.Stat()
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0077 != 0 || info.Mode().Perm()&0400 == 0 || info.Size() != 32 {
		return key, errors.New("horus: protected source key is unavailable or unsafe")
	}
	owner, ok := info.Sys().(*syscall.Stat_t)
	if !ok || (owner.Uid != 0 && owner.Uid != uint32(os.Geteuid())) {
		return key, errors.New("horus: protected source key has an unsafe owner")
	}
	if _, err := io.ReadFull(f, key[:]); err != nil {
		return [32]byte{}, errors.New("horus: protected source key is unavailable or unsafe")
	}
	return key, nil
}

// Decode authenticates the shared HRS1 descriptor for an in-process native
// HTTP reader. It does not expose decrypted bytes through any error message.
func Decode(raw string) (Descriptor, error) {
	bad := errors.New("horus: protected source authentication or descriptor validation failed")
	kid, err := KeyID(raw)
	if err != nil {
		return Descriptor{}, err
	}
	key, err := privateKey(kid)
	if err != nil {
		return Descriptor{}, err
	}
	defer func() {
		for i := range key {
			key[i] = 0
		}
	}()
	block, err := aes.NewCipher(key[:])
	if err != nil {
		return Descriptor{}, bad
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return Descriptor{}, bad
	}
	u, _ := url.Parse(raw)
	parts := strings.Split(strings.TrimPrefix(u.Path, "/"), "/")
	blob, err := base64.RawURLEncoding.Strict().DecodeString(parts[1])
	if err != nil || len(blob) < gcm.NonceSize()+gcm.Overhead() {
		return Descriptor{}, bad
	}
	plain, err := gcm.Open(nil, blob[:gcm.NonceSize()], blob[gcm.NonceSize():], []byte("horus:v1:"+kid))
	if err != nil {
		return Descriptor{}, bad
	}
	defer func() {
		for i := range plain {
			plain[i] = 0
		}
	}()
	if len(plain) < 4 || len(plain) > 32768 || string(plain[:4]) != "HRS1" {
		return Descriptor{}, bad
	}
	var desc Descriptor
	seen := map[byte]bool{}
	for pos := 4; pos < len(plain); {
		if len(plain)-pos < 5 {
			return Descriptor{}, bad
		}
		tag := plain[pos]
		size := binary.BigEndian.Uint32(plain[pos+1 : pos+5])
		pos += 5
		if uint64(size) > uint64(len(plain)-pos) || tag < 1 || tag > 5 || seen[tag] {
			return Descriptor{}, bad
		}
		n := int(size)
		value := plain[pos : pos+n]
		if !utf8.Valid(value) || strings.IndexByte(string(value), 0) >= 0 {
			return Descriptor{}, bad
		}
		seen[tag] = true
		switch tag {
		case 1:
			desc.URL = string(value)
		case 2:
			desc.Headers = string(value)
		case 3:
			desc.UserAgent = string(value)
		case 4:
			desc.Cookie = string(value)
		case 5:
			desc.Proxy = string(value)
		}
		pos += n
	}
	parsed, err := url.Parse(desc.URL)
	if err != nil || parsed.Host == "" || (parsed.Scheme != "http" && parsed.Scheme != "https") || strings.ContainsAny(desc.URL, "\r\n") {
		return Descriptor{}, bad
	}
	return desc, nil
}

// CookieHeader projects FFmpeg's Set-Cookie-style descriptor into a request
// Cookie header; transport attributes are not additional cookie names.
func CookieHeader(formatted string) string {
	var values []string
	for _, line := range strings.Split(strings.ReplaceAll(formatted, "\r\n", "\n"), "\n") {
		for _, piece := range strings.Split(line, ";") {
			name, value, ok := strings.Cut(strings.TrimSpace(piece), "=")
			if !ok || name == "" {
				continue
			}
			switch strings.ToLower(name) {
			case "path", "domain", "expires", "max-age", "secure", "httponly", "samesite":
				continue
			}
			values = append(values, name+"="+value)
		}
	}
	return strings.Join(values, "; ")
}
