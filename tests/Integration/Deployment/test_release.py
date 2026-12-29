import contextlib
import hashlib
import importlib.util
import io
import os
from pathlib import Path
import tarfile
import tempfile
import unittest
from unittest.mock import patch

MODULE = Path(__file__).resolve().parents[3] / "scripts" / "deploy" / "release.py"
spec = importlib.util.spec_from_file_location("release", MODULE)
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)

FIRST = "a" * 40
SECOND = "b" * 40


class ReleaseLifecycleTest(unittest.TestCase):
    def setUp(self):
        self.previous_umask = os.umask(0o077)
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.addCleanup(os.umask, self.previous_umask)
        self.root = Path(self.temp.name) / "deployment"
        self.root.mkdir()
        (self.root / "releases").mkdir()
        (self.root / "releases").chmod(0o2750)
        (self.root / "shared").mkdir()
        (self.root / "shared" / ".env").write_text("APP_ENV=production\nSECRET=private-fixture\n")
        for name in ("app/private", "app/public", "logs", "framework/cache",
                     "framework/sessions", "framework/views"):
            (self.root / "shared" / "storage" / name).mkdir(parents=True)

    def artifact(self, commit=FIRST, extra=None):
        path = Path(self.temp.name) / (commit + ".tar.gz")
        with tarfile.open(path, "w:gz") as archive:
            for name in sorted(release.REQUIRED):
                data = (commit + "\n").encode() if name == ".release-id" else b"fixture"
                member = tarfile.TarInfo(name)
                member.size = len(data)
                archive.addfile(member, io.BytesIO(data))
            if extra:
                extra(archive)
        return path, hashlib.sha256(path.read_bytes()).hexdigest()

    def stage(self, commit=FIRST):
        artifact, digest = self.artifact(commit)
        release.stage(self.root, commit, artifact, digest)
        return self.root / "releases" / commit

    def prepare(self, commit=FIRST):
        directory = self.root / "releases" / commit

        def run_fixture(root, target, label, args):
            self.assertEqual(root, self.root)
            self.assertEqual(target, directory)
            self.assertNotIn("migrate", args)
            if "config:cache" in args:
                (directory / "bootstrap" / "cache" / "config.php").write_text("fixture-cache")

        with patch.object(release, "run", side_effect=run_fixture) as run:
            release.prepare(self.root, commit)
            return run.call_args_list

    def test_stage_prepare_activate_and_code_only_rollback(self):
        first = self.stage()
        (first / "bootstrap" / "cache").mkdir()
        calls = self.prepare()
        commands = [call.args[3] for call in calls]
        self.assertEqual(commands[0], ["composer", "check-platform-reqs", "--no-dev", "--no-interaction"])
        self.assertIn("security:verify-deployment", commands[-1])
        self.assertEqual((first / ".env").stat().st_mode & 0o777, 0o600)
        self.assertEqual((first / "public" / "index.php").stat().st_mode & 0o777, 0o640)
        with patch.object(release, "run"):
            release.activate(self.root, FIRST, FIRST, True)
        self.assertEqual(os.readlink(self.root / "current"), "releases/" + FIRST)

        second = self.stage(SECOND)
        (second / "bootstrap" / "cache").mkdir()
        self.prepare(SECOND)
        with patch.object(release, "run"):
            release.activate(self.root, SECOND, SECOND, True)
            release.activate(self.root, FIRST, FIRST, True)
        self.assertEqual(release.current_release(self.root), first)
        self.assertTrue(second.is_dir())
        self.assertTrue((self.root / "shared" / "storage" / "app" / "private").is_dir())

    def test_bad_checksum_and_release_identity_never_create_release(self):
        artifact, digest = self.artifact()
        with self.assertRaisesRegex(release.ReleaseError, "ARTIFACT_DIGEST_MISMATCH"):
            release.stage(self.root, FIRST, artifact, "0" * 64)
        with self.assertRaisesRegex(release.ReleaseError, "ARTIFACT_RELEASE_MISMATCH"):
            release.stage(self.root, SECOND, artifact, digest)
        self.assertEqual(list((self.root / "releases").iterdir()), [])

    def test_reject_archive_traversal_absolute_paths_symlinks_and_duplicates(self):
        for name, kind in [
            ("../escaped", tarfile.REGTYPE),
            ("/etc/escaped", tarfile.REGTYPE),
            ("public/link", tarfile.SYMTYPE),
            ("public/hardlink", tarfile.LNKTYPE),
            ("public/index.php", tarfile.REGTYPE),
            ("public/hot", tarfile.REGTYPE),
            ("bootstrap/cache/config.php", tarfile.REGTYPE),
            ("config/.env.production", tarfile.REGTYPE),
            ("database/database.sqlite-wal", tarfile.REGTYPE),
            ("public/student-export.xlsx", tarfile.REGTYPE),
            ("config/auth.json", tarfile.REGTYPE),
            ("public/private.key", tarfile.REGTYPE),
            ("public/backup.tar.gz", tarfile.REGTYPE),
        ]:
            with self.subTest(name=name):
                def extra(archive):
                    member = tarfile.TarInfo(name)
                    member.type = kind
                    member.linkname = "/etc/passwd"
                    archive.addfile(member)
                artifact, digest = self.artifact(extra=extra)
                with self.assertRaises(release.ReleaseError):
                    release.stage(self.root, FIRST, artifact, digest)
                self.assertFalse((self.root / "releases" / FIRST).exists())

    def test_failed_verification_preserves_current_release(self):
        first = self.stage()
        (first / "bootstrap" / "cache").mkdir()
        self.prepare()
        with patch.object(release, "run"):
            release.activate(self.root, FIRST, FIRST, True)
        second = self.stage(SECOND)
        (second / "bootstrap" / "cache").mkdir()
        self.prepare(SECOND)
        with patch.object(release, "run", side_effect=release.ReleaseError("RELEASE_VERIFICATION_FAILED")):
            with self.assertRaises(release.ReleaseError):
                release.activate(self.root, SECOND, SECOND, True)
        self.assertEqual(release.current_release(self.root), first)

    def test_preparation_failure_does_not_create_ready_marker(self):
        first = self.stage()
        (first / "bootstrap" / "cache").mkdir()
        with patch.object(release, "run", side_effect=release.ReleaseError("PLATFORM_REQUIREMENTS_FAILED")):
            with self.assertRaises(release.ReleaseError):
                release.prepare(self.root, FIRST)
        self.assertFalse((first / ".prepared.json").exists())

    def test_reject_changed_environment_or_cached_artifacts(self):
        first = self.stage()
        (first / "bootstrap" / "cache").mkdir()
        self.prepare()
        (first / "bootstrap" / "cache" / "config.php").write_text("changed")
        with self.assertRaisesRegex(release.ReleaseError, "PREPARED_RELEASE_CHANGED"):
            release.verify_prepared(self.root, FIRST)
        self.prepare()
        (self.root / "shared" / ".env").write_text("APP_ENV=production\nSECRET=rotated\n")
        with self.assertRaisesRegex(release.ReleaseError, "DEPLOYMENT_ENVIRONMENT_CHANGED"):
            release.verify_prepared(self.root, FIRST)

    def test_attestations_required_and_migrations_are_explicit(self):
        first = self.stage()
        (first / "bootstrap" / "cache").mkdir()
        self.prepare()
        with patch.object(release, "run") as run:
            with self.assertRaisesRegex(release.ReleaseError, "ACTIVATION_ATTESTATION_REQUIRED"):
                release.activate(self.root, FIRST, FIRST, False)
            with self.assertRaisesRegex(release.ReleaseError, "MIGRATION_ATTESTATION_REQUIRED"):
                release.migrate(self.root, FIRST, FIRST, False, True)
            run.assert_not_called()
            release.migrate(self.root, FIRST, FIRST, True, True)
            self.assertEqual(run.call_args.args[3], ["php", "artisan", "migrate", "--force", "--no-interaction"])
        self.assertFalse((self.root / "current").exists())

    def test_reject_unmanaged_current_pointer_and_symlinked_storage(self):
        (self.root / "current").symlink_to("/tmp")
        with self.assertRaisesRegex(release.ReleaseError, "UNSAFE_CURRENT_POINTER"):
            release.current_release(self.root)
        (self.root / "current").unlink()
        private = self.root / "shared" / "storage" / "app" / "private"
        private.rmdir()
        private.symlink_to("/tmp")
        with self.assertRaisesRegex(release.ReleaseError, "UNSAFE_DEPLOYMENT_DIRECTORY"):
            release.storage(self.root)

    def test_runtime_environment_does_not_forward_secret_overrides(self):
        directory = self.stage()
        with patch.dict(os.environ, {"APP_CONFIG_CACHE": "/tmp/unsafe", "DB_PASSWORD": "private", "APP_ENV": "testing"}):
            environment = release.runtime_env(self.root, directory)
        self.assertNotIn("APP_CONFIG_CACHE", environment)
        self.assertNotIn("DB_PASSWORD", environment)
        self.assertNotIn("APP_ENV", environment)
        self.assertEqual(environment["LARAVEL_STORAGE_PATH"], str(self.root / "shared" / "storage"))

    def test_lock_rejects_concurrent_operation(self):
        if os.geteuid() == 0:
            self.skipTest("The deployment CLI intentionally rejects root.")
        with release.locked_root(self.root):
            with self.assertRaisesRegex(release.ReleaseError, "DEPLOYMENT_LOCK_BUSY"):
                with release.locked_root(self.root):
                    self.fail("second lock acquired")

    def test_package_allowlist_omits_environment_cache_and_build_dependencies(self):
        source = Path(self.temp.name) / "source"
        source.mkdir()
        for name in release.REQUIRED - {".release-id"}:
            path = source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text("fixture")
        for name in (".env", "storage/app/private/data", "node_modules/module", "bootstrap/cache/config.php"):
            path = source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text("private")
        artifact = Path(self.temp.name) / "packed.tar.gz"
        with contextlib.redirect_stdout(io.StringIO()):
            release.package(source, artifact, FIRST)
        with tarfile.open(artifact) as archive:
            names = archive.getnames()
        self.assertTrue(release.REQUIRED <= set(names))
        for name in (".env", "storage/app/private/data", "node_modules/module", "bootstrap/cache/config.php"):
            self.assertNotIn(name, names)

    def test_infrastructure_templates_preserve_runtime_and_public_boundary(self):
        project = MODULE.parents[2]
        nginx = (project / "deploy/nginx/student-management.conf.example").read_text()
        pool = (project / "deploy/php-fpm/student-management.conf.example").read_text()
        worker = (project / "deploy/systemd/student-management-worker@.service").read_text()
        scheduler = (project / "deploy/systemd/student-management-scheduler.service").read_text()
        monitor = (project / "deploy/systemd/student-management-monitor.service").read_text()
        self.assertIn("root /srv/student-management/current/public;", nginx)
        self.assertIn("location = /index.php", nginx)
        self.assertIn(r"location ~ \.php(?:/|$)", nginx)
        self.assertIn("location ^~ /storage/", nginx)
        self.assertIn("env[LARAVEL_STORAGE_PATH] = /srv/student-management/shared/storage", pool)
        for unit in (worker, scheduler, monitor):
            self.assertIn("User=sms", unit)
            self.assertIn("WorkingDirectory=/srv/student-management/current", unit)
            self.assertIn("Environment=LARAVEL_STORAGE_PATH=/srv/student-management/shared/storage", unit)
        self.assertIn("--queue=%i --timeout=60 --tries=1", worker)
        self.assertIn("artisan schedule:run --no-interaction", scheduler)
        self.assertIn("artisan operations:check --json --no-interaction", monitor)


if __name__ == "__main__":
    unittest.main()
