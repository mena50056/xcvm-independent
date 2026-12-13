package puller

import (
	"context"
	"errors"
	"io"
	"net/http"
	"strings"

	"github.com/Vateron-Media/XC_VM_Fanout/internal/horussource"
	"github.com/Vateron-Media/XC_VM_Fanout/internal/ingest"
	"github.com/Vateron-Media/XC_VM_Fanout/internal/nativesrc"
)

// ValidateProtected is also used by the control server before registering a
// source, so unsupported protected builds are reported before a viewer starts
// it. Legacy sources do not probe or depend on the protected engine.
func ValidateProtected(ctx context.Context, src Source) error {
	protected, err := horussource.ValidateURLs(src.URLs)
	if err != nil {
		return err
	}
	if !protected {
		active, err := horussource.Active()
		if err != nil {
			return err
		}
		if active {
			for _, raw := range src.URLs {
				if strings.Contains(raw, "://") && !horussource.LocalRelay(raw) {
					return errors.New("horus: active node refused a plaintext source assignment")
				}
			}
		}
		return nil
	}
	if src.UserAgent != "" || src.Proxy != "" || src.Cookie != "" || len(src.Headers) != 0 {
		return errors.New("horus: fetch credentials must stay inside the protected descriptor")
	}
	return horussource.RequireInputPair(ctx, src.FfmpegBin, "")
}

// pullProtected preserves the existing native/direct route without exposing its
// private descriptor to legacy logging, public state or FFmpeg arguments. Only
// the original opaque handle can cross into the engine fallback.
func pullProtected(ctx context.Context, src Source, raw string, chunkSize int, publish func([]byte)) error {
	checked := src
	checked.URLs = append(append([]string(nil), src.URLs...), raw)
	if err := ValidateProtected(ctx, checked); err != nil {
		return err
	}
	if src.Backend == BackendFfmpeg {
		src.reportPath(PathFfmpegPin)
		return runFfmpeg(ctx, src, raw, ffmpegStallBound(true), chunkSize, publish)
	}
	desc, err := horussource.Decode(raw)
	if err != nil {
		return err
	}
	private := Source{UserAgent: desc.UserAgent, Cookie: horussource.CookieHeader(desc.Cookie), Proxy: desc.Proxy, Insecure: src.Insecure, Headers: strings.Split(strings.ReplaceAll(desc.Headers, "\r\n", "\n"), "\n")}
	if desc.Headers == "" {
		private.Headers = nil
	}
	client, err := httpClient(private)
	if err != nil {
		return protectedFailure(err)
	}
	defer client.CloseIdleConnections()
	opt := nativesrc.Options{UserAgent: private.ua(), Proxy: private.Proxy, Headers: private.Headers, Insecure: private.Insecure}.ForProtectedSource(desc.URL, desc.Cookie)
	opt.ProtectClient(client)
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, desc.URL, nil)
	if err != nil {
		return protectedFailure(err)
	}
	opt.ApplyRequest(req)
	resp, err := client.Do(req)
	if err != nil {
		return protectedFailure(err)
	}
	if resp.StatusCode != http.StatusOK {
		_ = resp.Body.Close()
		return errors.New("horus: protected source request failed")
	}
	if isMP2T(resp) {
		src.reportPath(PathDirectMP2T)
		body := nativesrc.WrapIdleTimeout(resp.Body, nativesrc.DefaultSourceIdleTimeout)
		defer body.Close()
		return protectedFailure(ingest.Copy(body, chunkSize, publish))
	}
	rc, err := nativesrc.AdoptHTTP(ctx, resp, opt)
	if err == nil {
		rc = nativesrc.WrapIdleTimeout(rc, nativesrc.IdleBound(rc, nativesrc.DefaultSourceIdleTimeout))
		src.reportPath(PathNative)
		copyErr := ingest.Copy(rc, chunkSize, publish)
		_ = rc.Close()
		if ctx.Err() != nil || src.Backend == BackendNative || !nativesrc.IsFormat(copyErr) {
			return protectedFailure(copyErr)
		}
	} else if src.Backend == BackendNative {
		return errors.New("horus: protected source is unsupported by the native backend")
	}
	src.reportPath(PathFfmpegBack)
	return runFfmpeg(ctx, src, raw, ffmpegStallBound(true), chunkSize, publish)
}

func protectedFailure(err error) error {
	if err == nil {
		return nil
	}
	if errors.Is(err, io.EOF) {
		return io.EOF
	}
	if errors.Is(err, context.Canceled) {
		return context.Canceled
	}
	if errors.Is(err, context.DeadlineExceeded) {
		return context.DeadlineExceeded
	}
	return errors.New("horus: protected source connection failed")
}
