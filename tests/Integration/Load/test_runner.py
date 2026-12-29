import importlib.util
import json
import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

PATH = Path(__file__).resolve().parents[3] / "scripts/load-test/run.py"
spec = importlib.util.spec_from_file_location("load_runner", PATH)
runner = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = runner
spec.loader.exec_module(runner)


class RunnerTests(unittest.TestCase):
    def test_nearest_rank_and_empty_latency(self):
        self.assertEqual(runner.percentile(range(1, 101), .95), 95)
        self.assertEqual(runner.percentile([1, 2], .99), 2)
        self.assertIsNone(runner.percentile([], .95))

    def test_failed_requests_are_counted_but_not_used_for_success_latency(self):
        result = runner.metrics([
            runner.Sample("health", 10, 200, "ok"),
            runner.Sample("health", 20, 200, "ok"),
            runner.Sample("health", 5000, 0, "timeout"),
        ], 2)
        self.assertEqual(result["p95_ms"], 20)
        self.assertEqual(result["successful_rps"], 1)
        self.assertEqual(result["attempted_rps"], 1.5)
        self.assertEqual(result["errors"], 1)
        self.assertEqual(result["error_rate"], .333333)

    def test_valid_pagination_and_filter(self):
        body = {"data": [{"id": 1, "status": "active"}], "meta": {"total": 1, "current_page": 1}}
        self.assertTrue(runner.contract("students_filtered", "active_students", json.dumps(body), {"active_students": 1}))
        body["data"][0]["status"] = "inactive"
        self.assertFalse(runner.contract("students_filtered", "active_students", json.dumps(body), {"active_students": 1}))

    def test_reject_invalid_contracts(self):
        for body in (b"invalid", b"{}", b'{"data":[],"meta":{"total":100,"current_page":1}}'):
            self.assertFalse(runner.contract("students", "students", body, {"students": 100}))
        self.assertFalse(runner.contract("dashboard", None, b"<h1>Login</h1>", {}))
        self.assertTrue(runner.contract("dashboard", None, b"<h1>Dashboard</h1>", {}))

    def test_fixture_marker_and_http_errors(self):
        with patch.object(runner, "exchange", return_value=(200, "wrong", b"ok")):
            self.assertEqual(runner.request(1234, "nonce", {}, ["token"], {}, 0).outcome, "contract_error")
        with patch.object(runner, "exchange", return_value=(503, "nonce", b"private")):
            self.assertEqual(runner.request(1234, "nonce", {}, ["token"], {}, 0).outcome, "http_error")
        with patch.object(runner, "exchange", side_effect=TimeoutError):
            self.assertEqual(runner.request(1234, "nonce", {}, ["token"], {}, 0).outcome, "timeout")

    def test_capacity_only_uses_successful_budget_compliant_stages(self):
        stages = [
            {"name": "baseline", "concurrency": 2, "error_rate": 0, "p95_ms": 50, "successful_rps": 100},
            {"name": "load", "concurrency": 4, "error_rate": 0, "p95_ms": 200, "successful_rps": 150},
            {"name": "stress", "concurrency": 8, "error_rate": .1, "p95_ms": 10, "successful_rps": 500},
            {"name": "recovery", "concurrency": 2, "errors": 0, "p95_ms": 90},
        ]
        result = runner.capacity(stages, 100)
        self.assertEqual(result["highest_passing_concurrency"], 2)
        self.assertEqual(result["same_environment_planning_rps"], 70)
        self.assertTrue(result["recovery_ok"])
        self.assertFalse(runner.capacity(stages, 20)["recovery_ok"])
        self.assertIsNone(runner.capacity(stages, 20)["same_environment_planning_rps"])

    def test_fixture_environment_does_not_inherit_application_secrets(self):
        with tempfile.TemporaryDirectory() as root, patch.dict(os.environ, {
            "DB_URL": "private", "DB_PASSWORD": "private", "APP_KEY": "private", "AWS_SECRET_ACCESS_KEY": "private",
            "APP_CONFIG_CACHE": "/production/config.php", "HTTP_PROXY": "private",
        }):
            env = runner.fixture_environment(Path(root), 1234, "nonce", "small")
            self.assertEqual(env["DB_CONNECTION"], "sqlite")
            self.assertEqual(env["DB_URL"], "")
            self.assertEqual(env["APP_CONFIG_CACHE"], str(Path(root) / "config.php"))
            self.assertNotIn("DB_PASSWORD", env)
            self.assertNotIn("AWS_SECRET_ACCESS_KEY", env)
            self.assertNotIn("HTTP_PROXY", env)
            self.assertNotEqual(env["APP_KEY"], "private")

    def test_profiles_are_bounded_and_cover_every_endpoint(self):
        for profile in runner.PROFILES.values():
            self.assertEqual(len(profile), len(runner.STAGES))
            self.assertLessEqual(sum(count for _, count in profile), 1600)
            self.assertTrue(all(1 <= workers <= 24 and count >= len(runner.WORKLOAD) for workers, count in profile))
            self.assertGreater(profile[3][0], profile[1][0])
            self.assertEqual(profile[1][0], profile[4][0])

    def test_stage_counts_all_requests_and_endpoints(self):
        result = runner.stage("baseline", 2, 24, lambda i: runner.Sample(runner.WORKLOAD[i % len(runner.WORKLOAD)][0], 2, 200, "ok"))
        self.assertEqual(result["requests"], 24)
        self.assertEqual(result["errors"], 0)
        self.assertEqual(sum(v["requests"] for v in result["endpoints"].values()), 24)
        self.assertEqual(result["p95_ms"], 2)


if __name__ == "__main__":
    unittest.main()
