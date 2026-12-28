# Database backup and disaster recovery

Issue #83 develops an opt-in, CLI-oriented backup and isolated recovery architecture. This document records the configuration preflight introduced in Phase 02. Phase 03 adds isolated SQLite and MySQL snapshot primitives. Phases 04–09 add a protected synthetic SQLite recovery-set drill, isolated MySQL restore verification, fixture retention and interrupted-stage cleanup, and bounded confidential diagnostics. **No production backup generation, production archive publication, production restoration, or live scheduling is enabled.**

## Configuration preflight

Both environment examples default to disabled backup and scheduling. Leave them disabled until an authorized operator has verified the intended deployment profile. The command `php artisan backup:check` is read-only; use the `--require-enabled` option to reject a disabled profile explicitly.

| Setting | Supported value |
| --- | --- |
| `BACKUP_ENABLED` | Boolean true/false; false by default. |
| `BACKUP_SCHEDULE_ENABLED` | False only; live scheduling is deliberately not registered. |
| `BACKUP_FIXTURE_SCHEDULE_ENABLED` | False by default; explicit boolean true only in the testing environment to simulate a scheduler tick. |
| `BACKUP_SOURCE_CONNECTION` | Explicitly the configured default connection: MySQL with the existing secure MySQL profile, or a canonical regular SQLite file in local/testing only. |
| `BACKUP_ROOT` | Existing canonical absolute directory on a POSIX host, owned by the CLI effective user, mode 0700. Outside the project, storage, public, database, and configured local source roots; no source overlap or untrusted writable ancestors. The command does not create this directory. |
| `BACKUP_ENCRYPTION_KEY` | A separately managed canonical base64-encoded 32-byte key, prefixed with `base64:`. Do not reuse a current or previous application encryption key. Keep the real value in the authorized secret mechanism, never source control. |
| `BACKUP_TIMEOUT_SECONDS` | Canonical integer 1–3600 (default 300). |
| `BACKUP_MAX_BYTES` | Canonical integer 1 MiB–100 GiB (default 100 MiB). |

A passing configuration check does not establish source connectivity, snapshot consistency, storage free space, archive integrity, key entropy or recoverability, actual tool support, mount/ACL isolation, or the ability to restore. Configuration caches hold resolved secret material; protect them accordingly. The execution stages must revalidate identities at the time of use, enforce resource limits, and protect staged output. Do not use real student records, production data, credentials or artifacts in tests or CI. The scope of the supported filesystem preflight is POSIX/Linux; local Windows development remains compatible with backups disabled.

See the [production deployment guide](production-deployment.md) for database, private file and operator responsibilities. RPO, RTO, key custody, actual backup schedules, retention, off-site storage and production restore decisions remain deployment-specific.


## Isolated SQLite snapshot capture (Phase 03A)

The internal `BackupSqliteCapture::withSnapshot` service requires the testing environment, an explicitly enabled and valid SQLite configuration, and a private pre-existing root. It creates an exclusive temporary stage and 0600 output, runs the native SQLite online backup API in a dedicated timed child process, validates relational integrity and source/output identities, and invokes a synchronous consumer. A snapshot includes committed WAL content rather than just copying the main database file. It enforces the expected byte budget before and after capture; this is not a filesystem quota or a hard bound on in-flight growth. The snapshot is plaintext only within the private synthetic fixture stage and is not published; the managed output is removed on success and failure. Unknown entries are preserved and reported as an unverified cleanup, not recursively deleted. No public or Artisan execution endpoint is introduced and no live database should be used.

This is a testing-only building block. The SQLite recovery drill below coordinates its dedicated synthetic fixture and verifies protected recovery sets. Production cross-resource coordination and execution remain outside this issue. Crash recovery, disk quotas and protection against untrusted concurrent filesystem mutation require further controls.


## Isolated MySQL logical capture (Phase 03B)

The internal `BackupMysqlCapture::withSnapshot` service is restricted to the testing environment, explicit CI fixture opt-in, the disposable loopback MySQL schema and fixture account, and a valid enabled backup profile. A fixed MySQL 8.0 client captures InnoDB base tables with a single transaction; unsupported table engines, views and visible triggers, routines or events are rejected. The fixture assumes no concurrent schema changes or other uncoordinated administrative writes. The approved client uses a private option file for synthetic credentials, a separate home and login-file path, and a stripped child environment. Passwords are not command-line arguments. The private options file is removed before the synchronous consumer is invoked. The child has a timeout, and streamed stdout is bounded before each write; stderr is not exposed. Fixed failure-stage labels provide diagnostics without retaining source exceptions.

The private temporary SQL file is never published and is removed on success and failure; the service does not execute a restore. The dedicated MySQL integration workflow verifies the primitive against a disposable schema with synthetic committed records, foreign keys and binary content. It does not certify production tool capabilities, parallel DDL handling, database and document consistency, production TLS, an end-to-end recovery set or recoverability. The child-process deadline does not cover all connection/preflight work; an operation-wide deadline and deployment-specific resource isolation are future work. Only the isolated loopback fixture uses a non-TLS client connection. Do not use this service to capture real data or configure it against a live server.


## Protected synthetic recovery set (Phases 04–06)

The internal `BackupRecoveryDrill` and testing-only `backup:drill` CLI use a dedicated POSIX fixture directory named `sms-recovery-fixture-<32 lowercase hex characters>` directly under the system temporary directory. It must be owned by the effective CLI user with mode 0700, as must its pre-existing `backups` and `documents` subdirectories. Its `source.sqlite` must be a regular owner-only 0600 file, explicitly configured as the SQLite default. The private `student_documents` local disk must point to the fixture's documents directory, and the backup root must point to its backups directory. All baseline backup preflight checks still apply. The application must be in the testing environment, CLI SAPI, opt-in backup enabled, scheduling disabled, with a separately configured 32-byte key. Do not point this fixture at any real data.

The synthetic DB uses a reserved SQLite write transaction while the native snapshot is taken and its document inventory captured. Only documents linked by the captured `student_documents` inventory are included; the application path policy, owner-only canonical directories/files, link count, declared size, unique path, file identity and SHA-256 checks are enforced. Unreferenced files, derived report exports, external roots and unsafe paths are excluded. The source inventory is compared again before publication. This assumes an exclusively controlled fixture with no external filesystem writer; the SQLite transaction prevents database writers, not arbitrary operating-system writes. It is not a production consistency guarantee.

The version-1 `SMSBACKUP` format stores the database and documents in one uncompressed, length-framed Sodium XChaCha20-Poly1305 secretstream, with a protected JSON manifest, authenticated version marker, random set identity, per-entry byte counts and SHA-256 digests, final authentication tag and strict EOF. The manifest and payload are authenticated together, not merely checksummed. The entire plaintext payload is bounded by the configured maximum, with at most 128 documents (at most 5 MiB each), 64 KiB frames/manifest, and no archive-supplied extraction paths. The owner-only stage is created exclusively, output is flushed and fsynced, read back and authenticated before atomic rename to a managed `.smsbackup` filename. This is not a guarantee of directory-entry durability across power loss or of distributed/object-store atomicity. No compression or external archive tools are required.

Verification decrypts exclusively into fresh 0700 fixture staging with fixed owner-only filenames, checks lengths, checksums, tags, final marker, set identity, SQLite integrity, foreign keys and captured document inventory before passing bytes to a synchronous consumer. It does not restore into the source database, arbitrary operator paths or the running app. The synthetic test schema demonstrates historical enrollment relationships; it is not a complete production migration or activation test. No restored sessions, queues or exports are activated. The separate MySQL CI drill imports a trusted live-captured synthetic dump only into a fresh dedicated target schema using a separate target-only fixture account; it verifies binary data, parent-child references, foreign-key enforcement and source isolation. It does not offer a general MySQL archive restore CLI or production MySQL/database-document coordination.

## Explicit CLI and lifecycle (Phases 07–09)

Tests construct and remove the fixture automatically. For a separately prepared authorized synthetic fixture meeting the conditions above, the CLI supports:

| Action | Example (replace FIXTURE and ID only with disposable fixture values) |
| --- | --- |
| Create | `php artisan backup:drill FIXTURE create` |
| Simulated scheduler tick | `php artisan backup:drill FIXTURE scheduled-create` (separate fixture opt-in) |
| Verify to disposable stage | `php artisan backup:drill FIXTURE verify --id=ID` |
| Retention preview | `php artisan backup:drill FIXTURE preview --keep=2` |
| Confirm retention | `php artisan backup:drill FIXTURE prune --keep=2 --confirm=ID` (repeat confirm in preview order) |
| Interrupted-stage preview | `php artisan backup:drill FIXTURE interrupted-preview` |
| Confirm interrupted cleanup | `php artisan backup:drill FIXTURE interrupted-cleanup --confirm=STAGE` |

A nonblocking owner-only local POSIX flock serializes these fixture operations. The manually invoked simulated scheduler tick requires an additional fixture-only opt-in and verifies existing sets before skipping a recent good set (one-hour fixture interval) or creating a new one under the same lock. This is an exercise of the due/duplicate-prevention contract, not a deployment schedule. It is not a distributed scheduler or a lease across hosts. Retention authenticates and verifies every managed candidate before presenting a preview, keeps at least one verified set, caps enumeration and sets (32), requires exact current preview confirmation and never targets foreign filenames. It orders by filesystem mtime with a deterministic set-ID tie-breaker; real retention policy, trusted timestamping and off-site durability need deployment review. A failed delete can leave a partial retention operation, but the kept sets are never selected. Interrupted drill stages are explicitly previewed and removed only if their names and flat contents match the managed schema, with no recursive deletion. Unknown or linked entries fail closed. The primitive capture stages have independent lifetimes; inspect any stranded capture stage offline after proving no capture process is active. Do not automate removal of unknown data.

Failures are confidential and bounded: operation names are fixed labels, no paths, credentials, student data, exception chains, raw process output or artifact metadata are logged; logging failure cannot change the recovery result. Temporary plaintext is owner-only and normally removed even on consumer failure; an interrupted process may leave private plaintext until explicit cleanup. Filesystem unlink is not secure erasure. Deadline checks bound cooperative work and the capture child has a timeout; synchronous callbacks, filesystem stalls, SQLite integrity checks and process cleanup are not hard real-time guarantees. Use isolated storage quotas, trusted mounts, OS-level process controls and an authorized operator. There are no public backup routes, downloads or scheduler registrations.

## Deployment owner recovery readiness checklist

- Confirm RPO/RTO targets from business requirements; test against realistic volumes and measure full restore duration before any production claim.
- Design an authenticated, least-privilege production MySQL capture and coordinated write-quiescence/snapshot boundary across database and document storage; verify remote TLS and tool versions.
- Keep independent encrypted off-site copies under separately controlled access and tested recovery procedures. Maintain documented key custody, separation from APP_KEY, key versioning/rotation and recovery escrow; loss of the dedicated key makes encrypted sets unrecoverable.
- Verify actual deployment filesystem, quotas, mounts, access controls, disk capacity, scheduling/shared leases, retention and monitoring. A passing isolated drill does not authorize live scheduling.
- Restore to a separate verified target, reconcile database relationships and document inventory, disable old sessions/tokens, queues and derived exports, check authorization and data integrity, and obtain operator approval before activation. Never overwrite the sole source or only good recovery set.
- If restore verification fails, preserve the source and verified artifacts, stop activation, inspect fixed diagnostic status and recover using a known-good validated set. Do not delete the last known-good set or expose raw logs.


## Measured verification checkpoint

**Verified recovery checkpoint:** [Laravel CI #263](https://github.com/sasirubandara/student-management-system/actions/runs/52305552601) passed **4,581 tests, 26,157 assertions, zero failures (97.07 seconds)**. [Backup MySQL Integration #8](https://github.com/sasirubandara/student-management-system/actions/runs/52305552576) passed all **22 fixture checks**, including isolated capture and restore. These are synthetic test results, not production recovery performance or an RPO/RTO guarantee.
