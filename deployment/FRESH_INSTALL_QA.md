# Fresh MAIN/LB acceptance — 2026-11-30

Candidate: `v0.1.0-lab.12`; bootstrap pin: `installer-public-v13`.
The latest complete installation run used application source
`b748e0d552a70ca841447a654a6746bdeb9c0987` and native agent
`0.16.0-independent.4`. The subsequent installer-patch correction changes the
patch metadata/tool and regression checks, without changing that tested
application or native runtime.
Source and release publication are separate. This report does not assert that
the candidate has been published or installed on any production host.

## Full installations

Two disposable KVM guests used the SHA-256-verified official Ubuntu 22.04
minimal cloud image, with a private network and separate Internet egress.
MAIN had 2 GiB RAM; the native LB had 1 GiB. No production host was modified.

- MAIN completed `install.py` with its verified local release bundle, provided
  lab TLS certificate and direct official Ubuntu package repositories.
- The actual PHP LB installer ran as `xcvm_lab` on MAIN, used a host key checked
  through the pinned QA SSH channel, transferred the embedded matching bundle,
  enrolled the native agent and received authenticated heartbeat/watchdog data.
- Both roles passed runtime hashes, active services and verified TLS checks.
  MAIN also passed Redis handler, Redis PING and initial streaming cache checks.
  yt-dlp and Deno were installed and executable.
- Native agent `.4` advertised `native_admin_preview`, `native_source_probe`
  and `native_stream_controls`. Signed source probing returned H.264 video and
  AAC audio without PHP on the LB. MySQL, Redis and the PHP listener on MAIN
  were bound to loopback; the LB had no PHP, MySQL or Redis installation.
- The initial MAIN database contained no streams or subscriber lines and one
  newly generated admin. Admin login/master-key permissions were 0600 and the
  private runtime directory was 0700. No deployed-host credentials or content
  were copied.
- Admin authentication succeeded. Dashboard, streams, servers and settings
  returned HTTP 200 through HTTPS after authentication.
- A synthetic local video/audio fixture on the LB was started and stopped
  through the authenticated panel API. Generated M3U entries delivered valid
  MPEG-TS packets and an HLS manifest with playable media segments on the LB.
- Both guests were rebooted. Services, Redis, cache and verified HTTPS returned;
  the existing stream recovered without a manual start. The full start/stop,
  generated TS playlist and HLS checks then passed again.
- Attempted fresh installation on both installed guests was refused without
  changing TLS/identity metadata or the native fanout PID.

## TLS and regression scope

The native front loaded a renewed private leaf and an atomically switched
certificate/key pair while an existing TLS TS response continued delivering
valid packets. The native PID remained unchanged. The CA and node key stayed
the same, and the private front was restored afterward.

Public ACME issuance was not attempted for private VM addresses. Public IP TLS
uses the previously verified MAIN ACME implementation, with node-specific paths,
challenge webroot and hot-loaded front deployment. Tests cover certificate trust,
IP identity, expiry, key matching, wrong-host rejection, atomic front switching
and two different node CAs in one trust bundle. Actual public issuance on a new
host still requires reachable provider firewall ports 80 and 443.

Regression suites cover packaging, native-agent selection, bootstrap refusal,
node trust and TLS renewal, update registration, cache profile and PHP LB guards.
CI runs those checks alongside the existing UI, proxy, AI and native-control
checks. Headless Chromium also authenticated against the newly installed MAIN,
verified the current IPTV-org form and default primary video/audio map, and
played actual native-LB preview media at desktop 1440px and mobile 390px/320px
viewport widths without horizontal overflow or JavaScript errors. This is a
viewport check, not a physical iOS/Android-device test.

## Installer patch compatibility

The separate `apply-lb-button.py --source` path had stale checksums and derived
an obsolete signal service from the monitor unit. The reviewed patch refreshes
the allowlisted file hashes, takes its remote source pin from
`repository.json`, and preserves an existing valid signal service, including
its dependency order and `Restart=always`. A missing service receives those
current defaults. Unexpected service users/commands are refused.

The actual patch was applied on the new isolated MAIN: all 15 files verified,
and the signal unit, MAIN service PIDs, TLS and private identity remained
unchanged. CI checks the patch allowlist, all source hashes, shared bootstrap
and native-asset release pins, and preservation of the current signal unit.

Private fixture credentials, VM keys, logs, state and generated media are kept
outside the source checkout and release packages. Lab diagnostics and VM disks
are retained locally for review; production data and the manual demo channel
are untouched.
