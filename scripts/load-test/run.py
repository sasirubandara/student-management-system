#!/usr/bin/env python3
"""Bounded, loopback-only HTTP workload against a disposable Laravel fixture."""
import argparse
import base64
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass
import http.client
from http.cookies import SimpleCookie
import re
from urllib.parse import urlencode
import json
import math
import os
from pathlib import Path
import secrets
import signal
import socket
import subprocess
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = ROOT / "tests/Integration/Load"
PROFILES = {
    "smoke": ((2, 12), (2, 24), (4, 48), (8, 96), (2, 24)),
    "standard": ((2, 24), (4, 96), (8, 192), (16, 384), (4, 96)),
    "extended": ((4, 48), (8, 192), (16, 384), (24, 768), (8, 192)),
}
STAGES = ("warmup", "baseline", "load", "stress", "recovery")
WORKLOAD = (
    ("health", "/up", None),
    ("identity", "/api/v1/auth/me", None),
    ("students", "/api/v1/students?per_page=25", "students"),
    ("students_filtered", "/api/v1/students?search=Load&status=active&per_page=25", "active_students"),
    ("students_page", "/api/v1/students?page=2&per_page=25", "students"),
    ("teachers", "/api/v1/teachers?per_page=25", "teachers"),
    ("classes", "/api/v1/academic-classes?per_page=25", "classes"),
    ("subjects", "/api/v1/subjects?per_page=25", "subjects"),
    ("dashboard", "/dashboard", None),
    ("attendance", "/reports/attendance", None),
    ("examinations", "/reports/examinations", None),
    ("students_filtered", "/api/v1/students?search=Load&status=active&per_page=25", "active_students"),
)
WEB = {"dashboard": b"<h1>Dashboard</h1>", "attendance": b"<h1>Attendance Reports</h1>",
       "examinations": b"<h1>Examination Reports</h1>"}
MAX_BODY = 2 * 1024 * 1024
REQUEST_TIMEOUT = 8
STAGE_TIMEOUT = 120


@dataclass(frozen=True)
class Sample:
    endpoint: str
    milliseconds: float
    status: int
    outcome: str


def percentile(values, fraction):
    if not values:
        return None
    ordered = sorted(values)
    return round(ordered[max(0, math.ceil(len(ordered) * fraction) - 1)], 2)


def metrics(samples, seconds):
    good = [s.milliseconds for s in samples if s.outcome == "ok"]
    errors = len(samples) - len(good)
    return {
        "requests": len(samples), "successes": len(good), "errors": errors,
        "error_rate": round(errors / len(samples), 6) if samples else 1.0,
        "attempted_rps": round(len(samples) / max(seconds, 0.001), 2),
        "successful_rps": round(len(good) / max(seconds, 0.001), 2),
        "p50_ms": percentile(good, 0.50), "p95_ms": percentile(good, 0.95),
        "p99_ms": percentile(good, 0.99), "max_ms": percentile(good, 1),
        "outcomes": dict(Counter(s.outcome for s in samples)),
        "statuses": dict(Counter(str(s.status) for s in samples)),
    }


def contract(endpoint, key, body, dataset):
    if endpoint == "health":
        return bool(body)
    if endpoint in WEB:
        return WEB[endpoint] in body
    try:
        payload = json.loads(body)
        if endpoint == "identity":
            return payload["data"]["role"] == "admin" and payload["data"]["email"] == "load@example.test"
        total = dataset[key]
        page = 2 if endpoint == "students_page" else 1
        records = payload["data"]
        return (
            isinstance(records, list)
            and payload["meta"]["total"] == total
            and payload["meta"]["current_page"] == page
            and len(records) == min(25, max(0, total - (page - 1) * 25))
            and all(isinstance(row, dict) and "id" in row for row in records)
            and (endpoint != "students_filtered" or all(row.get("status") == "active" for row in records))
        )
    except (ValueError, KeyError, TypeError, IndexError):
        return False


def exchange(port, nonce, path, token=None, cookies=None, form=None):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=REQUEST_TIMEOUT)
    try:
        headers = {"X-Load-Fixture": nonce, "Accept": "application/json", "Connection": "close"}
        if token:
            headers["Authorization"] = "Bearer " + token
        if cookies is not None:
            headers["Cookie"] = "; ".join(f"{key}={value}" for key, value in cookies.items())
            headers["Accept"] = "text/html"
        if form is not None:
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        conn.request("POST" if form is not None else "GET", path, body=form, headers=headers)
        response = conn.getresponse()
        marker = response.getheader("X-Load-Fixture")
        if cookies is not None and marker == nonce:
            for key, value in response.getheaders():
                if key.lower() == "set-cookie":
                    jar = SimpleCookie(value)
                    cookies.update({name: morsel.value for name, morsel in jar.items()})
        body = response.read(MAX_BODY + 1)
        return response.status, marker, body
    finally:
        conn.close()


def login(port, nonce, password):
    cookies = {}
    status, marker, body = exchange(port, nonce, "/login", cookies=cookies)
    token = re.search(rb'name="_token" value="([^"]+)"', body)
    if status != 200 or marker != nonce or token is None:
        raise RuntimeError("Fixture login form failed.")
    form = urlencode({"email": "load@example.test", "password": password, "_token": token[1].decode()})
    status, marker, _ = exchange(port, nonce, "/login", cookies=cookies, form=form)
    if status != 302 or marker != nonce:
        raise RuntimeError("Fixture login failed.")
    status, marker, body = exchange(port, nonce, "/dashboard", cookies=cookies)
    if status != 200 or marker != nonce or not contract("dashboard", None, body, {}):
        raise RuntimeError("Fixture session verification failed.")
    return cookies


def request(port, nonce, dataset, tokens, cookies, index):
    endpoint, path, key = WORKLOAD[index % len(WORKLOAD)]
    start = time.monotonic()
    status = 0
    try:
        web = endpoint in WEB
        status, marker, body = exchange(port, nonce, path, None if web or endpoint == "health" else tokens[index % len(tokens)],
                                        cookies=dict(cookies) if web else None)
        if marker != nonce or len(body) > MAX_BODY:
            outcome = "contract_error"
        elif status != 200:
            outcome = "http_error"
        else:
            outcome = "ok" if contract(endpoint, key, body, dataset) else "contract_error"
    except TimeoutError:
        outcome = "timeout"
    except (OSError, http.client.HTTPException):
        outcome = "transport_error"
    return Sample(endpoint, (time.monotonic() - start) * 1000, status, outcome)


def stage(name, workers, count, execute):
    start = time.monotonic()
    deadline = start + STAGE_TIMEOUT

    def checked(index):
        if time.monotonic() >= deadline:
            return Sample(WORKLOAD[index % len(WORKLOAD)][0], 0, 0, "stage_deadline")
        return execute(index)

    with ThreadPoolExecutor(max_workers=workers) as pool:
        samples = list(pool.map(checked, range(count)))
    elapsed = time.monotonic() - start
    result = metrics(samples, elapsed)
    result.update(name=name, concurrency=workers, elapsed_seconds=round(elapsed, 3))
    result["endpoints"] = {
        name: metrics([s for s in samples if s.endpoint == name], elapsed)
        for name, _, _ in WORKLOAD if any(s.endpoint == name for s in samples)
    }
    return result


def capacity(stages, budget):
    candidates = [
        s for s in stages if s["name"] in ("baseline", "load", "stress")
        and s["error_rate"] == 0 and s["p95_ms"] is not None and s["p95_ms"] <= budget
    ]
    best = max(candidates, key=lambda s: s["successful_rps"], default=None)
    return {
        "p95_budget_ms": budget,
        "headroom_fraction": 0.30,
        "highest_passing_concurrency": max((s["concurrency"] for s in candidates), default=None),
        "best_observed_successful_rps": best["successful_rps"] if best else None,
        "same_environment_planning_rps": round(best["successful_rps"] * 0.70, 2) if best else None,
        "recovery_ok": any(s["name"] == "recovery" and s["errors"] == 0 and s["p95_ms"] is not None and s["p95_ms"] <= budget for s in stages),
    }


def fixture_environment(root, port, nonce, size):
    env = {key: os.environ[key] for key in ("PATH", "HOME", "LANG", "LC_ALL") if key in os.environ}
    env.update({
        "APP_ENV": "testing", "APP_DEBUG": "false", "APP_KEY": "base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
        "APP_URL": f"http://127.0.0.1:{port}", "DB_CONNECTION": "sqlite", "DB_DATABASE": str(root / "fixture.sqlite"),
        "DB_URL": "", "CACHE_STORE": "file", "CACHE_LIMITER": "file", "SESSION_DRIVER": "file",
        "SESSION_SECURE_COOKIE": "false", "SESSION_COOKIE": "sms_load_session",
        "QUEUE_CONNECTION": "sync", "MAIL_MAILER": "array", "LOG_CHANNEL": "single", "LOG_LEVEL": "error",
        "APP_CONFIG_CACHE": str(root / "config.php"), "APP_ROUTES_CACHE": str(root / "routes.php"),
        "APP_EVENTS_CACHE": str(root / "events.php"), "APP_PACKAGES_CACHE": str(root / "packages.php"),
        "APP_SERVICES_CACHE": str(root / "services.php"), "LARAVEL_STORAGE_PATH": str(root / "storage"),
        "VIEW_COMPILED_PATH": str(root / "storage/framework/views"), "BCRYPT_ROUNDS": "4",
        "OPERATIONS_MONITORING_ENABLED": "false", "BACKUP_ENABLED": "false", "BACKUP_SCHEDULE_ENABLED": "false",
        "LOAD_FIXTURE_ROOT": str(root), "LOAD_FIXTURE_NONCE": nonce, "LOAD_FIXTURE_SIZE": size,
        "PHP_CLI_SERVER_WORKERS": "4",
    })
    return env


def stop_server(process):
    try:
        os.killpg(process.pid, signal.SIGTERM)
    except ProcessLookupError:
        pass
    try:
        process.wait(timeout=5)
    except subprocess.TimeoutExpired:
        pass
    # The parent may exit before its workers; terminate the entire group.
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    process.wait(timeout=5)


def run(profile, size, budget):
    if os.name != "posix":
        raise RuntimeError("Use Linux or WSL for disposable multi-worker execution.")
    with tempfile.TemporaryDirectory(prefix="sms-load-") as directory:
        root = Path(directory).resolve()
        nonce = secrets.token_hex(32)
        (root / "fixture.marker").write_text(nonce)
        (root / "fixture.sqlite").touch()
        (root / ".env").touch()
        for path in ("app/private", "app/public", "framework/cache/data", "framework/sessions", "framework/views", "logs"):
            (root / "storage" / path).mkdir(parents=True, exist_ok=True)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        env = fixture_environment(root, port, nonce, size)
        seeded = subprocess.run(["php", str(FIXTURE / "fixture.php")], cwd=ROOT, env=env,
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=180)
        if seeded.returncode != 0:
            raise RuntimeError("Disposable fixture initialization failed.")
        credentials = json.loads((root / "credentials.json").read_text())
        dataset, tokens = credentials["dataset"], credentials["tokens"]
        server = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(ROOT / "public"), str(FIXTURE / "router.php")],
            cwd=ROOT, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True,
        )
        try:
            status, marker = 0, None
            for _ in range(40):
                if server.poll() is not None:
                    break
                try:
                    status, marker, _ = exchange(port, nonce, "/__load_fixture")
                    if status == 204 and marker == nonce:
                        break
                except (OSError, http.client.HTTPException):
                    pass
                time.sleep(0.25)
            else:
                raise RuntimeError("Disposable server readiness failed.")
            if server.poll() is not None or status != 204 or marker != nonce:
                raise RuntimeError("Disposable server identity verification failed.")
            cookies = login(port, nonce, credentials["password"])
            stages = []
            for name, (workers, count) in zip(STAGES, PROFILES[profile]):
                result = stage(name, workers, count, lambda index: request(port, nonce, dataset, tokens, cookies, index))
                stages.append(result)
                print(f"{name}: {result['successes']}/{count} successful, {result['successful_rps']} req/s, p95 {result['p95_ms']} ms, outcomes={result['outcomes']}", flush=True)
            return {
                "schema_version": 1, "profile": profile, "size": size, "backend": "sqlite",
                "dataset": dataset, "configured_extra_php_workers": 4, "logical_cpus": os.cpu_count(),
                "python_version": sys.version.split()[0], "stages": stages,
                "capacity": capacity(stages, budget),
                "passed": all(s["errors"] == 0 for s in stages),
            }
        finally:
            stop_server(server)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--profile", choices=PROFILES, default="smoke")
    parser.add_argument("--size", choices=("small", "standard", "large"), default="small")
    parser.add_argument("--p95-budget-ms", type=int, default=1000)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    if not 1 <= args.p95_budget_ms <= 10000:
        parser.error("p95 budget must be between 1 and 10000 milliseconds")
    try:
        report = run(args.profile, args.size, args.p95_budget_ms)
        # Exclusive creation avoids accidentally overwriting an existing report.
        with args.output.open("x", encoding="utf-8") as output:
            json.dump(report, output, indent=2)
            output.write("\n")
        return 0 if report["passed"] else 1
    except (RuntimeError, OSError, ValueError, KeyError, subprocess.TimeoutExpired):
        print("Load test could not complete; no confidential fixture details emitted.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
