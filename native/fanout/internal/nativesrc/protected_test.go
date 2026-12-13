package nativesrc

import (
	"net/http"
	"testing"
)

func TestProtectedCookieAttributesAndRedirectScope(t *testing.T) {
	opt := Options{Headers: []string{"Authorization: Bearer private-header", "X-Source-Token: private-token"}, UserAgent: "test-agent"}.ForProtectedSource("https://origin.invalid/only/master.m3u8", "session=private-cookie;path=/only;domain=;Secure;HttpOnly;")
	makeReq := func(raw string) *http.Request {
		req, err := http.NewRequest(http.MethodGet, raw, nil)
		if err != nil {
			t.Fatal(err)
		}
		return req
	}
	for _, tc := range []struct {
		url  string
		want bool
	}{{"https://origin.invalid/only/key", true}, {"https://origin.invalid/else/key", false}, {"http://origin.invalid/only/key", false}, {"https://cdn.invalid/only/key", false}} {
		req := makeReq(tc.url)
		opt.ApplyRequest(req)
		if (req.Header.Get("Cookie") == "session=private-cookie") != tc.want {
			t.Fatal("cookie transport attributes/scope were lost")
		}
	}
	client := &http.Client{}
	opt.ProtectClient(client)
	for _, target := range []string{"https://cdn.invalid/only/key", "https://origin.invalid/else/key"} {
		req := makeReq(target)
		req.Header.Set("Cookie", "session=private-cookie")
		req.Header.Set("Authorization", "Bearer private-header")
		req.Header.Set("X-Source-Token", "private-token")
		req.Header.Set("Range", "bytes=1-3")
		if err := client.CheckRedirect(req, nil); err != nil {
			t.Fatal(err)
		}
		if req.Header.Get("Cookie") != "" {
			t.Fatal("redirect copied a cookie outside its path/origin")
		}
		if req.URL.Host == "cdn.invalid" && (req.Header.Get("Authorization") != "" || req.Header.Get("X-Source-Token") != "") {
			t.Fatal("redirect copied provider credentials to another origin")
		}
		if req.Header.Get("Range") != "bytes=1-3" {
			t.Fatal("redirect dropped a safe byte range")
		}
	}
}
