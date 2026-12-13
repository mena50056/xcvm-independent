package puller

import (
	"bytes"
	"context"
	"crypto/aes"
	"crypto/cipher"
	"encoding/base64"
	"encoding/binary"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/Vateron-Media/XC_VM_Fanout/internal/dlog"
	"github.com/Vateron-Media/XC_VM_Fanout/internal/tsfixture"
)

func sealNativeSource(raw string, headers string) string {
	const kid = "0123456789abcdef"
	plain := []byte("HRS1")
	for _, field := range []struct {
		tag   byte
		value string
	}{{1, raw}, {2, headers}, {3, "private-test-agent"}, {4, "session=private-cookie;path=/;domain=;"}} {
		plain = append(plain, field.tag)
		plain = binary.BigEndian.AppendUint32(plain, uint32(len(field.value)))
		plain = append(plain, []byte(field.value)...)
	}
	block, _ := aes.NewCipher(bytes.Repeat([]byte{1}, 32))
	gcm, _ := cipher.NewGCM(block)
	nonce := bytes.Repeat([]byte{3}, 12)
	blob := append(append([]byte{}, nonce...), gcm.Seal(nil, nonce, plain, []byte("horus:v1:"+kid))...)
	return "horus://v1/" + kid + "/" + base64.RawURLEncoding.EncodeToString(blob) + "/source.ts"
}

func TestProtectedNativeParityAndPrivateLogs(t *testing.T) {
	for _, kind := range []string{"mp2t", "hls-aes-redirect"} {
		t.Run(kind, func(t *testing.T) {
			_, bin, argsFile := protectedFixture(t)
			payload := tsfixture.Concat(tsfixture.PAT(0x100), tsfixture.PMT(0x100, 0x101), tsfixture.KeyframePCR(0x101, 0, 0), tsfixture.Fill(0x101))
			key := bytes.Repeat([]byte{11}, 16)
			block, _ := aes.NewCipher(key)
			pad := aes.BlockSize - len(payload)%aes.BlockSize
			padded := append(append([]byte{}, payload...), bytes.Repeat([]byte{byte(pad)}, pad)...)
			encrypted := make([]byte, len(padded))
			cipher.NewCBCEncrypter(block, make([]byte, 16)).CryptBlocks(encrypted, padded)
			var requests atomic.Int32
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				requests.Add(1)
				if r.Header.Get("Authorization") != "Bearer private-header" || r.UserAgent() != "private-test-agent" || r.Header.Get("Cookie") != "session=private-cookie" {
					http.Error(w, "missing fetch settings", http.StatusForbidden)
					return
				}
				switch r.URL.Path {
				case "/private-provider-secret/redirect":
					http.Redirect(w, r, "/private-provider-secret/master.m3u8", http.StatusFound)
				case "/private-provider-secret/master.m3u8":
					w.Header().Set("Content-Type", "application/vnd.apple.mpegurl")
					_, _ = io.WriteString(w, "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=600000\nmedia.m3u8\n")
				case "/private-provider-secret/media.m3u8":
					w.Header().Set("Content-Type", "application/vnd.apple.mpegurl")
					_, _ = io.WriteString(w, "#EXTM3U\n#EXT-X-TARGETDURATION:1\n#EXT-X-MEDIA-SEQUENCE:0\n#EXT-X-KEY:METHOD=AES-128,URI=\"key.bin\",IV=0x00000000000000000000000000000000\n#EXTINF:1.0,\nsegment.ts\n#EXT-X-ENDLIST\n")
				case "/private-provider-secret/key.bin":
					_, _ = w.Write(key)
				case "/private-provider-secret/segment.ts":
					w.Header().Set("Content-Type", "video/mp2t")
					_, _ = w.Write(encrypted)
				default:
					w.Header().Set("Content-Type", "video/mp2t")
					_, _ = w.Write(payload)
				}
			}))
			defer server.Close()
			suffix := "/private-provider-secret/live.ts"
			if kind != "mp2t" {
				suffix = "/private-provider-secret/redirect"
			}
			token := sealNativeSource(server.URL+suffix, "Authorization: Bearer private-header\r\n")
			var logs, output bytes.Buffer
			oldWriter := log.Writer()
			log.SetOutput(&logs)
			dlog.Enable(true)
			defer func() { log.SetOutput(oldWriter); dlog.Enable(false) }()
			var path string
			src := Source{URLs: []string{token}, FfmpegBin: bin, Backend: BackendNative, OnPath: func(v string) { path = v }}
			ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
			defer cancel()
			err := pullOnce(ctx, nil, src, 12032, func(b []byte) { _, _ = output.Write(b) })
			if err != nil && !strings.Contains(err.Error(), "EOF") {
				t.Fatalf("protected native fetch failed: %v", err)
			}
			if output.Len() == 0 || requests.Load() == 0 {
				t.Fatal("protected native route produced no media")
			}
			want := PathDirectMP2T
			if kind != "mp2t" {
				want = PathNative
			}
			if path != want {
				t.Fatalf("route=%s, want %s", path, want)
			}
			if _, err := os.Stat(argsFile); !os.IsNotExist(err) {
				t.Fatal("native protected source started an FFmpeg media process")
			}
			for _, secret := range []string{server.URL, "private-provider-secret", "private-header", "private-cookie", "private-test-agent"} {
				if strings.Contains(logs.String(), secret) {
					t.Fatal("protected native diagnostics exposed source metadata")
				}
			}
			if src.URLs[0] != token || src.UserAgent != "" || src.Cookie != "" || len(src.Headers) != 0 {
				t.Fatal("public source was replaced by private fetch state")
			}
		})
	}
}

func TestProtectedNativeErrorsCannotExposeOrigin(t *testing.T) {
	_, bin, _ := protectedFixture(t)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { http.Error(w, "private-source-error", 403) }))
	defer server.Close()
	token := sealNativeSource(server.URL+"/private-provider-secret/broken.ts", "")
	err := pullOnce(context.Background(), nil, Source{URLs: []string{token}, FfmpegBin: bin, Backend: BackendNative}, 12032, func([]byte) {})
	if err == nil || strings.Contains(err.Error(), server.URL) || strings.Contains(err.Error(), "private") {
		t.Fatal("origin failure leaked or was lost")
	}
}

func TestProtectedNativeRedirectDoesNotRescopeProviderSecrets(t *testing.T) {
	_, bin, argsFile := protectedFixture(t)
	payload := tsfixture.Concat(tsfixture.PAT(0x100), tsfixture.PMT(0x100, 0x101), tsfixture.KeyframePCR(0x101, 0, 0), tsfixture.Fill(0x101))
	var leaked atomic.Bool
	cdn := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "" || r.Header.Get("Cookie") != "" {
			leaked.Store(true)
		}
		if strings.HasSuffix(r.URL.Path, ".ts") {
			w.Header().Set("Content-Type", "video/mp2t")
			_, _ = w.Write(payload)
			return
		}
		w.Header().Set("Content-Type", "application/vnd.apple.mpegurl")
		_, _ = io.WriteString(w, "#EXTM3U\n#EXT-X-TARGETDURATION:1\n#EXTINF:1.0,\nsegment.ts\n#EXT-X-ENDLIST\n")
	}))
	defer cdn.Close()
	origin := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer private-header" || r.Header.Get("Cookie") != "session=private-cookie" {
			http.Error(w, "sourceauthmissing", 403)
			return
		}
		http.Redirect(w, r, cdn.URL+"/public/master.m3u8", http.StatusFound)
	}))
	defer origin.Close()
	token := sealNativeSource(origin.URL+"/private-provider-secret/start", "Authorization: Bearer private-header\r\n")
	var count int
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	err := pullOnce(ctx, nil, Source{URLs: []string{token}, FfmpegBin: bin, Backend: BackendNative}, 12032, func(b []byte) { count += len(b) })
	if err != nil && err != io.EOF {
		t.Fatal("protected redirect source failed")
	}
	if leaked.Load() || count == 0 {
		t.Fatal("redirect leaked provider credentials or lost media")
	}
	if _, err := os.Stat(argsFile); !os.IsNotExist(err) {
		t.Fatal("redirect path spawned extra FFmpeg media process")
	}
}
