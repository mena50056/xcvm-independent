#!/usr/bin/env python3
"""Real FFmpeg/FFprobe integration against synthetic local sources only.

Requires a custom build from native/horus-protocol/build.py, a system FFmpeg for
fixture generation, and Python cryptography. Never contacts panel servers.
All media, keys, packet hashes, process captures and reports stay in --work-dir.
"""
import argparse
import base64
import hashlib
import http.server
import json
import os
from pathlib import Path
import resource
import secrets
import ssl
import statistics
import struct
import subprocess
import threading
import time
import urllib.parse

from cryptography.hazmat.primitives.ciphers.aead import AESGCM

KID = "a123456789abcdef"
HEADER = "fixture-header-secret-74d9c21f"
COOKIE = "fixture-cookie-secret-71a3b625"
USER = "fixture-provider-user-9271"
PASSWORD = "fixture-provider-pass-2864"
QUERY = "fixture-query-secret-7841bc99"
AGENT = "fixture-agent-secret-72a9"
PATH_SECRET = "fixture-path-secret-6284"
PROXY_USER = "fixture-proxy-user-7214"
PROXY_PASS = "fixture-proxy-pass-7862"
MARKERS = [HEADER, COOKIE, USER, PASSWORD, QUERY, AGENT, PATH_SECRET, PROXY_USER, PROXY_PASS]


def seal(fields, key, kid=KID):
    body = bytearray(b"HRS1")
    for tag in sorted(fields):
        value = fields[tag].encode("utf-8")
        body += bytes([tag]) + struct.pack(">I", len(value)) + value
    nonce = secrets.token_bytes(12)
    payload = nonce + AESGCM(key).encrypt(nonce, bytes(body), ("horus:v1:" + kid).encode())
    ext = Path(urllib.parse.urlsplit(fields[1]).path).suffix.removeprefix(".").lower() or "ts"
    return "horus://v1/" + kid + "/" + base64.urlsafe_b64encode(payload).decode().rstrip("=") + "/source." + ext


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--bundle", type=Path, required=True)
    parser.add_argument("--work-dir", type=Path, required=True)
    parser.add_argument("--system-ffmpeg", default="/usr/bin/ffmpeg")
    parser.add_argument("--benchmark-runs", type=int, default=7)
    parser.add_argument("--production-cpu", action="store_true",
                        help="Also verify real libx264/AAC transcoding with a full CPU build")
    args = parser.parse_args()
    bundle, work = args.bundle.resolve(), args.work_dir.resolve()
    if os.name != "posix" or len(work.parts) < 3 or work == Path("/"):
        raise SystemExit("Use a dedicated Linux work directory")
    work.mkdir(parents=True, exist_ok=True)
    assert not (work / "engine-acceptance.json").exists(), "Preserve previous evidence; select a fresh work directory"
    fixtures = work / "fixtures"
    fixtures.mkdir(exist_ok=True)
    keys = work / "keys"
    keys.mkdir(mode=0o700, exist_ok=True)
    keys.chmod(0o700)
    key = secrets.token_bytes(32)
    key_file = keys / (KID + ".key")
    key_file.write_bytes(key)
    key_file.chmod(0o600)
    environment = dict(os.environ, HORUS_SOURCE_KEY_DIR=str(keys))
    ffmpeg, ffprobe = str(bundle / "ffmpeg"), str(bundle / "ffprobe")
    checks = []
    requests = []
    failures = []
    flaky = {"count": 0}
    stage = "fixtures"

    def fixture(command):
        result = subprocess.run(command, capture_output=True, timeout=90)
        if result.returncode:
            (work / "fixture-error.private.txt").write_bytes(result.stderr)
            raise AssertionError("Fixture generation failed; see private error")

    fixture([args.system_ffmpeg, "-hide_banner", "-loglevel", "error", "-f", "lavfi", "-i",
             "testsrc2=size=320x180:rate=25", "-f", "lavfi", "-i", "sine=frequency=997:sample_rate=48000",
             "-t", "8", "-c:v", "mpeg2video", "-g", "25", "-b:v", "500k", "-c:a", "mp2",
             "-b:a", "64k", "-metadata", "comment=" + HEADER, "-y", str(fixtures / "sample.ts")])
    fixture([args.system_ffmpeg, "-hide_banner", "-loglevel", "error", "-f", "lavfi", "-i",
             "testsrc2=size=320x180:rate=25", "-f", "lavfi", "-i", "sine=frequency=997:sample_rate=48000",
             "-t", "8", "-c:v", "libx264", "-preset", "ultrafast", "-g", "25", "-c:a", "aac",
             "-metadata", "comment=" + HEADER, "-metadata:s:a:0", "language=eng", "-movflags", "+faststart",
             "-y", str(fixtures / "sample.mp4")])
    fixture([args.system_ffmpeg, "-hide_banner", "-loglevel", "error", "-i", str(fixtures / "sample.ts"),
             "-c", "copy", "-hls_time", "2", "-hls_playlist_type", "vod", "-hls_segment_filename",
             str(fixtures / "segment_%02d.ts"), "-y", str(fixtures / "media.m3u8")])
    fixture([args.system_ffmpeg, "-hide_banner", "-loglevel", "error", "-i", str(fixtures / "sample.ts"),
             "-c", "copy", "-hls_time", "2", "-hls_playlist_type", "vod", "-hls_flags", "single_file",
             "-hls_segment_filename", str(fixtures / "combined.ts"), "-y", str(fixtures / "ranges.m3u8")])
    (fixtures / "master.m3u8").write_text("#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=800000\nmedia.m3u8\n", encoding="utf-8")
    (fixtures / "key.bin").write_bytes(secrets.token_bytes(16))
    (fixtures / "keyinfo.private").write_text("key.bin\n" + str(fixtures / "key.bin") + "\n", encoding="utf-8")
    fixture([args.system_ffmpeg, "-hide_banner", "-loglevel", "error", "-i", str(fixtures / "sample.ts"),
             "-c", "copy", "-hls_time", "2", "-hls_playlist_type", "vod", "-hls_key_info_file",
             str(fixtures / "keyinfo.private"), "-hls_segment_filename", str(fixtures / "encrypted_%02d.ts"),
             "-y", str(fixtures / "encrypted.m3u8")])
    (fixtures / "bad.m3u8").write_text("#EXTM3U\n#EXT-X-TARGETDURATION:2\n#EXTINF:2,\nmissing-" + QUERY + ".ts\n#EXT-X-ENDLIST\n", encoding="utf-8")
    local_playlist = "#EXTM3U\n#EXT-X-TARGETDURATION:8\n#EXTINF:8,\n" + (fixtures / "sample.ts").as_uri() + "\n#EXT-X-ENDLIST\n"
    (fixtures / "local-file.m3u8").write_text(local_playlist, encoding="utf-8")
    data_playlist = "data:application/vnd.apple.mpegurl;base64," + base64.b64encode(local_playlist.encode()).decode()
    (fixtures / "data-pivot.m3u8").write_text("#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=800000\n" + data_playlist + "\n", encoding="utf-8")
    local_token = seal({1: str(fixtures / "sample.ts")}, key)
    (fixtures / "token-file.m3u8").write_text("#EXTM3U\n#EXT-X-TARGETDURATION:8\n#EXTINF:8,\n" + local_token + "\n#EXT-X-ENDLIST\n", encoding="utf-8")
    (fixtures / "bench.ts").write_bytes((fixtures / "sample.ts").read_bytes() * 24)

    class Handler(http.server.BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"

        def log_message(self, *_):
            pass

        def do_GET(self):
            parts = urllib.parse.urlsplit(self.path)
            name = Path(urllib.parse.unquote(parts.path)).name
            valid = (self.headers.get("X-Protected-Header") == HEADER and
                     self.headers.get("User-Agent") == AGENT and COOKIE in self.headers.get("Cookie", ""))
            if "dynamicRequired=1" in parts.query:
                valid = valid and "fixture-dynamic-cookie" in self.headers.get("Cookie", "")
            requests.append({"name": name, "authorized": valid, "range": bool(self.headers.get("Range")),
                             "connection": self.client_address[1], "proxy": bool(self.headers.get("Proxy-Authorization")),
                             "header_ok": self.headers.get("X-Protected-Header") == HEADER,
                             "agent_ok": self.headers.get("User-Agent") == AGENT,
                             "cookie_ok": COOKIE in self.headers.get("Cookie", "")})
            if not valid:
                self.send_error(403)
                return
            if parts.scheme:
                expected_proxy = "Basic " + base64.b64encode((PROXY_USER + ":" + PROXY_PASS).encode()).decode()
                if self.headers.get("Proxy-Authorization") != expected_proxy:
                    self.send_response(407)
                    self.send_header("Proxy-Authenticate", 'Basic realm="fixture"')
                    self.send_header("Content-Length", "0")
                    self.end_headers()
                    return
            if name == "redirect.m3u8":
                self.send_response(302)
                self.send_header("Location", "/" + PATH_SECRET + "/nested/media.m3u8?token=" + QUERY)
                self.send_header("Content-Length", "0")
                self.end_headers()
                return
            if name == "absolute.m3u8":
                body = (fixtures / "media.m3u8").read_text(encoding="utf-8")
                body = "\n".join(line if not line.endswith(".ts") else origin(line) for line in body.splitlines()) + "\n"
                payload = body.encode()
            elif name == "setcookie.m3u8":
                text = (fixtures / "media.m3u8").read_text(encoding="utf-8")
                payload = ("\n".join(line if not line.endswith(".ts") else line + "?dynamicRequired=1"
                                      for line in text.splitlines()) + "\n").encode()
            else:
                target = fixtures / ("sample.ts" if name == "flaky.ts" else name)
                if not target.is_file() or target.suffix == ".private":
                    self.send_error(404)
                    return
                payload = target.read_bytes()
            start, end = 0, len(payload) - 1
            if self.headers.get("Range"):
                raw = self.headers["Range"].removeprefix("bytes=").split("-", 1)
                start = int(raw[0] or 0)
                if raw[1]: end = min(end, int(raw[1]))
                if start > end:
                    self.send_error(416)
                    return
                self.send_response(206)
                self.send_header("Content-Range", f"bytes {start}-{end}/{len(payload)}")
            else:
                self.send_response(200)
            self.send_header("Content-Length", str(end - start + 1))
            self.send_header("Accept-Ranges", "bytes")
            self.send_header("Content-Type", "application/vnd.apple.mpegurl" if name.endswith("m3u8") else "application/octet-stream")
            if name == "setcookie.m3u8":
                self.send_header("Set-Cookie", "dynamic=fixture-dynamic-cookie; Path=/")
            self.end_headers()
            try:
                if name == "flaky.ts" and flaky["count"] == 0:
                    flaky["count"] += 1
                    self.wfile.write(payload[start:(start + end) // 2])
                    self.wfile.flush()
                    self.close_connection = True
                else:
                    self.wfile.write(payload[start:end + 1])
            except (BrokenPipeError, ConnectionResetError):
                pass

    server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    port = server.server_address[1]
    fixture(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
             "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1,DNS:localhost",
             "-keyout", str(work / "tls.key.private"), "-out", str(work / "tls.crt.private")])
    tls_server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    tls_context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls_context.load_cert_chain(work / "tls.crt.private", work / "tls.key.private")
    tls_server.socket = tls_context.wrap_socket(tls_server.socket, server_side=True)
    threading.Thread(target=tls_server.serve_forever, daemon=True).start()

    def origin(name):
        return f"http://{USER}:{PASSWORD}@127.0.0.1:{port}/{PATH_SECRET}/{name}?token={QUERY}"

    def fields(name):
        return {1: origin(name), 2: "X-Protected-Header: " + HEADER + "\r\n", 3: AGENT,
                4: "sourcecookie=" + COOKIE + "; path=/;"}

    def raw_options(values):
        result = []
        for tag, option in ((2, "-headers"), (3, "-user_agent"), (4, "-cookies"), (5, "-http_proxy")):
            if tag in values: result += [option, values[tag]]
        return result

    def clean(data):
        return all(marker.encode() not in data for marker in MARKERS)

    def run(name, command, *, protected=True, success=True, extra_env=None, timeout=35):
        env = dict(environment, **(extra_env or {}))
        result = subprocess.run(command, capture_output=True, env=env, cwd=work, timeout=timeout)
        (work / (name + ".stdout.private")).write_bytes(result.stdout)
        (work / (name + ".stderr.private")).write_bytes(result.stderr)
        if bool(result.returncode == 0) != success:
            raise AssertionError(name + ": unexpected exit status; inspect private captures")
        if protected:
            assert clean(result.stdout + result.stderr), name + ": plaintext secret in tool output"
            assert clean(b"\0".join(str(arg).encode() for arg in command)), name + ": plaintext secret in argv"
        return result

    def packets(name, values, extra=None):
        extra = extra or []
        flaky["count"] = 0
        plain = run(name + "-baseline", [ffmpeg, "-hide_banner", "-loglevel", "error", *extra,
                    *raw_options(values), "-i", values[1], "-map", "0", "-c", "copy", "-f", "framehash", "-"], protected=False)
        token = seal(values, key)
        flaky["count"] = 0
        hidden = run(name, [ffmpeg, "-hide_banner", "-loglevel", "debug", *extra, "-i", token,
                           "-map", "0", "-c", "copy", "-f", "framehash", "-"])
        a = [line for line in plain.stdout.splitlines() if line and not line.startswith(b"#")]
        b = [line for line in hidden.stdout.splitlines() if line and not line.startswith(b"#")]
        assert a and a == b, name + ": packet timestamps/content differ"
        checks.append({"case": name, "accepted": True, "identical_packets": len(a)})
        return token

    try:
        for binary in (ffmpeg, ffprobe):
            result = run("protocols-" + Path(binary).name, [binary, "-hide_banner", "-protocols"])
            assert b"horus" in result.stdout.split()
        stage = "http-ts"
        token = packets("http-ts", fields("sample.ts"), ["-reconnect", "1", "-reconnect_streamed", "1", "-reconnect_delay_max", "1"])
        stage = "http-reconnect"
        packets("http-reconnect", fields("flaky.ts"), ["-reconnect", "1", "-reconnect_streamed", "1", "-reconnect_delay_max", "1"])
        stage = "https-ts"
        https_fields = fields("sample.ts")
        https_fields[1] = https_fields[1].replace("http://", "https://").replace(":" + str(port), ":" + str(tls_server.server_address[1]))
        packets("https-ts", https_fields, ["-tls_verify", "1", "-ca_file", str(work / "tls.crt.private")])
        stage = "http-proxy"
        proxy_fields = fields("sample.ts")
        proxy_fields[1] = proxy_fields[1].replace("127.0.0.1:" + str(port), "unresolvable-fixture.invalid")
        proxy_fields[4] = "sourcecookie=" + COOKIE
        proxy_fields[5] = f"http://{PROXY_USER}:{PROXY_PASS}@127.0.0.1:{port}"
        packets("http-proxy", proxy_fields)
        assert any(r["proxy"] for r in requests), "HTTP proxy credentials were not exercised"
        stage = "file-vod"
        file_fields = {1: str(fixtures / "sample.mp4")}
        packets("file-vod", file_fields)
        stage = "http-vod-seek"
        packets("http-vod-seek", fields("sample.mp4"), ["-ss", "4", "-t", "2"])
        for name in ("media.m3u8", "master.m3u8", "absolute.m3u8", "encrypted.m3u8", "ranges.m3u8", "redirect.m3u8", "setcookie.m3u8"):
            stage = name
            packets("hls-" + name.removesuffix(".m3u8"), fields(name))
        stage = "long-hls-descriptor"
        long_fields = fields("master.m3u8")
        long_fields[2] += "X-Padding: " + "x" * 6000 + "\r\n"
        packets("hls-long-descriptor", long_fields)
        stage = "ffprobe"
        movie_token = seal(fields("sample.mp4"), key)
        report = run("ffprobe-json", [ffprobe, "-loglevel", "debug", "-show_format", "-show_streams", "-of", "json", movie_token])
        probe = json.loads(report.stdout)
        assert probe["format"]["filename"] == movie_token
        assert {s["codec_name"] for s in probe["streams"]} == {"h264", "aac"}
        assert any(s.get("tags", {}).get("language") == "eng" for s in probe["streams"])
        assert not probe["format"].get("tags"), "Protected arbitrary metadata tags must be omitted"
        checks.append({"case": "ffprobe-json", "accepted": True, "opaque_filename": True, "codec_and_language_preserved": True})
        stage = "negative-cases"
        negative = {
            "wrong-key": seal(fields("sample.ts"), secrets.token_bytes(32)),
            "unknown-key": seal(fields("sample.ts"), key, "b123456789abcdef"),
            "tampered": token[:50] + ("A" if token[50] != "A" else "B") + token[51:],
            "truncated": "horus://v1/a",
            "not-found": seal(fields("missing.ts"), key),
            "bad-hls-segment": seal(fields("bad.m3u8"), key),
            "hls-network-file": seal(fields("local-file.m3u8"), key),
            "hls-data-file-pivot": seal(fields("data-pivot.m3u8"), key),
            "hls-presealed-file-pivot": seal(fields("token-file.m3u8"), key),
        }
        for name, bad in negative.items():
            run("negative-" + name, [ffprobe, "-loglevel", "debug", "-show_error", "-of", "json", bad], success=False)
            checks.append({"case": name, "accepted": True, "failed_closed": True})
        unsupported_proxy = dict(fields("sample.ts"), **{})
        unsupported_proxy[5] = "socks5://127.0.0.1:1"
        run("negative-proxy-scheme", [ffprobe, "-loglevel", "debug", seal(unsupported_proxy, key)], success=False)
        checks.append({"case": "unsupported-proxy-scheme", "accepted": True, "failed_closed": True})
        run("negative-untrusted-tls", [ffprobe, "-loglevel", "debug", "-tls_verify", "1", seal(https_fields, key)], success=False)
        checks.append({"case": "TLS-verification-preserved", "accepted": True, "failed_closed": True})
        key_file.chmod(0o644)
        run("negative-key-permissions", [ffprobe, "-loglevel", "debug", token], success=False)
        key_file.chmod(0o600)
        checks.append({"case": "key-permissions", "accepted": True, "failed_closed": True})
        keys.chmod(0o755)
        run("negative-key-dir-permissions", [ffprobe, "-loglevel", "debug", token], success=False)
        keys.chmod(0o700)
        checks.append({"case": "key-dir-permissions", "accepted": True, "failed_closed": True})
        missing_dir = work / "missing-keys"
        run("negative-missing-key-dir", [ffprobe, "-loglevel", "debug", token], success=False,
            extra_env={"HORUS_SOURCE_KEY_DIR": str(missing_dir)})
        checks.append({"case": "missing-key-dir", "accepted": True, "failed_closed": True})
        symlink_kid = "c123456789abcdef"
        (keys / (symlink_kid + ".key")).symlink_to(key_file)
        run("negative-symlink-key", [ffprobe, "-loglevel", "debug", seal(fields("sample.ts"), key, symlink_kid)], success=False)
        checks.append({"case": "symlink-key", "accepted": True, "failed_closed": True})
        stage = "ffreport"
        log_path = work / "protected-engine-report.log"
        run("ffreport", [ffmpeg, "-report", "-loglevel", "debug", "-i", token,
                         "-t", "1", "-c", "copy", "-f", "null", "-"],
            extra_env={"FFREPORT": "file=" + str(log_path) + ":level=48"})
        assert log_path.exists() and clean(log_path.read_bytes()), "Plaintext in FFREPORT"
        checks.append({"case": "ffreport-debug", "accepted": True, "source_secrets_absent": True})
        for name in ("not-found", "bad-hls-segment"):
            fail_report = work / ("protected-failure-" + name + ".log")
            run("ffreport-" + name, [ffprobe, "-report", "-loglevel", "debug", "-show_error", "-of", "json", negative[name]],
                success=False, extra_env={"FFREPORT": "file=" + str(fail_report) + ":level=48"})
            assert fail_report.exists() and clean(fail_report.read_bytes()), "Plaintext in failure FFREPORT"
            checks.append({"case": "ffreport-" + name, "accepted": True, "source_secrets_absent": True})
        stage = "process-argv-and-progress"
        progress = work / "progress.private"
        proc = subprocess.Popen([ffmpeg, "-hide_banner", "-loglevel", "debug", "-re", "-i", token,
                                 "-t", "4", "-progress", str(progress), "-c", "copy", "-f", "null", "-"],
                                cwd=work, env=environment, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        time.sleep(1.3)
        assert proc.poll() is None, "Protected real-time playback exited prematurely"
        argv = Path(f"/proc/{proc.pid}/cmdline").read_bytes()
        assert b"horus://v1/" in argv and clean(argv)
        out, err = proc.communicate(timeout=20)
        assert proc.returncode == 0 and clean(out + err)
        assert "progress=end" in progress.read_text(encoding="utf-8")
        checks.append({"case": "real-time-playback", "accepted": True, "argv_opaque": True, "progress_completed": True})
        transcode_metrics = None
        if args.production_cpu:
            stage = "production-CPU-transcode"
            encoders = run("production-encoders", [ffmpeg, "-hide_banner", "-encoders"])
            assert b"libx264" in encoders.stdout and b" aac " in encoders.stdout
            transcode_metrics = {}
            outputs = {}
            for label in ("plain", "protected"):
                output = work / ("transcoded-" + label + ".mp4")
                source = fields("sample.mp4")
                address = source[1] if label == "plain" else seal(source, key)
                options = raw_options(source) if label == "plain" else []
                arguments = [ffmpeg, "-hide_banner", "-loglevel", "debug" if label == "protected" else "error",
                             *options, "-i", address, "-map", "0:v:0", "-map", "0:a:0", "-t", "4",
                             "-c:v", "libx264", "-preset", "veryfast", "-crf", "24", "-pix_fmt", "yuv420p",
                             "-threads", "2", "-c:a", "aac", "-b:a", "96k", "-movflags", "+faststart", str(output)]
                before = resource.getrusage(resource.RUSAGE_CHILDREN)
                start = time.perf_counter()
                run("production-transcode-" + label, arguments, protected=label == "protected")
                after = resource.getrusage(resource.RUSAGE_CHILDREN)
                transcode_metrics[label] = {"wall_seconds": time.perf_counter() - start,
                                            "CPU_seconds": after.ru_utime + after.ru_stime - before.ru_utime - before.ru_stime}
                outputs[label] = output
            protected_output = seal({1: str(outputs["protected"])}, key)
            inspection = run("production-transcode-probe", [ffprobe, "-loglevel", "debug", "-show_format",
                             "-show_streams", "-of", "json", protected_output])
            info = json.loads(inspection.stdout)
            assert {s["codec_name"] for s in info["streams"]} == {"h264", "aac"}
            video = next(s for s in info["streams"] if s["codec_type"] == "video")
            audio = next(s for s in info["streams"] if s["codec_type"] == "audio")
            assert (video["width"], video["height"]) == (320, 180)
            assert audio["sample_rate"] == "48000" and audio["channels"] == 1
            assert 3.9 <= float(info["format"]["duration"]) <= 4.2
            assert info["format"]["filename"] == protected_output
            assert audio.get("tags", {}).get("language") == "eng"
            frame_hashes = {}
            for label, output in outputs.items():
                decoded = run("production-decoded-" + label, [ffmpeg, "-hide_banner", "-loglevel", "debug",
                              "-i", seal({1: str(output)}, key), "-map", "0", "-f", "framehash", "-"])
                frame_hashes[label] = [line for line in decoded.stdout.splitlines() if line and not line.startswith(b"#")]
            assert frame_hashes["plain"] and frame_hashes["plain"] == frame_hashes["protected"], "Decoded transcodes differ"
            checks.append({"case": "production-H264-AAC-transcode", "accepted": True,
                           "identical_decoded_frames": len(frame_hashes["plain"]), "CPU_only": True})
            checks.append({"case": "production-transcode-FFprobe", "accepted": True,
                           "technical_fields_and_language_preserved": True, "source_secrets_absent": True})
        stage = "benchmark"
        bench = {1: str(fixtures / "bench.ts")}
        bench_token = seal(bench, key)
        samples = {"plain": [], "protected": []}
        for iteration in range(args.benchmark_runs):
            # Alternate order to reduce warm-cache bias.
            for label in (["plain", "protected"] if iteration % 2 == 0 else ["protected", "plain"]):
                source = bench[1] if label == "plain" else bench_token
                before = resource.getrusage(resource.RUSAGE_CHILDREN)
                start = time.perf_counter()
                r = subprocess.run([ffmpeg, "-hide_banner", "-loglevel", "quiet", "-i", source,
                                    "-map", "0", "-c", "copy", "-f", "null", "-"],
                                   env=environment, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=30)
                after = resource.getrusage(resource.RUSAGE_CHILDREN)
                assert r.returncode == 0 and clean(r.stderr)
                samples[label].append({"wall_seconds": time.perf_counter() - start,
                                       "CPU_seconds": after.ru_utime + after.ru_stime - before.ru_utime - before.ru_stime})
        median = {label: {field: statistics.median(s[field] for s in rows) for field in ("wall_seconds", "CPU_seconds")}
                  for label, rows in samples.items()}
        metrics = {"runs_each": args.benchmark_runs, "input_bytes": (fixtures / "bench.ts").stat().st_size,
                   "same_binary_and_media": True, "media_encryption": False, "central_relay": False,
                   "median": median, "wall_ratio": median["protected"]["wall_seconds"] / median["plain"]["wall_seconds"],
                   "CPU_ratio": median["protected"]["CPU_seconds"] / max(median["plain"]["CPU_seconds"], 0.000001)}
        checks.append({"case": "benchmark", "accepted": True})
        hls_samples = {"plain": [], "protected": []}
        hls_fields = fields("master.m3u8")
        hls_token = seal(hls_fields, key)
        for iteration in range(args.benchmark_runs):
            for label in (["plain", "protected"] if iteration % 2 == 0 else ["protected", "plain"]):
                source = hls_fields[1] if label == "plain" else hls_token
                options = raw_options(hls_fields) if label == "plain" else []
                before = resource.getrusage(resource.RUSAGE_CHILDREN)
                start = time.perf_counter()
                r = subprocess.run([ffmpeg, "-hide_banner", "-loglevel", "quiet", *options, "-i", source,
                                    "-map", "0", "-c", "copy", "-f", "null", "-"],
                                   env=environment, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=30)
                after = resource.getrusage(resource.RUSAGE_CHILDREN)
                assert r.returncode == 0 and clean(r.stderr)
                hls_samples[label].append({"wall_seconds": time.perf_counter() - start,
                                           "CPU_seconds": after.ru_utime + after.ru_stime - before.ru_utime - before.ru_stime})
        hls_median = {label: {field: statistics.median(s[field] for s in rows) for field in ("wall_seconds", "CPU_seconds")}
                      for label, rows in hls_samples.items()}
        hls_metrics = {"runs_each": args.benchmark_runs, "same_binary_and_media": True,
                       "median": hls_median, "wall_ratio": hls_median["protected"]["wall_seconds"] / hls_median["plain"]["wall_seconds"],
                       "CPU_ratio": hls_median["protected"]["CPU_seconds"] / max(hls_median["plain"]["CPU_seconds"], 0.000001)}
        checks.append({"case": "HLS-benchmark", "accepted": True})
        assert all(req["authorized"] for req in requests), "Source fetch identity was not preserved"
        result = {"accepted": True, "production_contacted": False, "tests": len(checks), "checks": checks,
                  "HTTP_requests": len(requests), "HTTP_range_requests": sum(r["range"] for r in requests),
                  "benchmark": metrics, "HLS_benchmark": hls_metrics,
                  "build_scope": ("production CPU libx264/native AAC verified on Ubuntu24; GPU/otherOS not certified"
                                  if args.production_cpu else "minimal-lab; full production codecs/GPU not verified"),
                  "production_CPU_transcode_verified": args.production_cpu,
                  "production_transcode_metrics": transcode_metrics,
                  "root_compromise_protection": False, "detailed_protected_libav_logs": "deliberately suppressed",
                  "keys_persisted_only_in_private_work_dir": True}
        (work / "engine-acceptance.json").write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
        print(json.dumps(result))
    except Exception as error:
        import traceback
        (work / "requests.private.json").write_text(json.dumps(requests, indent=2), encoding="utf-8")
        (work / "engine-error.private.txt").write_text(traceback.format_exc(), encoding="utf-8")
        print(json.dumps({"accepted": False, "stage": stage, "error_type": type(error).__name__,
                          "completed_checks": len(checks), "details": "See private engine-error.private.txt"}))
        raise SystemExit(1)
    finally:
        server.shutdown()
        server.server_close()
        tls_server.shutdown()
        tls_server.server_close()


if __name__ == "__main__":
    main()
