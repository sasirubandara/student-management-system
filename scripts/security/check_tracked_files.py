#!/usr/bin/env python3
"""Check the reviewed Git tree without printing paths or matched secret material."""

import collections
import re
import subprocess
import sys

MAX_BLOB = 8 * 1024 * 1024
MAX_TREE = 64 * 1024 * 1024
MAX_ENTRIES = 10000
TEMPLATES = {".env.example", ".env.production.example"}
PRIVATE_NAMES = {"auth.json", ".netrc", ".git-credentials", ".envrc",
                 "id_rsa", "id_ed25519", "id_ecdsa", "id_dsa"}
PRIVATE_SUFFIXES = (".key", ".p12", ".pfx", ".jks", ".keystore")
DATA_SUFFIXES = (".sqlite", ".sqlite3", ".db", ".sqlite-wal", ".sqlite-shm",
                 ".sqlite-journal", ".sqlite3-wal", ".sqlite3-shm",
                 ".sqlite3-journal", ".db-wal", ".db-shm", ".db-journal",
                 ".sql", ".dump", ".bak", ".log", ".csv", ".xlsx", ".xls",
                 ".zip", ".tar", ".tgz", ".gz", ".7z", ".rar")
SIGNATURES = {
    "PRIVATE_KEY_MATERIAL": re.compile(rb"-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED )?PRIVATE KEY-----"),
    "GITHUB_CREDENTIAL": re.compile(rb"(?<![A-Za-z0-9])(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{60,})(?![A-Za-z0-9_])"),
    "AWS_ACCESS_KEY": re.compile(rb"(?<![A-Z0-9])(?:AKIA|ASIA)[A-Z0-9]{16}(?![A-Z0-9])"),
    "SLACK_CREDENTIAL": re.compile(rb"(?<![A-Za-z0-9])xox[baprs]-[A-Za-z0-9-]{20,}"),
}
SECRET_ENV_NAMES = {
    "APP_KEY", "APP_PREVIOUS_KEYS", "DB_URL", "DB_PASSWORD",
    "REDIS_PASSWORD", "REDIS_URL", "MAIL_PASSWORD", "MAIL_URL",
    "AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY", "AWS_SESSION_TOKEN",
    "BACKUP_ENCRYPTION_KEY", "MEMCACHED_PASSWORD", "PUSHER_APP_SECRET",
}


def path_findings(path, mode, kind):
    if mode not in {"100644", "100755"} or kind != "blob":
        return {"UNSUPPORTED_TRACKED_ENTRY"}
    if any(ord(ch) < 32 or ord(ch) == 127 or ch == "\\" for ch in path):
        return {"UNSAFE_TRACKED_PATH"}

    lower_path = path.lower()
    parts = lower_path.split("/")
    name = parts[-1]
    findings = set()
    if name == ".env" or name.startswith(".env."):
        if path not in TEMPLATES:
            findings.add("ENVIRONMENT_FILE")
    if name in PRIVATE_NAMES or name.endswith(PRIVATE_SUFFIXES) or ".ssh" in parts:
        findings.add("CREDENTIAL_FILE")
    if name.endswith(DATA_SUFFIXES) or ".log." in name:
        findings.add("RUNTIME_OR_EXPORT_FILE")
    if (parts[0] == "storage" and name != ".gitignore"
            or lower_path.startswith("bootstrap/cache/") and name != ".gitignore"
            or lower_path.startswith(("public/build/", "public/storage/"))
            or lower_path == "public/hot" or any(part in {"node_modules", "vendor"} for part in parts)):
        findings.add("GENERATED_OR_PRIVATE_STORAGE")
    return findings


def content_findings(path, data):
    findings = {label for label, pattern in SIGNATURES.items() if pattern.search(data)}
    if path in TEMPLATES:
        for line in data.decode("utf-8", errors="strict").splitlines():
            match = re.match(r"^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$", line)
            if match and match.group(1).upper() in SECRET_ENV_NAMES:
                value = match.group(2).strip()
                if value not in {"", "null", '""', "''"}:
                    findings.add("POPULATED_TEMPLATE_SECRET")
    if path.lower().endswith(".npmrc"):
        if re.search(rb"(?im)^\s*(?:[^\r\n=]*:)?(?:_authToken|_auth|_password|username|password|keyfile|certfile)\s*=", data):
            findings.add("REGISTRY_CREDENTIAL_CONFIG")
    return findings


def git(*args):
    return subprocess.run(["git", *args], check=True, stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL, timeout=15).stdout


def scan():
    entries = git("ls-tree", "-rlz", "--full-tree", "HEAD").split(b"\0")
    findings = collections.Counter()
    total = 0
    count = 0
    seen = 0
    for entry in entries:
        if not entry:
            continue
        seen += 1
        if seen > MAX_ENTRIES:
            raise ValueError("tree limit")
        metadata, raw_path = entry.split(b"\t", 1)
        mode, kind, oid, size = metadata.decode("ascii").split()
        try:
            path = raw_path.decode("utf-8", errors="strict")
        except UnicodeError:
            findings["UNSAFE_TRACKED_PATH"] += 1
            continue
        problems = path_findings(path, mode, kind)
        if problems:
            findings.update(problems)
            continue
        length = int(size)
        total += length
        if length > MAX_BLOB or total > MAX_TREE:
            findings["SCAN_LIMIT_EXCEEDED"] += 1
            continue
        data = git("cat-file", "blob", oid)
        if len(data) != length:
            raise ValueError("blob size mismatch")
        findings.update(content_findings(path, data))
        count += 1
    return count, findings


def main():
    try:
        count, findings = scan()
    except (OSError, ValueError, UnicodeError, subprocess.SubprocessError):
        print("FAIL: repository privacy scan could not complete.", file=sys.stderr)
        return 1
    if findings:
        for label, count_for_label in sorted(findings.items()):
            print(f"FAIL: {label}: {count_for_label}", file=sys.stderr)
        return 1
    print(f"PASS: checked {count} tracked blobs for prohibited artifacts and selected credential signatures.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
