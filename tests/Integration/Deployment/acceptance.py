"""Run acceptance against an isolated, prepared production release on the CI runner."""

import http.client
from http.cookies import SimpleCookie
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import secrets
import socket
import subprocess
import sys
import time
from urllib.parse import urlencode

HOST = "student-management.example.test"
ORIGIN = "https://" + HOST
MAX_RESPONSE = 2 * 1024 * 1024
HERE = Path(__file__).resolve().parent
DEPLOY = HERE.parents[2] / "scripts/deploy/release.py"


class AcceptanceError(Exception):
    pass


def require(ok):
    if not ok:
        raise AcceptanceError("acceptance invariant")


class Tokens(HTMLParser):
    def __init__(self):
        super().__init__()
        self.values = set()

    def handle_starttag(self, tag, attrs):
        data = dict(attrs)
        if tag == "input" and data.get("name") == "_token":
            self.values.add(data.get("value", ""))


def csrf(body):
    parser = Tokens()
    parser.feed(body.decode("utf-8"))
    require(len(parser.values) == 1)
    token = parser.values.pop()
    require(re.fullmatch(r"[A-Za-z0-9]{40}", token) is not None)
    return token


def status(response, expected, confidential=True):
    code, headers, body = response
    require(code == expected)
    require(headers.get("x-content-type-options") == "nosniff")
    if confidential:
        require("no-store" in headers.get("cache-control", ""))
    return body


def redirect(response, path):
    status(response, 302)
    require(response[1].get("location") == ORIGIN + path)


class Client:
    """Relay Secure cookies only within the loopback HTTPS-edge simulation."""

    def __init__(self, port):
        self.port = port
        self.cookies = {}
        self.secure_session_seen = False

    def request(self, method, path, *, form=None, payload=None, token=None, origin=None, host=HOST):
        require(path.startswith("/") and not path.startswith("//"))
        headers = {"Host": host, "X-Forwarded-Proto": "https", "Connection": "close"}
        if self.cookies:
            headers["Cookie"] = "; ".join(f"{k}={v}" for k, v in self.cookies.items())
        body = None
        if form is not None:
            headers["Content-Type"] = "application/x-www-form-urlencoded"
            headers["Origin"] = origin or ORIGIN
            headers["Sec-Fetch-Site"] = "same-origin" if origin in (None, ORIGIN) else "cross-site"
            headers["Referer"] = ORIGIN + ("/students/create" if path == "/students" else "/login")
            body = urlencode(form)
        if path.startswith("/api/"):
            headers["Accept"] = "application/json"
        if payload is not None:
            headers["Content-Type"] = "application/json"
            body = json.dumps(payload)
        if token is not None:
            headers["Authorization"] = "Bearer " + token
        connection = http.client.HTTPConnection("127.0.0.1", self.port, timeout=10)
        try:
            connection.request(method, path, body=body, headers=headers)
            reply = connection.getresponse()
            result = reply.read(MAX_RESPONSE + 1)
            require(len(result) <= MAX_RESPONSE)
            for key, value in reply.getheaders():
                if key.lower() == "set-cookie":
                    cookie = SimpleCookie()
                    cookie.load(value)
                    for name, item in cookie.items():
                        if item["secure"] and item["httponly"] and not item["domain"]:
                            self.secure_session_seen = True
                        if item["max-age"] == "0" or not item.value:
                            self.cookies.pop(name, None)
                        else:
                            # Preserve the emitted encoded cookie bytes.
                            self.cookies[name] = item.coded_value
            return reply.status, {k.lower(): v for k, v in reply.getheaders()}, result
        finally:
            connection.close()

    def login(self, email, password):
        body = status(self.request("GET", "/login"), 200)
        require(self.secure_session_seen and b"Welcome Back" in body)
        redirect(self.request("POST", "/login", form={
            "_token": csrf(body), "email": email, "password": password,
        }), "/dashboard")
        require(b"Dashboard" in status(self.request("GET", "/dashboard"), 200))


def check(label, action):
    try:
        action()
    except Exception:
        print("FAIL: " + label, file=sys.stderr, flush=True)
        raise
    print("PASS: " + label, flush=True)


def run(root, commit):
    require(os.environ.get("GITHUB_ACTIONS") == "true")
    runner = Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    require(root.parent == runner and root.name.startswith("deployment-rehearsal.")
            and re.fullmatch(r"[a-f0-9]{40}", commit) is not None)
    release = root / "releases" / commit
    require(release.resolve(strict=True) == release
            and (release / ".release-id").read_text() == commit + "\n")
    env = {k: os.environ[k] for k in ("PATH", "HOME", "LANG", "LC_ALL", "GITHUB_ACTIONS", "RUNNER_TEMP")
           if k in os.environ}
    env.update(LARAVEL_STORAGE_PATH=str(root / "shared/storage"),
               VIEW_COMPILED_PATH=str(release / "storage/framework/views"))

    def php(phase, value=None):
        subprocess.run(["php", str(HERE / "acceptance.php"), str(release), phase],
                       cwd=release, env=env, input=value, text=True, check=True,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=60)

    def deployment(*args, success=True):
        result = subprocess.run([sys.executable, str(DEPLOY), *args], env=env, cwd=HERE,
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=240)
        require((result.returncode == 0) == success)

    password = secrets.token_hex(32)
    check("empty-disposable-mysql-schema-and-cached-production-profile", lambda: php("preflight"))
    # The database is provably empty, disposable and reproducible; these flags
    # exercise the migration interface only, not a claim about a real backup.
    check("explicit-migration-of-packaged-release", lambda: deployment(
        "migrate", str(root), commit, "--confirm", commit, "--backup-verified", "--maintenance-confirmed"))
    check("all-migrations-applied-and-synthetic-accounts-created", lambda: php("seed", password))

    cache = release / "bootstrap/cache/config.php"
    original = cache.read_bytes()
    try:
        cache.write_bytes(original + b"\n")
        deployment("activate", str(root), commit, "--confirm", commit, "--schema-compatible", success=False)
        require(not (root / "current").is_symlink() and not (root / "current").exists())
        print("PASS: altered-prepared-cache-rejects-activation", flush=True)
    finally:
        cache.write_bytes(original)
    check("verified-release-activation", lambda: deployment(
        "activate", str(root), commit, "--confirm", commit, "--schema-compatible"))
    require((root / "current").resolve() == release)

    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        port = listener.getsockname()[1]
    process = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(release / "public"),
                                str(release / "public/index.php")],
                               cwd=root / "current", env=env, stdin=subprocess.DEVNULL,
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        guest = Client(port)
        ready = False
        for _ in range(40):
            if process.poll() is not None:
                break
            try:
                if guest.request("GET", "/up")[0] == 200:
                    ready = True
                    break
            except (OSError, http.client.HTTPException):
                pass
            time.sleep(0.25)
        require(ready)
        check("packaged-health-and-security-headers", lambda: status(guest.request("GET", "/up"), 200, False))
        check("unapproved-host-rejected", lambda: status(guest.request("GET", "/up", host="foreign.example.test"), 400))
        check("guest-dashboard-redirect", lambda: redirect(guest.request("GET", "/dashboard"), "/login"))
        check("guest-api-rejected", lambda: status(Client(port).request("GET", "/api/v1/students"), 401))

        admin = Client(port)
        page = status(admin.request("GET", "/login"), 200)
        login_form = {"email": "release-admin@example.test", "password": password}
        check("missing-csrf-token-rejected", lambda: status(admin.request("POST", "/login", form=login_form), 419))
        check("cross-origin-login-rejected", lambda: status(admin.request("POST", "/login",
              form={**login_form, "_token": csrf(page)}, origin="https://foreign.example.test"), 403))
        check("administrator-authentication-with-encrypted-database-session",
              lambda: admin.login("release-admin@example.test", password))

        field_page = status(admin.request("GET", "/students/create"), 200)
        student = {"_token": csrf(field_page), "student_number": "UAT-RELEASE-01",
                   "first_name": "Release", "last_name": "Synthetic",
                   "email": "synthetic-private@example.test", "enrollment_date": "2026-01-01"}
        check("student-registration-through-packaged-web-route",
              lambda: redirect(admin.request("POST", "/students", form=student), "/students/create"))
        require(b"Student registered successfully." in status(admin.request("GET", "/students/create"), 200))
        check("duplicate-student-rejected", lambda: redirect(admin.request("POST", "/students", form=student), "/students/create"))
        require(b"student_number-error" in status(admin.request("GET", "/students/create"), 200))

        staff = Client(port)
        check("staff-authentication", lambda: staff.login("release-staff@example.test", password))
        check("staff-administration-denied", lambda: status(staff.request("GET", "/users"), 403))
        check("staff-student-read-permitted", lambda: status(staff.request("GET", "/students"), 200))

        api = Client(port)
        issued = json.loads(status(api.request("POST", "/api/v1/auth/token", payload=login_form), 201))
        token = issued.get("access_token")
        require(isinstance(token, str) and 20 <= len(token) <= 256 and issued.get("token_type") == "Bearer")
        data = json.loads(status(api.request("GET", "/api/v1/students?search=UAT-RELEASE-01", token=token), 200))
        require(len(data["data"]) == 1
                and data["data"][0]["student_number"] == "UAT-RELEASE-01"
                and set(data["data"][0]) == {"id", "student_number", "first_name", "last_name", "status", "enrollment_date"})
        print("PASS: API-token-and-minimized-student-response", flush=True)
        check("api-token-revocation", lambda: status(api.request("POST", "/api/v1/auth/logout", token=token), 200))
        check("revoked-token-denied", lambda: status(api.request("GET", "/api/v1/students", token=token), 401))
        dashboard = status(admin.request("GET", "/dashboard"), 200)
        check("administrator-logout", lambda: redirect(admin.request("POST", "/logout", form={"_token": csrf(dashboard)}), "/login"))
        check("logged-out-protected-route-denied", lambda: redirect(admin.request("GET", "/dashboard"), "/login"))
        check("persisted-student-audit-and-token-invariants", lambda: php("verify"))
    finally:
        process.terminate()
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait(timeout=5)


if __name__ == "__main__":
    try:
        require(len(sys.argv) == 3)
        run(Path(sys.argv[1]).resolve(strict=True), sys.argv[2])
    except Exception:
        print("FAIL: packaged release acceptance did not complete.", file=sys.stderr)
        sys.exit(1)
