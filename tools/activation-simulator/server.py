#!/usr/bin/env python3
"""Loopback-only, explicit client check/auth calls to one fixed native HTTPS origin."""
from __future__ import annotations

import argparse
import http.cookies
import http.server
import ipaddress
import json
from pathlib import Path
import re
import secrets
import socket
import ssl
import threading
import time
from dataclasses import dataclass
import urllib.error
import urllib.parse
import urllib.request

HERE = Path(__file__).resolve().parent
MAX_REQUEST = 16384
MAX_RESPONSE = 262144
CODE_PATTERN = re.compile(r"[A-Za-z0-9_-]{6,24}\Z")


class TransportError(Exception):
    """A safe error identifier, never an upstream body, code or credential."""


def validate_origin(value: str) -> str:
    if not isinstance(value, str) or len(value) > 512 or re.search(r"[\s\\\x00-\x1f\x7f]", value):
        raise ValueError("INVALID_HTTPS_ORIGIN")
    try:
        parsed = urllib.parse.urlsplit(value)
        port = parsed.port
        host = parsed.hostname
    except ValueError:
        raise ValueError("INVALID_HTTPS_ORIGIN") from None
    if parsed.scheme != "https" or not host or parsed.username is not None or parsed.password is not None or parsed.path not in ("", "/") or parsed.query or parsed.fragment:
        raise ValueError("INVALID_HTTPS_ORIGIN")
    if "?" in value or "#" in value or "%" in parsed.netloc or port is not None and not 1 <= port <= 65535:
        raise ValueError("INVALID_HTTPS_ORIGIN")
    try:
        address = ipaddress.ip_address(host)
        canonical = "[" + address.compressed + "]" if address.version == 6 else address.compressed
    except ValueError:
        if not re.fullmatch(r"(?=.{1,253}\Z)[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?", host) or any(not label or len(label) > 63 or label.startswith("-") or label.endswith("-") for label in host.split(".")):
            raise ValueError("INVALID_HTTPS_ORIGIN") from None
        canonical = host.lower()
    return "https://" + canonical + (":" + str(port) if port is not None and port != 443 else "")


def load_configuration(path: Path | None) -> dict:
    if path is None:
        return {"codes": frozenset(), "labels": {}}
    path = Path(path)
    if path.is_symlink() or not path.is_file() or path.resolve().is_relative_to(HERE) or path.stat().st_size > MAX_REQUEST:
        raise ValueError("EXTERNAL_PRIVATE_CONFIG_REQUIRED")
    if hasattr(path.stat(), "st_mode") and __import__("os").name == "posix" and path.stat().st_mode & 0o777 != 0o600:
        raise ValueError("PRIVATE_CONFIG_MODE_0600_REQUIRED")
    data = strict_json(path.read_bytes())
    if not isinstance(data, dict) or set(data) - {"codes", "origin", "default_device"} or not isinstance(data.get("codes"), list) or not 1 <= len(data["codes"]) <= 20:
        raise ValueError("INVALID_CODE_WHITELIST")
    labels = {}
    for item in data["codes"]:
        if isinstance(item, str):
            code, label = item, ""
        elif isinstance(item, dict) and set(item) == {"code", "label"}:
            code, label = item["code"], item["label"]
        else:
            raise ValueError("INVALID_CODE_WHITELIST")
        if not isinstance(code, str) or not CODE_PATTERN.fullmatch(code) or code in labels or not isinstance(label, str) or len(label) > 48 or re.search(r"[\x00-\x1f\x7f]", label):
            raise ValueError("INVALID_CODE_WHITELIST")
        labels[code] = label
    result = {"codes": frozenset(labels), "labels": labels}
    if "origin" in data:
        result["origin"] = validate_origin(data["origin"])
    if "default_device" in data:
        device = data["default_device"]
        if not isinstance(device, dict) or set(device) != {"mac", "device_id"}:
            raise ValueError("INVALID_DEFAULT_DEVICE")
        validate_payload({"action": "check", "code": next(iter(labels)), **device}, result["codes"])
        result["default_device"] = device
    return result


def load_codes(path: Path | None) -> frozenset[str]:
    return load_configuration(path)["codes"]


def strict_json(body: bytes):
    def unique(pairs):
        result = {}
        for key, value in pairs:
            if key in result:
                raise ValueError("DUPLICATE_JSON_FIELD")
            result[key] = value
        return result
    try:
        return json.loads(body.decode("utf-8"), object_pairs_hook=unique, parse_constant=lambda _: (_ for _ in ()).throw(ValueError("INVALID_JSON_CONSTANT")))
    except (UnicodeError, json.JSONDecodeError):
        raise ValueError("INVALID_JSON") from None


@dataclass(frozen=True)
class Settings:
    origin: str
    codes: frozenset[str] = frozenset()
    timeout: float = 15
    default_mac: str = "02:71:72:73:74:75"
    default_device_id: str = "TREND-DEMO-DEVICE-001"
    labels: tuple = ()

    def __post_init__(self):
        object.__setattr__(self, "origin", validate_origin(self.origin))
        if not isinstance(self.codes, frozenset) or any(not isinstance(code, str) or not CODE_PATTERN.fullmatch(code) for code in self.codes):
            raise ValueError("INVALID_CODE_WHITELIST")
        if not isinstance(self.timeout, (int, float)) or isinstance(self.timeout, bool) or not 1 <= self.timeout <= 30:
            raise ValueError("INVALID_TIMEOUT")


def validate_payload(payload, codes: frozenset[str]) -> dict[str, str]:
    if not isinstance(payload, dict) or set(payload) - {"action", "code", "mac", "device_id", "confirm_activation"} or not {"action", "code", "mac", "device_id"}.issubset(payload):
        raise ValueError("CLIENT_FIELDS_ONLY")
    if any(not isinstance(payload[key], str) for key in ("action", "code", "mac", "device_id")) or payload["action"] not in ("check", "auth"):
        raise ValueError("INVALID_CLIENT_REQUEST")
    if not CODE_PATTERN.fullmatch(payload["code"]):
        raise ValueError("INVALID_CODE")
    if not codes or payload["code"] not in codes:
        raise PermissionError("CODE_NOT_IN_TEST_WHITELIST")
    mac = payload["mac"]
    if not re.fullmatch(r"(?:[A-Fa-f0-9]{12}|(?:[A-Fa-f0-9]{2}:){5}[A-Fa-f0-9]{2})", mac) or mac.replace(":", "").lower() in ("0" * 12, "f" * 12):
        raise ValueError("INVALID_MAC")
    if not re.fullmatch(r"[A-Za-z0-9._:-]{1,100}", payload["device_id"]):
        raise ValueError("INVALID_DEVICE_ID")
    confirmation = payload.get("confirm_activation", False)
    if not isinstance(confirmation, bool) or payload["action"] == "auth" and confirmation is not True or payload["action"] == "check" and confirmation is not False:
        raise ValueError("EXPLICIT_ACTIVATION_CONFIRMATION_REQUIRED")
    return {key: payload[key] for key in ("action", "code", "mac", "device_id")}


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, message, headers, newurl):
        return None


class Transport:
    def __init__(self, settings: Settings, opener=None):
        self.settings = settings
        self.opener = opener if opener is not None else urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=ssl.create_default_context()), NoRedirect())

    def send(self, payload) -> dict:
        clean = validate_payload(payload, self.settings.codes)
        body = json.dumps(clean, separators=(",", ":"), ensure_ascii=True).encode("ascii")
        if len(body) > MAX_REQUEST:
            raise ValueError("REQUEST_TOO_LARGE")
        request = urllib.request.Request(self.settings.origin + "/api/active_codes", body, method="POST", headers={"Content-Type": "application/json", "Accept": "application/json", "Accept-Encoding": "identity", "User-Agent": "Trend-Local-Activation-Simulator/1.0"})
        start = time.monotonic()
        try:
            try:
                response = self.opener.open(request, timeout=self.settings.timeout)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                status = int(response.status)
                if 300 <= status < 400:
                    raise TransportError("UPSTREAM_REDIRECT")
                length = response.headers.get("Content-Length")
                if length is not None and (not length.isdigit() or int(length) > MAX_RESPONSE):
                    raise TransportError("UPSTREAM_RESPONSE_TOO_LARGE")
                raw = response.read(MAX_RESPONSE + 1)
                if len(raw) > MAX_RESPONSE:
                    raise TransportError("UPSTREAM_RESPONSE_TOO_LARGE")
                try:
                    decoded = strict_json(raw)
                except ValueError:
                    raise TransportError("UPSTREAM_NOT_JSON") from None
                if not isinstance(decoded, (dict, list)):
                    raise TransportError("UPSTREAM_NOT_JSON_OBJECT")
            return {"http_status": status, "elapsed_ms": round((time.monotonic() - start) * 1000, 1), "response": decoded}
        except (TimeoutError, socket.timeout):
            raise TransportError("UPSTREAM_TIMEOUT") from None
        except ssl.SSLError:
            raise TransportError("UPSTREAM_TLS") from None
        except urllib.error.URLError as error:
            if isinstance(error.reason, (TimeoutError, socket.timeout)):
                raise TransportError("UPSTREAM_TIMEOUT") from None
            if isinstance(error.reason, ssl.SSLError):
                raise TransportError("UPSTREAM_TLS") from None
            raise TransportError("UPSTREAM_CONNECTION") from None
        except OSError:
            raise TransportError("UPSTREAM_CONNECTION") from None


def make_server(settings: Settings, port: int = 0, transport=None) -> http.server.ThreadingHTTPServer:
    class Handler(http.server.BaseHTTPRequestHandler):
        server_version = "LocalActivationSimulator"
        sys_version = ""

        def setup(self):
            super().setup()
            self.connection.settimeout(5)

        def log_message(self, *args):
            pass

        def guard(self, mutation=False):
            expected = "127.0.0.1:" + str(self.server.server_address[1])
            if self.headers.get_all("Host", []) != [expected] or self.client_address[0] != "127.0.0.1":
                return False
            origins = self.headers.get_all("Origin", [])
            if origins and origins != ["http://" + expected] or mutation and not origins:
                return False
            return self.headers.get("Sec-Fetch-Site", "same-origin") in ("same-origin", "none")

        def session(self, create=False):
            try:
                cookie = http.cookies.SimpleCookie(self.headers.get("Cookie", ""))
                sid = cookie["sim_session"].value if "sim_session" in cookie else ""
            except http.cookies.CookieError:
                sid = ""
            now = time.monotonic()
            with self.server.state_lock:
                expired = [key for key, value in self.server.sessions.items() if now - value[1] >= 1800]
                for key in expired:
                    del self.server.sessions[key]
                state = self.server.sessions.get(sid)
                if state is not None:
                    return sid, state[0], False
                if not create:
                    return None
                if len(self.server.sessions) >= 32:
                    return None
                sid, token = secrets.token_hex(32), secrets.token_hex(32)
                self.server.sessions[sid] = (token, now)
                return sid, token, True

        def respond(self, status, body, content_type="application/json; charset=utf-8", cookie=None, nonce=None):
            if isinstance(body, dict):
                body = json.dumps(body, ensure_ascii=False).encode("utf-8")
            self.send_response(status)
            self.send_header("Content-Type", content_type)
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-store")
            self.send_header("X-Content-Type-Options", "nosniff")
            self.send_header("Referrer-Policy", "no-referrer")
            self.send_header("X-Frame-Options", "DENY")
            self.send_header("Content-Security-Policy", "default-src 'none'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'" + ("; script-src 'nonce-" + nonce + "'; style-src 'nonce-" + nonce + "'" if nonce else ""))
            if cookie:
                self.send_header("Set-Cookie", "sim_session=" + cookie + "; Path=/; HttpOnly; SameSite=Strict")
            self.end_headers()
            self.wfile.write(body)

        def do_GET(self):
            if not self.guard():
                return self.respond(403, {"error": "LOCAL_SAME_ORIGIN_REQUIRED"})
            if self.path == "/":
                state = self.session(create=True)
                if state is None:
                    return self.respond(429, {"error": "SESSION_LIMIT"})
                nonce = secrets.token_urlsafe(24)
                page = (HERE / "index.html").read_text(encoding="utf-8").replace("__NONCE__", nonce).encode("utf-8")
                return self.respond(200, page, "text/html; charset=utf-8", state[0] if state[2] else None, nonce)
            if self.path == "/api/config":
                state = self.session()
                if state is None:
                    return self.respond(403, {"error": "LOCAL_SESSION_REQUIRED"})
                return self.respond(200, {"origin": settings.origin, "endpoint": "/api/active_codes", "legacy_endpoint": "/api/active", "csrf": state[1], "codes": list(dict(settings.labels)), "labels": dict(settings.labels), "default_device": {"mac": settings.default_mac, "device_id": settings.default_device_id}, "enabled": bool(settings.codes)})
            return self.respond(404, {"error": "NOT_FOUND"})

        def do_POST(self):
            if self.path != "/api/request":
                return self.respond(404, {"error": "NOT_FOUND"})
            state = self.session()
            tokens = self.headers.get_all("X-CSRF-Token", [])
            if not self.guard(mutation=True) or state is None or len(tokens) != 1 or not secrets.compare_digest(tokens[0], state[1]):
                return self.respond(403, {"error": "LOCAL_SAME_ORIGIN_CSRF_REQUIRED"})
            lengths = self.headers.get_all("Content-Length", [])
            if self.headers.get("Transfer-Encoding") is not None or len(lengths) != 1 or not lengths[0].isdigit() or not 1 <= int(lengths[0]) <= MAX_REQUEST:
                return self.respond(413, {"error": "BOUNDED_CONTENT_LENGTH_REQUIRED"})
            if self.headers.get("Content-Type", "").lower() != "application/json":
                return self.respond(415, {"error": "JSON_REQUIRED"})
            try:
                raw = self.rfile.read(int(lengths[0]))
                if len(raw) != int(lengths[0]):
                    raise ValueError("TRUNCATED_REQUEST")
                payload = strict_json(raw)
                validate_payload(payload, settings.codes)
            except PermissionError:
                return self.respond(403, {"error": "CODE_NOT_IN_TEST_WHITELIST"})
            except (ValueError, TimeoutError, OSError):
                return self.respond(400, {"error": "INVALID_CLIENT_REQUEST"})
            if not self.server.request_lock.acquire(blocking=False):
                return self.respond(409, {"error": "REQUEST_ALREADY_IN_PROGRESS"})
            try:
                answer = self.server.transport.send(payload)
                self.respond(200, answer)
            except TransportError as error:
                self.respond(502, {"error": str(error)})
            finally:
                self.server.request_lock.release()

        def do_OPTIONS(self):
            self.respond(403, {"error": "CROSS_ORIGIN_DISABLED"})

    server = http.server.ThreadingHTTPServer(("127.0.0.1", port), Handler)
    server.daemon_threads = True
    server.sessions = {}
    server.state_lock = threading.Lock()
    server.request_lock = threading.Lock()
    server.transport = transport if transport is not None else Transport(settings)
    return server


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--origin", required=True, help="Fixed MAIN HTTPS origin only; no path or credentials")
    parser.add_argument("--config", type=Path, help="External private JSON file containing only a codes whitelist")
    parser.add_argument("--port", type=int, default=8779)
    parser.add_argument("--timeout", type=float, default=15)
    parser.add_argument("--no-browser", action="store_true", help="Accepted for scripts; the tool never opens a browser automatically")
    args = parser.parse_args()
    try:
        if not 1 <= args.port <= 65535:
            raise ValueError("INVALID_LOCAL_PORT")
        config = load_configuration(args.config)
        if "origin" in config and config["origin"] != validate_origin(args.origin):
            raise ValueError("CONFIG_ORIGIN_MISMATCH")
        device = config.get("default_device", {})
        settings = Settings(args.origin, config["codes"], args.timeout, device.get("mac", "02:71:72:73:74:75"), device.get("device_id", "TREND-DEMO-DEVICE-001"), tuple(config["labels"].items()))
        server = make_server(settings, args.port)
    except (ValueError, OSError):
        parser.exit(2, "Cannot start: check HTTPS origin, private whitelist and an available loopback port.\n")
    print(json.dumps({"local_url": "http://127.0.0.1:" + str(args.port), "endpoint": "/api/active_codes", "whitelist_loaded": bool(settings.codes), "browser_opened": False}), flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
