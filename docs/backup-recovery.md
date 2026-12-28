# Database backup and disaster recovery

Issue #83 develops an opt-in, CLI-oriented backup and isolated recovery architecture. This document records the configuration preflight introduced in Phase 02. Phase 03A adds an isolated SQLite snapshot primitive for automated tests only. **No production backup generation, persistent archive publication, restore, scheduling or retention has been implemented yet.**

## Configuration preflight

Both environment examples default to disabled backup and scheduling. Leave them disabled until an authorized operator has verified the intended deployment profile. The command `php artisan backup:check` is read-only; use the `--require-enabled` option to reject a disabled profile explicitly.

| Setting | Supported value |
| --- | --- |
| `BACKUP_ENABLED` | Boolean true/false; false by default. |
| `BACKUP_SCHEDULE_ENABLED` | False only until guarded scheduling is implemented. |
| `BACKUP_SOURCE_CONNECTION` | Explicitly the configured default connection: MySQL with the existing secure MySQL profile, or a canonical regular SQLite file in local/testing only. |
| `BACKUP_ROOT` | Existing canonical absolute directory on a POSIX host, owned by the CLI effective user, mode 0700. Outside the project, storage, public, database, and configured local source roots; no source overlap or untrusted writable ancestors. The command does not create this directory. |
| `BACKUP_ENCRYPTION_KEY` | A separately managed canonical base64-encoded 32-byte key, prefixed with `base64:`. Do not reuse a current or previous application encryption key. Keep the real value in the authorized secret mechanism, never source control. |
| `BACKUP_TIMEOUT_SECONDS` | Canonical integer 1–3600 (default 300). |
| `BACKUP_MAX_BYTES` | Canonical integer 1 MiB–100 GiB (default 100 MiB). |

A passing configuration check does not establish source connectivity, snapshot consistency, storage free space, archive integrity, key entropy or recoverability, actual tool support, mount/ACL isolation, or the ability to restore. Configuration caches hold resolved secret material; protect them accordingly. The execution stages must revalidate identities at the time of use, enforce resource limits, and protect staged output. Do not use real student records, production data, credentials or artifacts in tests or CI. The scope of the supported filesystem preflight is POSIX/Linux; local Windows development remains compatible with backups disabled.

See the [production deployment guide](production-deployment.md) for database, private file and operator responsibilities. RPO, RTO, key custody, actual backup schedules, retention, off-site storage and production restore decisions remain deployment-specific.


## Isolated SQLite snapshot capture (Phase 03A)

The internal `BackupSqliteCapture::withSnapshot` service requires the testing environment, an explicitly enabled and valid SQLite configuration, and a private pre-existing root. It creates an exclusive temporary stage and 0600 output, runs the native SQLite online backup API in a dedicated timed child process, validates relational integrity and source/output identities, and invokes a synchronous consumer. A snapshot includes committed WAL content rather than just copying the main database file. It enforces the expected byte budget before and after capture; this is not a filesystem quota or a hard bound on in-flight growth. The snapshot is plaintext only within the private synthetic fixture stage and is not published; the managed output is removed on success and failure. Unknown entries are preserved and reported as an unverified cleanup, not recursively deleted. No public or Artisan execution endpoint is introduced and no live database should be used.

This is a testing-only building block. MySQL consistent capture, cross-resource coordination, authenticated encryption, isolated restore verification and production execution remain subsequent work. Crash recovery, disk quotas and protection against untrusted concurrent filesystem mutation require further controls.
