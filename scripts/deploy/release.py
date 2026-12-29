#!/usr/bin/env python3
"""Build and activate a trusted, immutable-source release on a Linux host."""

import argparse
import contextlib
import fcntl
import gzip
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile

MAX_BYTES = 1024 * 1024 * 1024
MAX_ENTRIES = 100_000
CHUNK = 1024 * 1024
ROOTS = {
    "VERSION", "CHANGELOG.md",
    "app", "artisan", "bootstrap", "composer.json", "composer.lock",
    "config", "database", "package.json", "package-lock.json", "public",
    "resources", "routes", "scripts", "vendor", ".release-id",
}
REQUIRED = {
    "artisan", "bootstrap/app.php", "composer.json", "composer.lock",
    "public/index.php", "public/build/manifest.json", "vendor/autoload.php",
    ".release-id",
}


class ReleaseError(Exception):
    """Fixed, operator-facing diagnostic."""


def require(condition, label):
    if not condition:
        raise ReleaseError(label)


def release_id(value):
    require(isinstance(value, str) and re.fullmatch(r"[0-9a-f]{40}", value),
            "INVALID_RELEASE_ID")
    return value


def digest_value(value):
    require(isinstance(value, str) and re.fullmatch(r"[0-9a-f]{64}", value),
            "INVALID_ARTIFACT_DIGEST")
    return value


def safe_name(name):
    path = PurePosixPath(name)
    parts = path.parts
    require(bool(parts) and not path.is_absolute()
            and str(path) == name and len(name) <= 1024
            and all(part not in (".", "..")
                    and not any(ord(ch) < 32 or ord(ch) == 127 or ch == "\\" for ch in part)
                    for part in parts)
            and parts[0] in ROOTS, "UNSAFE_ARCHIVE_PATH")
    # Runtime caches, environment files, user data and build dependencies never ship.
    require(not any(part in (".env", ".git", "node_modules") for part in parts)
            and not (parts[0] == "bootstrap" and len(parts) > 2
                     and parts[1] == "cache" and parts[2] != ".gitignore")
            and not (parts[0] == "public" and len(parts) > 1
                     and parts[1] in ("hot", "storage"))
            and not (parts[0] == "database" and name.endswith((".sqlite", ".sqlite3")))
            and not (parts[0] == "vendor" and len(parts) > 1 and parts[1] == "bin")
            and not (parts[0] == "scripts" and len(parts) > 1 and parts[1] != "backup"),
            "EXCLUDED_ARCHIVE_PATH")
    # Also reject private runtime material disguised as source or build output.
    # Vendor files come from the reviewed Composer lock and have their own
    # package layout; apply the broader project-source restrictions outside it.
    if parts[0] != "vendor":
        lower = tuple(part.lower() for part in parts)
        require(not any(part == ".env" or part.startswith(".env.") or part in
                        {"auth.json", ".netrc", ".git-credentials", ".ssh"} for part in lower)
                and not lower[-1].endswith((".key", ".p12", ".pfx", ".jks", ".keystore",
                                           ".sqlite", ".sqlite3", ".db", ".sqlite-wal", ".sqlite-shm",
                                           ".sqlite-journal", ".sqlite3-wal", ".sqlite3-shm",
                                           ".sqlite3-journal", ".db-wal", ".db-shm", ".db-journal",
                                           ".sql", ".dump", ".bak", ".log", ".csv", ".xlsx", ".xls",
                                           ".zip", ".tar", ".tgz", ".gz", ".7z", ".rar")),
                "EXCLUDED_ARCHIVE_PATH")
    return path


def file_digest(path):
    require(path.is_file() and not path.is_symlink(), "INVALID_RELEASE_FILE")
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def checked_file(path, private=False):
    info = path.lstat()
    require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1
            and info.st_uid == os.geteuid()
            and not info.st_mode & (0o077 if private else 0o022),
            "UNSAFE_DEPLOYMENT_FILE")
    return path


def owned_dir(path, private=False):
    info = path.lstat()
    require(path.resolve(strict=True) == path and stat.S_ISDIR(info.st_mode)
            and info.st_uid == os.geteuid()
            and not info.st_mode & (0o077 if private else 0o022),
            "UNSAFE_DEPLOYMENT_DIRECTORY")
    return path


def package(source, destination, commit):
    """Archive only the runtime allowlist from a disposable build workspace."""
    commit = release_id(commit)
    source = source.resolve(strict=True)
    require(not destination.exists() and not destination.is_symlink(), "ARTIFACT_ALREADY_EXISTS")
    marker = source / ".release-id"
    with marker.open("x", encoding="ascii") as stream:
        stream.write(commit + "\n")

    entries = []
    total = 0
    for name in sorted(ROOTS):
        root = source / name
        if not root.exists():
            continue
        for path in [root, *sorted(root.rglob("*"))] if root.is_dir() else [root]:
            relative = path.relative_to(source).as_posix()
            # Package discovery and Composer executable proxies are rebuilt/unused on the host.
            if relative.startswith("bootstrap/cache/") and relative != "bootstrap/cache/.gitignore":
                continue
            if relative == "vendor/bin" or relative.startswith("vendor/bin/"):
                continue
            safe_name(relative)
            info = path.lstat()
            require(stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode),
                    "UNSUPPORTED_ARTIFACT_ENTRY")
            total += info.st_size if stat.S_ISREG(info.st_mode) else 0
            entries.append((relative, path, info))
            require(total <= MAX_BYTES and len(entries) <= MAX_ENTRIES, "ARTIFACT_LIMIT_EXCEEDED")

    names = {name for name, _, info in entries if stat.S_ISREG(info.st_mode)}
    require(REQUIRED <= names, "INCOMPLETE_RELEASE")
    with destination.open("xb") as raw:
        with gzip.GzipFile(filename="", fileobj=raw, mode="wb", mtime=0) as compressed:
            with tarfile.open(fileobj=compressed, mode="w", format=tarfile.PAX_FORMAT) as archive:
                for name, path, info in sorted(entries):
                    member = tarfile.TarInfo(name)
                    member.mtime = 0
                    member.mode = 0o755 if stat.S_ISDIR(info.st_mode) else 0o644
                    if stat.S_ISDIR(info.st_mode):
                        member.type = tarfile.DIRTYPE
                        archive.addfile(member)
                    else:
                        member.size = info.st_size
                        with path.open("rb") as stream:
                            archive.addfile(member, stream)
    print(file_digest(destination))


def extract_verified(artifact, digest, directory, commit):
    """Verify a private copy of the archive before bounded, manual extraction."""
    digest_value(digest)
    with tempfile.TemporaryFile() as private:
        fd = os.open(artifact, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(fd, "rb") as original:
            info = os.fstat(original.fileno())
            require(stat.S_ISREG(info.st_mode) and 0 < info.st_size <= MAX_BYTES,
                    "INVALID_ARTIFACT_FILE")
            h = hashlib.sha256()
            copied = 0
            while data := original.read(CHUNK):
                copied += len(data)
                require(copied <= MAX_BYTES, "ARTIFACT_LIMIT_EXCEEDED")
                private.write(data)
                h.update(data)
        require(h.hexdigest() == digest, "ARTIFACT_DIGEST_MISMATCH")
        private.seek(0)
        seen = set()
        files = set()
        total = 0
        with tarfile.open(fileobj=private, mode="r:gz") as archive:
            for member in archive:
                name = member.name
                rel = safe_name(name)
                require(name not in seen and len(seen) < MAX_ENTRIES,
                        "DUPLICATE_OR_EXCESS_ARCHIVE_ENTRY")
                seen.add(name)
                require(member.type in (tarfile.DIRTYPE, tarfile.REGTYPE, tarfile.AREGTYPE),
                        "UNSUPPORTED_ARTIFACT_ENTRY")
                total += member.size
                require(0 <= member.size and total <= MAX_BYTES, "ARTIFACT_LIMIT_EXCEEDED")
                target = directory.joinpath(*rel.parts)
                target.parent.mkdir(parents=True, exist_ok=True)
                if member.isdir():
                    target.mkdir(exist_ok=True)
                    require(target.is_dir(), "ARCHIVE_DIRECTORY_CONFLICT")
                    continue
                reader = archive.extractfile(member)
                require(reader is not None, "INVALID_ARCHIVE_FILE")
                with reader, target.open("xb") as output:
                    shutil.copyfileobj(reader, output, CHUNK)
                require(target.stat().st_size == member.size, "INCOMPLETE_ARCHIVE_FILE")
                files.add(name)
        require(REQUIRED <= files, "INCOMPLETE_RELEASE")
        require((directory / ".release-id").read_bytes() == (commit + "\n").encode("ascii"),
                "ARTIFACT_RELEASE_MISMATCH")


def current_release(root):
    current = root / "current"
    if not current.is_symlink():
        require(not current.exists(), "UNSAFE_CURRENT_POINTER")
        return None
    target = os.readlink(current)
    match = re.fullmatch(r"releases/([0-9a-f]{40})", target)
    require(match is not None, "UNSAFE_CURRENT_POINTER")
    require((root / target).is_dir(), "INVALID_CURRENT_RELEASE")
    return checked_release(root, match.group(1))


def checked_release(root, commit):
    directory = owned_dir(root / "releases" / release_id(commit))
    marker = checked_file(directory / ".release-id")
    require(marker.read_bytes() == (commit + "\n").encode("ascii"), "INVALID_RELEASE_MARKER")
    return directory


@contextlib.contextmanager
def locked_root(root):
    root = Path(root).absolute()
    require(root != Path("/") and os.geteuid() != 0, "USE_DEDICATED_NON_ROOT_DEPLOYMENT_USER")
    owned_dir(root)
    owned_dir(root / "releases")
    owned_dir(root / "shared", private=True)
    fd = os.open(root / ".deploy.lock", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
    try:
        checked_file(root / ".deploy.lock", private=True)
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as exc:
            raise ReleaseError("DEPLOYMENT_LOCK_BUSY") from exc
        current_release(root)
        yield root
    finally:
        os.close(fd)


def stage(root, commit, artifact, digest):
    destination = root / "releases" / release_id(commit)
    require(not destination.exists() and not destination.is_symlink(), "RELEASE_ALREADY_EXISTS")
    with tempfile.TemporaryDirectory(prefix=".stage-", dir=root / "releases") as temp:
        incoming = Path(temp) / "release"
        incoming.mkdir()
        extract_verified(artifact, digest, incoming, commit)
        # Only the public tree is readable by the dedicated web-server group.
        # Everything else remains accessible exclusively to the deployment identity.
        for path in (incoming / "public").rglob("*"):
            path.chmod(0o2750 if path.is_dir() else 0o640)
        (incoming / "public").chmod(0o2750)
        incoming.chmod(0o2750)
        require(incoming.stat().st_gid == (root / "releases").stat().st_gid
                and (incoming / "public").stat().st_gid == incoming.stat().st_gid
                and all(path.stat().st_gid == incoming.stat().st_gid
                        for path in (incoming / "public").rglob("*")),
                "INVALID_RELEASE_GROUP")
        os.rename(incoming, destination)
    print("RELEASE_STAGED")


def storage(root):
    shared = owned_dir(root / "shared" / "storage", private=True)
    for relative in ("app", "app/private", "app/public", "logs", "framework",
                     "framework/cache", "framework/sessions", "framework/views"):
        owned_dir(shared / relative, private=True)
    return shared


def runtime_env(root, release):
    shared = storage(root)
    result = {key: os.environ[key] for key in ("PATH", "HOME", "LANG", "LC_ALL") if key in os.environ}
    result["LARAVEL_STORAGE_PATH"] = str(shared)
    result["VIEW_COMPILED_PATH"] = str(release / "storage" / "framework" / "views")
    return result


def run(root, release, label, arguments):
    # No inherited APP_*, database, cache or shell configuration overrides.
    # Never print raw tool output, which may include connection settings.
    try:
        completed = subprocess.run(arguments, cwd=release, env=runtime_env(root, release),
                                   stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                                   stderr=subprocess.DEVNULL, timeout=900, check=False)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise ReleaseError(label) from exc
    require(completed.returncode == 0, label)


def artisan(root, release, label, *arguments):
    run(root, release, label, ["php", "artisan", *arguments, "--no-interaction"])


def atomic_private_file(path, value):
    fd, temporary = tempfile.mkstemp(prefix=".write-", dir=path.parent)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(value)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def cache_fingerprint(release):
    cache = owned_dir(release / "bootstrap" / "cache")
    files = sorted(cache.glob("*.php"))
    require(any(path.name == "config.php" for path in files), "MISSING_CONFIG_CACHE")
    return {path.name: file_digest(checked_file(path)) for path in files}


def prepare(root, commit):
    release = checked_release(root, commit)
    require(current_release(root) != release, "CANNOT_PREPARE_ACTIVE_RELEASE")
    env = checked_file(root / "shared" / ".env", private=True)
    require(0 < env.stat().st_size <= 65536, "INVALID_ENVIRONMENT_FILE")
    storage(root)
    prepared = release / ".prepared.json"
    if prepared.exists() or prepared.is_symlink():
        checked_file(prepared, private=True).unlink()
    atomic_private_file(release / ".env", env.read_bytes())

    # Only clear release-local generated PHP caches; never clear shared application cache.
    cache = owned_dir(release / "bootstrap" / "cache")
    for path in cache.glob("*.php"):
        checked_file(path).unlink()
    views = release / "storage" / "framework" / "views"
    views.mkdir(parents=True, exist_ok=True)
    owned_dir(views, private=True)

    run(root, release, "PLATFORM_REQUIREMENTS_FAILED",
        ["composer", "check-platform-reqs", "--no-dev", "--no-interaction"])
    artisan(root, release, "PRODUCTION_CONFIGURATION_FAILED",
            "security:check-production", "--require-production")
    for task in ("config:cache", "route:cache", "event:cache", "view:cache"):
        artisan(root, release, "RELEASE_CACHE_BUILD_FAILED", task)
    artisan(root, release, "RELEASE_VERIFICATION_FAILED", "security:verify-deployment")
    record = {"release": commit, "environment": file_digest(release / ".env"),
              "caches": cache_fingerprint(release)}
    atomic_private_file(prepared, json.dumps(record, sort_keys=True).encode("ascii"))
    print("RELEASE_PREPARED")


def verify_prepared(root, commit):
    release = checked_release(root, commit)
    marker = checked_file(release / ".prepared.json", private=True)
    require(marker.stat().st_size <= 65536, "INVALID_PREPARATION_MARKER")
    record = json.loads(marker.read_text(encoding="ascii"))
    require(record == {"release": commit,
                       "environment": file_digest(checked_file(release / ".env", private=True)),
                       "caches": cache_fingerprint(release)}, "PREPARED_RELEASE_CHANGED")
    require(record["environment"] == file_digest(checked_file(root / "shared" / ".env", private=True)),
            "DEPLOYMENT_ENVIRONMENT_CHANGED")
    artisan(root, release, "RELEASE_VERIFICATION_FAILED", "security:verify-deployment")
    return release


def migrate(root, commit, confirm, backup_verified, maintenance_confirmed):
    require(confirm == commit and backup_verified and maintenance_confirmed,
            "MIGRATION_ATTESTATION_REQUIRED")
    release = verify_prepared(root, commit)
    require(current_release(root) != release, "CANNOT_MIGRATE_ACTIVE_RELEASE")
    artisan(root, release, "MIGRATION_FAILED_REVIEW_DATABASE_STATE", "migrate", "--force")
    print("MIGRATION_COMPLETED")


def activate(root, commit, confirm, schema_compatible):
    require(confirm == commit and schema_compatible, "ACTIVATION_ATTESTATION_REQUIRED")
    verify_prepared(root, commit)
    old = current_release(root)
    # Replacing one symlink on one filesystem is atomic. No automatic schema rollback.
    with tempfile.TemporaryDirectory(prefix=".activate-", dir=root) as temp:
        pointer = Path(temp) / "current"
        pointer.symlink_to("releases/" + commit)
        os.replace(pointer, root / "current")
    print("RELEASE_ACTIVATED")
    if old is not None:
        print("PREVIOUS_RELEASE=" + old.name)


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="action", required=True)
    build = sub.add_parser("package")
    build.add_argument("source", type=Path)
    build.add_argument("artifact", type=Path)
    build.add_argument("release")
    for action in ("stage", "prepare", "migrate", "activate"):
        command = sub.add_parser(action)
        command.add_argument("root", type=Path)
        command.add_argument("release")
        if action == "stage":
            command.add_argument("artifact", type=Path)
            command.add_argument("sha256")
        if action in ("migrate", "activate"):
            command.add_argument("--confirm", required=True)
        if action == "migrate":
            command.add_argument("--backup-verified", action="store_true")
            command.add_argument("--maintenance-confirmed", action="store_true")
        if action == "activate":
            command.add_argument("--schema-compatible", action="store_true")
    args = parser.parse_args()
    try:
        release_id(args.release)
        if args.action == "package":
            package(args.source, args.artifact, args.release)
            return 0
        with locked_root(args.root) as root:
            if args.action == "stage":
                stage(root, args.release, args.artifact, args.sha256)
            elif args.action == "prepare":
                prepare(root, args.release)
            elif args.action == "migrate":
                migrate(root, args.release, args.confirm, args.backup_verified, args.maintenance_confirmed)
            else:
                activate(root, args.release, args.confirm, args.schema_compatible)
        return 0
    except ReleaseError as exc:
        print(str(exc), file=sys.stderr)
    except (OSError, ValueError, tarfile.TarError, EOFError):
        print("RELEASE_OPERATION_REJECTED", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
