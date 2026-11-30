# Fresh MAIN/LB acceptance — 2026-11-30

Candidate: `v0.1.0-lab.12`; bootstrap pin: `installer-public-v13`.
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
checks. This backend installation task does not include a browser visual audit.

Private fixture credentials, VM keys, logs, state and generated media are kept
outside the source checkout and release packages. Lab diagnostics and VM disks
are retained locally for review; production data and the manual demo channel
are untouched.
