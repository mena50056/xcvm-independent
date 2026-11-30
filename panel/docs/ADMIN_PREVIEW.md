# Horus admin media preview

The existing authenticated `player` page now renders a small, standalone Horus
player. `player?status=1&id=…&type=…` returns the same readiness descriptor as
the document. Both paths require the existing player permission and send
`Cache-Control: no-store, private` and `Referrer-Policy: no-referrer`.

## Routing and readiness

`Domain/Stream/AdminPreview` selects an enabled, online source server with a
confirmed stream row. It reports separate preparing, stopped, source failure,
unassigned, offline server, and unavailable proxy states. Reading status does
not start or stop a channel. An on-demand channel may start through its existing
authenticated media request. Archive preview uses the archive owner even when
the live producer is stopped. Movie and episode previews preserve their VOD
container and range behavior.

When `enable_proxy` is set on the source, preview uses an attached, enabled,
online proxy with a port matching the panel's HTTP/HTTPS scheme. Every URL
includes the opaque parent route, including previews owned by MAIN. Missing
HTTPS never causes a downgrade or an origin fallback. The controller mints the
existing expiring, client-IP-bound viewer token using the **source node's** key.
Raw source URLs and shared streaming passwords are not sent to the player.

The edge renderer permits only exact `/admin/live`, `/admin/vod`,
`/admin/timeshift`, and `/admin/thumb` paths carrying a token-shaped `uitoken`.
The backend still performs cryptographic, expiry, IP, and stream checks. This
does not open management paths, password-only media requests, or subpaths.
HLS playlist rewrites keep scoped segment URLs on the same edge and parent.
Renderer generation 4 applies this to previously acknowledged profiles through
the normal verified, graceful nginx reload.

## Native load balancer requirement

Agent `0.16.0-independent.4` advertises `native_admin_preview`. Until the node
advertises this capability the page shows an update-required state instead of
emitting a broken URL. The agent treats fresh external FFmpeg ingest as ready
even when the fanout's built-in puller is not running. Media requests use
`-fanout-sock` (default `http.sock` beside `-fanout-ctl`); status, commands, and
supervision continue to use the separate control socket.

Older public fronts resolve the edge as the peer without dynamically reading
MAIN's proxy registry. For the scoped viewer-token admission only, the updated
agent honors `X-Real-IP` when the front's authoritative peer is an **enabled
proxy assigned to this node in the signed server replica**. Unknown, disabled,
or unrelated servers cannot spoof the viewer address. Token IP/expiry checks
remain mandatory; relay/password/loopback admission is unchanged.

## Player behavior

The player uses local Video.js assets, muted inline autoplay, responsive layout,
Arabic/English states, retry, and a first-picture timer. It polls preparing
status once per second for at most 45 seconds. A scoped HLS playlist preflight
allows the existing ring to prepare a complete segment without restarting its
producer. Fetches have an eight-second deadline and are aborted on exit/retry.
Actual codec support remains dependent on the browser; unsupported media gets
an actionable message. No automatic transcoding or source remapping is applied.

## Verification

* `php tests/admin-preview.php`: routing and readiness, including closed proxy
  failures, MAIN parent routes, IPv6, on-demand, and archive ownership.
* `python3 tests/admin-preview-http.py`: real controller/document over HTTP with
  isolated repositories, permissions, token scope, validation, and escaping.
* `python3 deployment/test_proxy_runtime.py`: real TLS upstream/nginx, all edge
  listener ports, HLS rewriting, and management/token refusal checks.
* `go test ./internal/clusteragent -run '^TestAdmin'`: token security, native
  media/ranges/archive, external producer readiness, separate real fanout muxes,
  and assigned-proxy IP resolution.

Deploy additive domain/view/assets before the controller and replace the legacy
`player.php` compatibility entry last. Back up source/runtime/database and both
agents first. Restart only the configuration agent and native node agent;
verify a held viewer connection, nginx master/fanout/encoder PIDs, and existing
business record hashes across deployment. Never run the full node configurator
as part of this update, because it restarts unrelated services.
