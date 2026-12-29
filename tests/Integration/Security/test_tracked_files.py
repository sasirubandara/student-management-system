"""Exercise the repository privacy gate with disposable synthetic Git trees."""

import importlib.util
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[3]
SCRIPT = ROOT / "scripts/security/check_tracked_files.py"
SPEC = importlib.util.spec_from_file_location("tracked_files", SCRIPT)
CHECK = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(CHECK)


class TrackedPrivacyTests(unittest.TestCase):
    def test_denies_runtime_and_credential_paths(self):
        for path in (".env.production", "config/.env.local", "storage/app/private/student.pdf",
                     "database/database.sqlite-wal", "public/export.xlsx", "backup.tar.gz",
                     "config/auth.json", "server.key", "storage/logs/laravel.log",
                     "bootstrap/cache/config.php", "public/build/app.js", "nested/node_modules/a.js",
                     "credentials/.ssh/config"):
            with self.subTest(path=path):
                self.assertTrue(CHECK.path_findings(path, "100644", "blob"))

    def test_permits_project_templates_and_tracked_source(self):
        for path in (".env.example", ".env.production.example", "storage/app/private/.gitignore",
                     "bootstrap/cache/.gitignore", "database/migrations/example.php",
                     "public/css/welcome.css", "composer.lock"):
            self.assertEqual(set(), CHECK.path_findings(path, "100644", "blob"))

    def test_rejects_non_regular_and_unsafe_entries(self):
        for path, mode, kind in (("linked", "120000", "blob"), ("module", "160000", "commit"),
                                 ("sensitive\nname", "100644", "blob")):
            self.assertTrue(CHECK.path_findings(path, mode, kind))

    def test_detects_selected_material_without_logging_it(self):
        samples = {
            "PRIVATE_KEY_MATERIAL": b"-----BEGIN " + b"OPENSSH PRIVATE KEY-----",
            "GITHUB_CREDENTIAL": b"gh" + b"p_" + b"A" * 36,
            "AWS_ACCESS_KEY": b"AK" + b"IA" + b"Z" * 16,
            "SLACK_CREDENTIAL": b"xo" + b"xb-" + b"X" * 24,
        }
        for label, material in samples.items():
            self.assertIn(label, CHECK.content_findings("app/example.php", material))
        self.assertEqual({"POPULATED_TEMPLATE_SECRET"},
                         CHECK.content_findings(".env.example", b"APP_KEY=synthetic-not-a-real-key\n"))
        self.assertEqual(set(), CHECK.content_findings(".env.example", b"APP_KEY=\nDB_PASSWORD=null\n"))
        self.assertEqual({"REGISTRY_CREDENTIAL_CONFIG"},
                         CHECK.content_findings(".npmrc", b"//registry.example.test/:_authToken=synthetic\n"))

    def run_gate(self, files, untracked=None):
        with tempfile.TemporaryDirectory() as root:
            def git(*args):
                subprocess.run(["git", "-C", root, *args], check=True, stdout=subprocess.DEVNULL,
                               stderr=subprocess.DEVNULL)
            git("init", "-q")
            for name, data in files.items():
                target = Path(root) / name
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(data)
            git("add", ".")
            git("-c", "user.name=Fixture", "-c", "user.email=fixture@example.test",
                "commit", "-qm", "synthetic")
            if untracked:
                (Path(root) / ".env").write_bytes(untracked)
            return subprocess.run([sys.executable, str(SCRIPT)], cwd=root, capture_output=True,
                                  check=False, env={**os.environ, "PYTHONDONTWRITEBYTECODE": "1"})

    def test_scans_reviewed_commit_not_untracked_private_files(self):
        result = self.run_gate({"app/example.php": b"<?php\n"}, b"synthetic-untracked-secret")
        self.assertEqual(0, result.returncode)
        self.assertIn(b"PASS:", result.stdout)
        self.assertNotIn(b"synthetic-untracked-secret", result.stdout + result.stderr)

    def test_rejects_committed_artifacts_with_fixed_diagnostics(self):
        result = self.run_gate({
            "private-student-name.csv": b"synthetic-confidential-data",
            "app/example.php": b"gh" + b"p_" + b"B" * 36,
        })
        self.assertEqual(1, result.returncode)
        self.assertIn(b"RUNTIME_OR_EXPORT_FILE", result.stderr)
        self.assertIn(b"GITHUB_CREDENTIAL", result.stderr)
        self.assertNotIn(b"private-student-name", result.stderr)
        self.assertNotIn(b"synthetic-confidential-data", result.stderr)
        self.assertNotIn(b"B" * 36, result.stderr)


if __name__ == "__main__":
    unittest.main()
