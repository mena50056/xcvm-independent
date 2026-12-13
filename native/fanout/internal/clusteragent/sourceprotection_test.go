package clusteragent

import (
	"bytes"
	"context"
	"crypto/aes"
	"crypto/cipher"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func sourceProtectionFixture(t *testing.T) (string, string) {
	t.Helper()
	dir := t.TempDir()
	t.Setenv("HORUS_SOURCE_KEY_DIR", dir)
	const kid = "0123456789abcdef"
	key := bytes.Repeat([]byte{5}, 32)
	if err := os.WriteFile(filepath.Join(dir, kid+".key"), key, 0600); err != nil {
		t.Fatal(err)
	}
	plain := []byte("HRS1")
	plain = append(plain, byte(1))
	url := "https://private-provider.invalid/private-credential/123.ts"
	plain = binary.BigEndian.AppendUint32(plain, uint32(len(url)))
	plain = append(plain, []byte(url)...)
	block, _ := aes.NewCipher(key)
	gcm, _ := cipher.NewGCM(block)
	nonce := bytes.Repeat([]byte{3}, 12)
	blob := append(append([]byte{}, nonce...), gcm.Seal(nil, nonce, plain, []byte("horus:v1:"+kid))...)
	return "horus://v1/" + kid + "/" + base64.RawURLEncoding.EncodeToString(blob) + "/source.ts", dir
}

func TestSourceProtectionInventoryAndStrictRecordGate(t *testing.T) {
	token, keydir := sourceProtectionFixture(t)
	root := t.TempDir()
	_ = os.MkdirAll(streamsDir(root), 0700)
	makeData := func(source string) []byte {
		sources, _ := json.Marshal([]string{source})
		data, _ := json.Marshal(map[string]any{"stream": map[string]any{"stream_source": string(sources)}})
		return data
	}
	for i, raw := range []string{token, "https://private-provider.invalid/unsealed"} {
		doc, _ := json.Marshal(map[string]json.RawMessage{"data": makeData(raw)})
		_ = os.WriteFile(filepath.Join(streamsDir(root), []string{"1.json", "2.json"}[i]), doc, 0600)
	}
	status, err := SourceProtectionStatus(root)
	if err != nil || status.Active || status.Records != 2 || status.ProtectedSources != 1 || status.PlaintextSources != 1 || status.Ready {
		t.Fatalf("unexpected rollout counts: %+v (%v)", status, err)
	}
	encoded, _ := json.Marshal(status)
	if strings.Contains(string(encoded), "private-") || strings.Contains(string(encoded), token) {
		t.Fatal("inventory exposed sources")
	}
	_ = os.WriteFile(filepath.Join(keydir, "active"), []byte("0123456789abcdef\n"), 0600)
	if err := validateProtectedRecord(makeData(token)); err != nil {
		t.Fatal(err)
	}
	if validateProtectedRecord(makeData("https://private-provider.invalid/plain")) == nil {
		t.Fatal("active node accepted plaintext replica")
	}
	data := makeData(token)
	var doc map[string]any
	_ = json.Unmarshal(data, &doc)
	doc["runtime"] = map[string]any{"kind": "proxy", "source": map[string]any{"urls": []string{token}, "cookie": "private-cookie"}}
	data, _ = json.Marshal(doc)
	if validateProtectedRecord(data) == nil {
		t.Fatal("active node accepted unsealed fetch option")
	}
}

func TestProtectedRegistrationChecksBeforeNetwork(t *testing.T) {
	token, _ := sourceProtectionFixture(t)
	st := newFanoutStub(t, 204)
	a := st.agent()
	err := a.registerStream(context.Background(), 1, streamRegisterBody{URLs: []string{token}})
	if err == nil || st.count() != 0 {
		t.Fatal("missing protected engine reached the control socket")
	}
	if strings.Contains(err.Error(), "private-") {
		t.Fatal("registration error exposed metadata")
	}
}

func TestSourceProtectionCountsInvalidRecordsOnce(t *testing.T) {
	token, _ := sourceProtectionFixture(t)
	root := t.TempDir()
	_ = os.MkdirAll(streamsDir(root), 0700)
	bad := []string{strings.Replace(token, "source.ts", "bad.ts", 1), strings.Replace(token, "horus://v1/", "horus://v2/", 1)}
	sources, _ := json.Marshal(bad)
	doc, _ := json.Marshal(map[string]any{"data": map[string]any{"stream": map[string]any{"stream_source": string(sources)}}})
	if err := os.WriteFile(filepath.Join(streamsDir(root), "1.json"), doc, 0600); err != nil {
		t.Fatal(err)
	}
	status, err := SourceProtectionStatus(root)
	if err != nil || status.Records != 1 || status.InvalidRecords != 1 || status.Ready {
		t.Fatalf("invalid record counted more than once: %+v (%v)", status, err)
	}
}
