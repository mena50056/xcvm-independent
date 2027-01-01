# Horus protected source protocol, version 1

This directory contains source, a pinned FFmpeg patch and a reproducible Linux
build. It does not contain binaries, keys, media fixtures or a production release.
The protocol is compiled into **both FFmpeg and FFprobe**; it is not a wrapper
which decrypts a URL and passes it to another process.

```text
horus://v1/<16-lowercase-hex-key-id>/<base64url-payload>/source.<extension>
```

The protocol decrypts source metadata locally. Each MAIN/LB still connects to its
own source; no central media relay or video encryption is introduced.

## Wire format and keys

The unpadded, canonical base64url payload is `nonce[12] || ciphertext || tag[16]`.
Encryption is AES-256-GCM with the exact UTF-8 additional authenticated data
`horus:v1:<key-id>`. The plaintext starts with the four bytes `HRS1`, followed by
unique TLVs: one tag byte, a four-byte unsigned big-endian length and UTF-8 bytes.

| Tag | Field |
|---|---|
| 1 | Source URL, required |
| 2 | HTTP headers |
| 3 | User agent |
| 4 | FFmpeg Set-Cookie-style cookie values |
| 5 | HTTP proxy URL |

The decoded descriptor is at most 32,768 bytes and the complete URI is less than
65,536 bytes. Embedded NULs, duplicate/unknown tags, invalid controls, malformed
or noncanonical URIs and failed authentication are rejected. Explicit proxy URLs
must use `http://`; unsupported proxy schemes fail instead of being ignored.

`HORUS_SOURCE_KEY_DIR` may name an absolute **directory path**, never a key value.
The default is `/etc/horus/source-keys`. Each `<key-id>.key` holds exactly 32 raw
bytes and is a regular file with no group/world permissions, owned by the runtime
UID or root. The directory must have no group/other permissions. Final directory
and key symlinks are rejected. A root-owned `0600` key is intentionally unreadable
by a non-root encoder; provisioning must set the actual encoder UID/GID.

The protocol loads the key named in the authenticated URI. It does not require
that key to be the current `active` sealing key, so rotation may retain old keys
until existing streams and descriptors have been retired. Different nodes must
receive independent keys; do not embed a fleet-wide secret into the binaries.

## Supported input behavior

Version 1 accepts HTTP, HTTPS, local files and HLS data-key resources. Other input
schemes are refused. HTTP reconnect/timeout/TLS options are forwarded to FFmpeg's
normal nested HTTP implementation. Seeking and HTTP ranges use the normal nested
protocol. Redirect locations are exported only as newly sealed Horus URIs.

HLS child playlists, absolute/relative segments, initialization maps and encryption
keys are resolved against the decrypted base and resealed before the HLS demuxer
retains them. HTTP keepalive and Set-Cookie state remain internal to the process.
An HTTP playlist cannot switch the protected reader to a local file. HLS URL
buffers are increased to accommodate the authenticated descriptor; long URIs are
not silently truncated.

Native pullers and alternative binary-selection paths must explicitly advertise
support or route the still-opaque URI through a capable FFmpeg. Never decrypt to
a plaintext fallback command. `ffmpeg -protocols` and `ffprobe -protocols` must
both report the `horus` input protocol before enabling a protected workload.

## Deliberate diagnostic policy

Before any decryption or nested protocol access, protected input switches libav
logging to quiet **and removes custom logging callbacks**, including FFREPORT's
independent report callback. Only fixed generic open-failure messages are written
by this protocol. Encoder progress output and exit status remain available.
Detailed HTTP/HLS error text and `-show_log` output are deliberately unavailable
for protected inputs; administrators must use safe status/progress diagnostics.

FFprobe's protected output keeps its opaque input filename and technical fields
(codecs, dimensions, bitrate, duration, channels). Arbitrary source-controlled
metadata tags are omitted; validated two/three-letter language tags are retained.
This prevents a media tag from reintroducing a supplier URL into probe output.

This is argv/log/storage concealment, **not protection from full root compromise
of the host that decrypts the descriptor**. Such an attacker can instrument the
process or recover local key material. Tokens and keys are sensitive credentials.

## Reproducible build

The archive URL and SHA-256 are pinned in `source-lock.json`. `patch.py` verifies
every patch site before writing any changes; a different FFmpeg source requires
an explicit patch review. The builder preserves existing work instead of deleting
or replacing it. Python 3.10+ is supported: all archive members are validated
before extraction, links/special files/path escapes/duplicates are rejected, and
the PEP706 data filter is used when available. The older Python fallback writes
only prevalidated regular files with exclusive, no-follow opens.

```sh
python3 native/horus-protocol/build.py --work-dir /var/tmp/horus-build --profile lab
```

The **lab** profile is a small CPU build for real TS, HLS and VOD tests. It is not
a production codec/GPU bundle. The **production** profile keeps FFmpeg's built-in
codecs/demuxers/muxers/filters; external codec and hardware dependencies must be
installed and enabled through explicit `--configure-arg=...` options matching the
approved fleet. Preserve existing codec capabilities before replacing any build.

A common CPU production build with NASM, OpenSSL3 development files and x264
development files installed on the build host can be generated with:

```sh
python3 native/horus-protocol/build.py --work-dir /var/tmp/horus-cpu-build \
  --profile production --jobs 4 \
  --configure-arg=--enable-gpl --configure-arg=--enable-libx264
```

That profile uses libx264 for H.264 encoding and FFmpeg's native AAC encoder.
It does not certify GPU drivers, external codecs that were not enabled or
compatibility with a different distribution's runtime libraries.

Each output bundle includes `ffmpeg`, `ffprobe` and `horus-build.json` with source
pin, patch hashes, configure arguments, binary SHA-256/size and test-build scope.
Use custom label `7.1-hrs`, which is distinct from automatically refreshed vendor
labels. Distribute actual production artifacts through the signed package path;
do not commit compiled binaries or runtime keys.

## Real integration tests

Run on Linux with a system FFmpeg (fixture generation), Python `cryptography` and
the built custom FFmpeg/FFprobe bundle. All sources are synthetic loopback fixtures.

```sh
python3 tests/horus-protocol-engine.py \
  --bundle /var/tmp/horus-build/bundle-lab \
  --work-dir /var/tmp/horus-engine-acceptance
```

The test compares packet hashes/timestamps against unprotected input, exercises
FFprobe, HLS variants/encryption/ranges/redirects, key/tamper failures, FFREPORT,
real-time progress and live process arguments. Benchmark receipts compare the
same binary/media with and without protection; they do not claim zero overhead
or fleet-wide GPU/codec compatibility. Keep receipts/media/keys private.

With a full CPU production build, add `--production-cpu` to the engine test. It
also transcodes a protected synthetic source to H.264/AAC, probes the result,
checks duration/resolution/audio/language, and compares decoded output frames
against the unprotected control. Run `tests/horus-protocol-build.py` to exercise
both archive extraction paths independently of a compiler or network download.

## Source download failures

The build downloads the exact URL and SHA-256 from `source-lock.json`. Transient
connection failures may be retried up to three times with a 25-second timeout
and a short bounded backoff. Downloads use separate temporary files and are
verified before publication; an existing archive is never overwritten. TLS
certificate failures, a checksum mismatch and non-transient HTTP errors stop
the build. This download policy affects building a package, and does not
restart an installed engine or retry a panel action.
