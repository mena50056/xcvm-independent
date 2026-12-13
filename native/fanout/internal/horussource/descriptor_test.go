package horussource

import (
	"bytes"
	"crypto/aes"
	"crypto/cipher"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func sealedFixture(t *testing.T, fields map[byte]string) string {
	t.Helper()
	_ = testSource(t)
	key := bytes.Repeat([]byte{7}, 32)
	block, _ := aes.NewCipher(key)
	gcm, _ := cipher.NewGCM(block)
	plain := []byte("HRS1")
	for tag := byte(1); tag <= 5; tag++ {
		if value, ok := fields[tag]; ok {
			plain = append(plain, tag)
			plain = binary.BigEndian.AppendUint32(plain, uint32(len(value)))
			plain = append(plain, []byte(value)...)
		}
	}
	nonce := bytes.Repeat([]byte{3}, 12)
	blob := append(append([]byte{}, nonce...), gcm.Seal(nil, nonce, plain, []byte("horus:v1:"+testKid))...)
	return "horus://v1/" + testKid + "/" + base64.RawURLEncoding.EncodeToString(blob) + "/source.ts"
}

func TestDescriptorAuthenticationAndNoDiagnosticLeak(t *testing.T) {
	fields := map[byte]string{1: "https://user:provider-secret@origin.invalid/private/movie.mkv?token=private-token", 2: "Authorization: Bearer private-header\r\n", 3: "private-agent", 4: "private-cookie", 5: "http://proxy:private-proxy@127.0.0.1:8080"}
	raw := sealedFixture(t, fields)
	desc, err := Decode(raw)
	if err != nil {
		t.Fatal(err)
	}
	if desc.URL != fields[1] || desc.Headers != fields[2] || desc.UserAgent != fields[3] || desc.Cookie != fields[4] || desc.Proxy != fields[5] {
		t.Fatal("descriptor fields were not preserved")
	}
	jsonData, _ := json.Marshal(desc)
	if strings.Contains(string(jsonData), "private") || strings.Contains(fmt.Sprintf("%+v %#v", desc, desc), "private") {
		t.Fatal("descriptor diagnostics leaked")
	}
	parts := strings.Split(raw, "/")
	blob, _ := base64.RawURLEncoding.DecodeString(parts[4])
	blob[len(blob)-1] ^= 1
	parts[4] = base64.RawURLEncoding.EncodeToString(blob)
	if _, err := Decode(strings.Join(parts, "/")); err == nil {
		t.Fatal("tampered ciphertext accepted")
	}
	if err := os.WriteFile(filepath.Join(os.Getenv("HORUS_SOURCE_KEY_DIR"), testKid+".key"), bytes.Repeat([]byte{9}, 32), 0600); err != nil {
		t.Fatal(err)
	}
	if _, err := Decode(raw); err == nil || strings.Contains(err.Error(), "provider-secret") {
		t.Fatal("wrong key accepted or exposed descriptor")
	}
}

func TestExternalProtectedDescriptor(t *testing.T) {
	file := os.Getenv("HORUS_INTEROP_FILE")
	if file == "" {
		t.Skip("cross-language lab fixture not supplied")
	}
	b, err := os.ReadFile(file)
	if err != nil {
		t.Fatal("cannot open interop fixture")
	}
	var vectors []struct{ Token, URL, Headers, UserAgent, Cookie, Proxy string }
	if json.Unmarshal(b, &vectors) != nil || len(vectors) == 0 {
		t.Fatal("invalid interop fixture")
	}
	for _, v := range vectors {
		desc, err := Decode(v.Token)
		if err != nil {
			t.Fatal("external descriptor did not authenticate")
		}
		if desc.URL != v.URL || desc.Headers != v.Headers || desc.UserAgent != v.UserAgent || desc.Cookie != v.Cookie || desc.Proxy != v.Proxy {
			t.Fatal("external descriptor field mismatch")
		}
	}
}

func BenchmarkProtectedDescriptorOpen(b *testing.B) {
	dir := b.TempDir()
	b.Setenv("HORUS_SOURCE_KEY_DIR", dir)
	key := bytes.Repeat([]byte{7}, 32)
	if err := os.WriteFile(filepath.Join(dir, testKid+".key"), key, 0600); err != nil {
		b.Fatal(err)
	}
	value := "https://benchmark.invalid/live/private-user/private-pass/1234.ts"
	plain := append([]byte("HRS1"), 1)
	plain = binary.BigEndian.AppendUint32(plain, uint32(len(value)))
	plain = append(plain, []byte(value)...)
	block, _ := aes.NewCipher(key)
	gcm, _ := cipher.NewGCM(block)
	nonce := bytes.Repeat([]byte{3}, 12)
	blob := append(append([]byte{}, nonce...), gcm.Seal(nil, nonce, plain, []byte("horus:v1:"+testKid))...)
	token := "horus://v1/" + testKid + "/" + base64.RawURLEncoding.EncodeToString(blob) + "/source.ts"
	b.ReportAllocs()
	b.ResetTimer()
	for i := 0; i < b.N; i++ {
		if _, err := Decode(token); err != nil {
			b.Fatal(err)
		}
	}
}
