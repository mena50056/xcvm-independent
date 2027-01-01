#!/usr/bin/env python3
"""Pinned-source download behavior only: localhost HTTP and injected TLS failures.

No upstream source is fetched and no FFmpeg/FFprobe build is invoked.
"""
import contextlib
import hashlib
import http.server
import io
import json
from pathlib import Path
import socket
import ssl
import sys
import tempfile
import threading
import types
import unittest
import urllib.error
import urllib.request
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "native/horus-protocol"))
import build

LOCK = json.loads((build.HERE / "source-lock.json").read_text())
BODY = b"isolated pinned source fixture\n" * 4096
SHA = hashlib.sha256(BODY).hexdigest()
REAL_URLOPEN = urllib.request.urlopen


class Response(io.BytesIO):
    def __init__(self, body):
        super().__init__(body)
        self.headers = {"Content-Length": str(len(body))}


class DownloadTests(unittest.TestCase):
    def setUp(self):
        self.contexts = contextlib.ExitStack()
        self.addCleanup(self.contexts.close)
        self.temporary = tempfile.TemporaryDirectory(prefix="horus-source-test-")
        self.root = Path(self.temporary.name)
        self.archive = self.root / "ffmpeg-fixture.tar.xz"
        self.sleep = self.contexts.enter_context(mock.patch.object(build.time, "sleep"))
        self.addCleanup(self.temporary.cleanup)

    def no_parts(self):
        self.assertEqual(list(self.root.glob(".*.part")), [])

    def fetch(self):
        return build.download_source(self.archive, LOCK["url"], SHA)

    def assert_pinned_request(self, url, kwargs):
        self.assertEqual(url, LOCK["url"])
        self.assertEqual(kwargs["timeout"], 25.0)
        context = kwargs["context"]
        self.assertEqual(context.verify_mode, ssl.CERT_REQUIRED)
        self.assertTrue(context.check_hostname)

    def http_source(self, replies):
        # Only this controlled opener maps the pinned HTTPS URL to localhost.
        # The production helper still receives, and retries, the unchanged URL.
        owner = self
        scenarios = list(replies)
        requests = []
        stages = []

        class Handler(http.server.BaseHTTPRequestHandler):
            def log_message(self, *_args):
                pass

            def do_GET(self):
                requests.append({"path": self.path, "range": self.headers.get("Range")})
                status, content, length = scenarios.pop(0)
                self.send_response(status)
                self.send_header("Content-Length", str(len(content) if length is None else length))
                self.send_header("Retry-After", "999")
                self.end_headers()
                self.wfile.write(content)
                self.wfile.flush()

        server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        worker = threading.Thread(target=server.serve_forever, daemon=True)
        worker.start()

        def stop():
            server.shutdown()
            server.server_close()
            worker.join(2)
            self.assertFalse(worker.is_alive())

        self.addCleanup(stop)

        def opener(url, **kwargs):
            owner.assert_pinned_request(url, kwargs)
            parts = list(owner.root.glob(".*.part"))
            owner.assertEqual(len(parts), 1)
            stages.append((parts[0].name, parts[0].stat().st_size))
            return REAL_URLOPEN("http://127.0.0.1:" + str(server.server_port) + "/source", timeout=kwargs["timeout"])

        return opener, requests, stages

    def test_timeout_then_real_http_success_uses_same_pin_and_tls(self):
        opener, requests, stages = self.http_source([(200, BODY, None)])
        calls = []

        def first_timeout(url, **kwargs):
            self.assert_pinned_request(url, kwargs)
            calls.append(url)
            if len(calls) == 1:
                raise urllib.error.URLError(TimeoutError("TLS connection timed out"))
            return opener(url, **kwargs)

        with mock.patch.object(build.urllib.request, "urlopen", side_effect=first_timeout):
            self.assertEqual(self.fetch(), self.archive)
        self.assertEqual(self.archive.read_bytes(), BODY)
        self.assertEqual(calls, [LOCK["url"], LOCK["url"]])
        self.assertEqual(len(requests), 1)
        self.assertEqual(stages[0][1], 0)
        self.sleep.assert_called_once_with(1.0)
        self.no_parts()

    def test_transient_http_statuses_retry_with_bounded_backoff(self):
        for status in (429, 502, 503, 504):
            with self.subTest(status=status):
                self.archive.unlink(missing_ok=True)
                self.sleep.reset_mock()
                opener, requests, _ = self.http_source([(status, b"", None), (200, BODY, None)])
                with mock.patch.object(build.urllib.request, "urlopen", side_effect=opener):
                    self.fetch()
                self.assertEqual(len(requests), 2)
                self.assertEqual(self.archive.read_bytes(), BODY)
                self.sleep.assert_called_once_with(1.0)
                self.no_parts()

    def test_real_partial_response_restarts_with_a_fresh_empty_stage(self):
        opener, requests, stages = self.http_source([(200, b"partial unrelated prefix", len(BODY)), (200, BODY, None)])
        with mock.patch.object(build.urllib.request, "urlopen", side_effect=opener):
            self.fetch()
        self.assertEqual(self.archive.read_bytes(), BODY)
        self.assertEqual([stage[1] for stage in stages], [0, 0])
        self.assertNotEqual(stages[0][0], stages[1][0])
        self.assertTrue(all(request["range"] is None for request in requests))
        self.assertEqual([request["path"] for request in requests], ["/source", "/source"])
        self.no_parts()

    def test_retry_exhaustion_is_three_attempts_and_no_archive(self):
        error = urllib.error.URLError(socket.timeout("network timeout"))
        with mock.patch.object(build.urllib.request, "urlopen", side_effect=error) as opened:
            with self.assertRaises(urllib.error.URLError):
                self.fetch()
        self.assertEqual(opened.call_count, 3)
        self.assertEqual(self.sleep.call_args_list, [mock.call(1.0), mock.call(2.0)])
        self.assertFalse(self.archive.exists())
        self.no_parts()

    def test_connection_reset_is_retried_but_filesystem_failure_is_not(self):
        with mock.patch.object(build.urllib.request, "urlopen", side_effect=[ConnectionResetError("peer reset"), Response(BODY)]) as opened:
            self.fetch()
        self.assertEqual(opened.call_count, 2)
        self.no_parts()
        self.archive.unlink()
        self.sleep.reset_mock()
        with mock.patch.object(build.os, "link", side_effect=PermissionError("publication denied")), mock.patch.object(build.urllib.request, "urlopen", return_value=Response(BODY)) as opened:
            with self.assertRaises(PermissionError):
                self.fetch()
        self.assertEqual(opened.call_count, 1)
        self.sleep.assert_not_called()
        self.assertFalse(self.archive.exists())
        self.no_parts()

    def test_corrupt_complete_download_fails_without_retry_or_publication(self):
        opener, requests, _ = self.http_source([(200, b"complete but wrong source", None)])
        with mock.patch.object(build.urllib.request, "urlopen", side_effect=opener):
            with self.assertRaisesRegex(SystemExit, "checksum mismatch"):
                self.fetch()
        self.assertEqual(len(requests), 1)
        self.sleep.assert_not_called()
        self.assertFalse(self.archive.exists())
        self.no_parts()

    def test_cached_valid_and_invalid_archives_are_preserved_without_network(self):
        for body, valid in [(BODY, True), (b"operator-owned invalid archive", False)]:
            with self.subTest(valid=valid):
                self.archive.write_bytes(body)
                before = self.archive.stat()
                with mock.patch.object(build.urllib.request, "urlopen", side_effect=AssertionError("Unexpected network")):
                    if valid:
                        self.assertEqual(self.fetch(), self.archive)
                    else:
                        with self.assertRaisesRegex(SystemExit, "checksum mismatch"):
                            self.fetch()
                self.assertEqual(self.archive.read_bytes(), body)
                self.assertEqual(self.archive.stat().st_mtime_ns, before.st_mtime_ns)
                self.no_parts()

    def test_publication_race_cannot_replace_another_cached_archive(self):
        def race(url, **kwargs):
            self.assert_pinned_request(url, kwargs)
            self.archive.write_bytes(b"concurrent operator archive")
            return Response(BODY)

        with mock.patch.object(build.urllib.request, "urlopen", side_effect=race) as opened:
            with self.assertRaisesRegex(SystemExit, "checksum mismatch"):
                self.fetch()
        self.assertEqual(opened.call_count, 1)
        self.assertEqual(self.archive.read_bytes(), b"concurrent operator archive")
        self.no_parts()

    def test_certificate_failures_and_nontransient_statuses_are_not_retried(self):
        for error in [ssl.SSLCertVerificationError(1, "untrusted certificate"),
                      urllib.error.URLError(ssl.SSLCertVerificationError(1, "hostname mismatch")),
                      *[urllib.error.HTTPError(LOCK["url"], code, "refused", {}, None) for code in [403, 404, 500]]]:
            with self.subTest(error=type(error).__name__, code=getattr(error, "code", None)):
                self.sleep.reset_mock()
                with mock.patch.object(build.urllib.request, "urlopen", side_effect=error) as opened:
                    with self.assertRaises(type(error)):
                        self.fetch()
                self.assertEqual(opened.call_count, 1)
                self.sleep.assert_not_called()
                self.assertFalse(self.archive.exists())
                self.no_parts()

    def test_socket_read_budget_decreases_and_a_late_transfer_is_not_published(self):
        response = Response(BODY)
        sock = mock.Mock()
        response.fp = types.SimpleNamespace(raw=types.SimpleNamespace(_sock=sock))
        with mock.patch.object(build.urllib.request, "urlopen", return_value=response), mock.patch.object(build.time, "monotonic", side_effect=[0, 5, 6, 7, 8]):
            self.fetch()
        self.assertEqual(sock.settimeout.call_args_list, [mock.call(20.0), mock.call(18.0)])
        self.archive.unlink()
        with mock.patch.object(build, "SOURCE_DOWNLOAD_ATTEMPTS", 1), mock.patch.object(build.urllib.request, "urlopen", return_value=Response(BODY)), mock.patch.object(build.time, "monotonic", side_effect=[0, 0, 26]):
            with self.assertRaises(TimeoutError):
                self.fetch()
        self.assertFalse(self.archive.exists())
        self.no_parts()

    def test_insecure_url_is_rejected_without_network(self):
        with mock.patch.object(build.urllib.request, "urlopen") as opened:
            with self.assertRaisesRegex(ValueError, "HTTPS"):
                build.download_source(self.archive, "http://example.invalid/source", SHA)
        opened.assert_not_called()
        self.no_parts()


if __name__ == "__main__":
    unittest.main()
