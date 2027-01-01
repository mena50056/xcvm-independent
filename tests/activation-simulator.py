#!/usr/bin/env python3
"""Local simulator boundaries: synthetic codes, fake upstream, real loopback HTTP.

No activation service or production endpoint is contacted by this suite.
"""
import copy
import http.client
import importlib.util
import io
import json
import os
from pathlib import Path
import socket
import ssl
import sys
import tempfile
import threading
import unittest
import urllib.error


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("activation_simulator", ROOT / "tools/activation-simulator/server.py")
sim = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = sim
SPEC.loader.exec_module(sim)

CODES = frozenset({"0012345678", "0098765432"})
PAYLOAD = {"action": "check", "code": "0012345678", "mac": "02:71:72:73:74:75", "device_id": "SYNTHETIC-DEVICE-001"}


class Response(io.BytesIO):
    def __init__(self, body=b'{"status":"SUCCESS","valid":true}', status=200):
        super().__init__(body)
        self.status = status
        self.headers = {"Content-Type": "application/json", "Content-Length": str(len(body))}

    def getcode(self):
        return self.status


class Opener:
    def __init__(self, response=None, error=None):
        self.response = response if response is not None else Response()
        self.error = error
        self.calls = []

    def open(self, request, timeout):
        self.calls.append((request, timeout))
        if self.error:
            raise self.error
        return self.response


class BoundaryTests(unittest.TestCase):
    def test_origin_is_https_origin_only(self):
        self.assertEqual(sim.validate_origin("https://example.invalid/"), "https://example.invalid")
        self.assertEqual(sim.validate_origin("https://example.invalid:8443"), "https://example.invalid:8443")
        for bad in ("http://example.invalid", "https://user:pass@example.invalid", "https://example.invalid/api", "https://example.invalid?x=1", "https://example.invalid#x", "https://example.invalid\r\nx:1", "//example.invalid", "https://"):
            with self.subTest(origin=bad), self.assertRaises(ValueError):
                sim.validate_origin(bad)

    def test_payload_preserves_code_bytes_and_is_not_mutated(self):
        before = copy.deepcopy(PAYLOAD)
        result = sim.validate_payload(PAYLOAD, CODES)
        self.assertEqual(result, PAYLOAD)
        self.assertEqual(PAYLOAD, before)
        self.assertIsNot(result, PAYLOAD)

    def test_activation_requires_explicit_confirmation_removed_from_upstream(self):
        payload = dict(PAYLOAD, action="auth")
        for missing in (payload, dict(payload, confirm_activation=False), dict(payload, confirm_activation="true")):
            with self.subTest(payload=missing), self.assertRaises(ValueError):
                sim.validate_payload(missing, CODES)
        result = sim.validate_payload(dict(payload, confirm_activation=True), CODES)
        self.assertEqual(result, payload)
        self.assertNotIn("confirm_activation", result)
        with self.assertRaises(ValueError):
            sim.validate_payload(dict(PAYLOAD, confirm_activation=True), CODES)

    def test_only_whitelisted_trial_codes_are_accepted(self):
        for codes, payload in ((frozenset(), PAYLOAD), (CODES, dict(PAYLOAD, code="1111111111"))):
            with self.assertRaises(PermissionError):
                sim.validate_payload(payload, codes)

    def test_rejects_unknown_selectors_management_keys_and_bad_values(self):
        for field in ("origin", "url", "api_key", "username", "password", "scope", "headers"):
            with self.subTest(field=field), self.assertRaises(ValueError):
                sim.validate_payload(dict(PAYLOAD, **{field: "synthetic"}), CODES)
        for patch in ({"action": "generate"}, {"action": "list"}, {"code": 12345678}, {"mac": "000000000000"}, {"mac": "ff:ff:ff:ff:ff:ff"}, {"mac": "bad"}, {"device_id": ""}, {"device_id": "x\n"}, {"device_id": "x" * 101}, {"device_id": ["x"]}):
            with self.subTest(patch=patch), self.assertRaises((ValueError, PermissionError)):
                sim.validate_payload(dict(PAYLOAD, **patch), CODES)

    def test_external_private_config_and_absence(self):
        self.assertEqual(sim.load_codes(None), frozenset())
        with tempfile.TemporaryDirectory(prefix="activation-simulator-config-") as directory:
            path = Path(directory) / "codes.private.json"
            path.write_text(json.dumps({"codes": sorted(CODES)}), encoding="utf-8")
            path.chmod(0o600)
            self.assertEqual(sim.load_codes(path), CODES)
            path.write_text(json.dumps({"codes": ["0012345678"], "api_key": "forbidden"}), encoding="utf-8")
            with self.assertRaises((ValueError, PermissionError)):
                sim.load_codes(path)
            path.write_text(json.dumps({"codes": [12345678]}), encoding="utf-8")
            with self.assertRaises((ValueError, PermissionError)):
                sim.load_codes(path)
            path.write_text("x" * (sim.MAX_REQUEST + 1), encoding="utf-8")
            with self.assertRaises((ValueError, PermissionError)):
                sim.load_codes(path)

    def test_preferred_config_metadata_and_strict_rejections(self):
        config = {"origin": "https://192.0.2.10/", "codes": [{"code": "0012345678", "label": "Trial1"}, {"code": "0012345679", "label": "Trial2"}], "default_device": {"mac": "02:71:72:73:74:75", "device_id": "TREND-SIM-20270101"}}
        with tempfile.TemporaryDirectory(prefix="activation-simulator-preferred-") as directory:
            path = Path(directory) / "codes.private.json"
            def write(data):
                path.write_text(json.dumps(data), encoding="utf-8")
                path.chmod(0o600)
            write(config)
            result = sim.load_configuration(path)
            self.assertEqual(result["origin"], "https://192.0.2.10")
            self.assertEqual(result["codes"], frozenset({"0012345678", "0012345679"}))
            self.assertEqual(result["labels"], {"0012345678": "Trial1", "0012345679": "Trial2"})
            self.assertEqual(result["default_device"], config["default_device"])
            self.assertEqual(sim.load_codes(path), result["codes"])
            duplicate = copy.deepcopy(config)
            duplicate["codes"][1]["code"] = "0012345678"
            bad_device = copy.deepcopy(config)
            bad_device["default_device"]["mac"] = "00:00:00:00:00:00"
            for invalid in (duplicate, bad_device, dict(config, unknown="forbidden")):
                write(invalid)
                with self.assertRaises((ValueError, PermissionError)):
                    sim.load_configuration(path)

    @unittest.skipUnless(os.name == "posix", "POSIX private mode check")
    def test_config_rejects_group_readable_and_symlink(self):
        with tempfile.TemporaryDirectory(prefix="activation-simulator-mode-") as directory:
            path = Path(directory) / "codes.private.json"
            path.write_text(json.dumps({"codes": sorted(CODES)}), encoding="utf-8")
            path.chmod(0o644)
            with self.assertRaises((ValueError, PermissionError)):
                sim.load_codes(path)
            path.chmod(0o600)
            link = Path(directory) / "linked.private.json"
            link.symlink_to(path)
            with self.assertRaises((ValueError, PermissionError)):
                sim.load_codes(link)


class TransportTests(unittest.TestCase):
    def transport(self, opener):
        return sim.Transport(sim.Settings("https://example.invalid", CODES, 2.5), opener=opener)

    def test_fixed_post_json_only_no_credentials_or_local_fields_in_headers(self):
        opener = Opener()
        result = self.transport(opener).send(dict(PAYLOAD, action="auth", confirm_activation=True))
        self.assertEqual(len(opener.calls), 1)
        request, timeout = opener.calls[0]
        self.assertEqual(request.full_url, "https://example.invalid/api/active_codes")
        self.assertEqual(request.get_method(), "POST")
        self.assertEqual(json.loads(request.data), dict(PAYLOAD, action="auth"))
        self.assertEqual(timeout, 2.5)
        headers = {k.lower(): v for k, v in request.header_items()}
        self.assertIn("application/json", headers["content-type"])
        for header in ("cookie", "authorization", "x-api-key", "x-csrf-token"):
            self.assertNotIn(header, headers)
        self.assertEqual(result["http_status"], 200)
        self.assertEqual(result["response"], {"status": "SUCCESS", "valid": True})
        self.assertGreaterEqual(result["elapsed_ms"], 0)

    def test_upstream_http_error_retains_real_json_and_status(self):
        body = b'{"status":"ERROR","message":"synthetic refusal"}'
        error = urllib.error.HTTPError("https://example.invalid/api/active_codes", 403, "Forbidden", {}, Response(body, 403))
        result = self.transport(Opener(error=error)).send(PAYLOAD)
        self.assertEqual(result["http_status"], 403)
        self.assertEqual(result["response"]["status"], "ERROR")

    def test_no_redirect_follow_or_retry(self):
        error = urllib.error.HTTPError("https://example.invalid/api/active_codes", 302, "Found", {"Location": "https://other.invalid/"}, Response(b"", 302))
        opener = Opener(error=error)
        with self.assertRaises(sim.TransportError) as caught:
            self.transport(opener).send(PAYLOAD)
        self.assertIn("UPSTREAM_REDIRECT", str(caught.exception))
        self.assertEqual(len(opener.calls), 1)

    def test_timeout_and_certificate_fail_closed_without_retry(self):
        for error, code in ((socket.timeout(), "UPSTREAM_TIMEOUT"), (urllib.error.URLError(socket.timeout()), "UPSTREAM_TIMEOUT"), (urllib.error.URLError(ssl.SSLCertVerificationError("synthetic")), "UPSTREAM_TLS")):
            with self.subTest(code=code):
                opener = Opener(error=error)
                with self.assertRaises(sim.TransportError) as caught:
                    self.transport(opener).send(PAYLOAD)
                self.assertIn(code, str(caught.exception))
                self.assertEqual(len(opener.calls), 1)

    def test_oversized_and_non_json_responses_are_not_accepted_as_success(self):
        for body in (b"x" * (sim.MAX_RESPONSE + 1), b"<html>synthetic</html>"):
            with self.subTest(size=len(body)), self.assertRaises(sim.TransportError):
                self.transport(Opener(response=Response(body))).send(PAYLOAD)


class FakeTransport:
    def __init__(self):
        self.calls = []

    def send(self, payload):
        self.calls.append(copy.deepcopy(payload))
        return {"http_status": 200, "elapsed_ms": 1.0, "response": {"status": "SUCCESS", "valid": True}}


class LoopbackTests(unittest.TestCase):
    def setUp(self):
        self.transport = FakeTransport()
        self.server = sim.make_server(sim.Settings("https://example.invalid", CODES), port=0, transport=self.transport)
        self.assertEqual(self.server.server_address[0], "127.0.0.1")
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()
        self.addCleanup(self.close)
        self.host = "127.0.0.1:" + str(self.server.server_port)
        status, headers, _ = self.request("GET", "/")
        self.assertEqual(status, 200)
        cookies = [value for name, value in headers if name.lower() == "set-cookie"]
        self.assertTrue(cookies)
        self.assertIn("httponly", cookies[0].lower())
        self.assertIn("samesite=strict", cookies[0].lower())
        self.cookie = cookies[0].split(";", 1)[0]
        status, _, body = self.request("GET", "/api/config", headers={"Cookie": self.cookie})
        self.assertEqual(status, 200)
        self.config = json.loads(body)
        self.csrf = self.config["csrf"]

    def close(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=3)

    def request(self, method, path, body=None, headers=None):
        connection = http.client.HTTPConnection(*self.server.server_address, timeout=3)
        try:
            connection.request(method, path, body=body, headers=headers or {})
            response = connection.getresponse()
            return response.status, response.getheaders(), response.read()
        finally:
            connection.close()

    def post(self, payload=None, headers=None, raw=None):
        values = {"Cookie": self.cookie, "Origin": "http://" + self.host, "X-CSRF-Token": self.csrf, "Content-Type": "application/json"}
        values.update(headers or {})
        return self.request("POST", "/api/request", json.dumps(PAYLOAD if payload is None else payload).encode() if raw is None else raw, values)

    def test_real_local_request_forwards_once_and_returns_actual_json(self):
        status, headers, body = self.post()
        self.assertEqual(status, 200)
        self.assertEqual(json.loads(body)["response"], {"status": "SUCCESS", "valid": True})
        self.assertEqual(len(self.transport.calls), 1)
        self.assertFalse(any(name.lower().startswith("access-control-allow") for name, value in headers))

    def test_unknown_host_and_cross_origin_are_rejected_before_transport(self):
        for headers in ({"Host": "example.invalid"}, {"Origin": "https://other.invalid"}, {"Origin": "null"}):
            with self.subTest(headers=headers):
                self.assertEqual(self.post(headers=headers)[0], 403)
        self.assertEqual(self.transport.calls, [])

    def test_missing_wrong_cookie_csrf_and_origin_are_rejected(self):
        for patch in ({"Cookie": ""}, {"X-CSRF-Token": ""}, {"X-CSRF-Token": "0" * 64}, {"Origin": ""}):
            with self.subTest(patch=patch):
                self.assertEqual(self.post(headers=patch)[0], 403)
        self.assertEqual(self.transport.calls, [])

    def test_unknown_action_management_fields_and_unlisted_code_cannot_reach_remote(self):
        for patch in ({"action": "generate"}, {"api_key": "forbidden"}, {"origin": "https://other.invalid"}, {"code": "1111111111"}, {"action": "auth"}):
            with self.subTest(patch=patch):
                self.assertIn(self.post(dict(PAYLOAD, **patch))[0], (400, 403))
        self.assertEqual(self.transport.calls, [])

    def test_body_limits_content_type_and_duplicate_json_are_rejected(self):
        for raw, headers in ((b"x" * (sim.MAX_REQUEST + 1), {}), (json.dumps(PAYLOAD).encode(), {"Content-Type": "text/plain"}), (b'{"action":"check","action":"auth"}', {})):
            with self.subTest(length=len(raw)):
                self.assertIn(self.post(raw=raw, headers=headers)[0], (400, 413, 415))
        self.assertEqual(self.transport.calls, [])

    def test_unknown_routes_and_options_do_not_expose_proxy_or_cors(self):
        for method, path in (("GET", "/api/request"), ("GET", "/../server.py"), ("POST", "/api/active"), ("OPTIONS", "/api/request")):
            with self.subTest(method=method, path=path):
                self.assertIn(self.request(method, path)[0], (403, 404, 405))
        self.assertEqual(self.transport.calls, [])


if __name__ == "__main__":
    unittest.main(verbosity=2)
