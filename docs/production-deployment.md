# Production deployment readiness

This guide accompanies Issue #81. It describes the repository's supported release profile and the checks that must be performed before a deployment is approved. It is not a record of an actual production installation or a security certification. Use synthetic data in CI and staging until the deployment has been explicitly authorized.

## 1. Supported runtime and infrastructure

- PHP and extensions must satisfy the committed Composer lockfile; use `composer check-platform-reqs` on the actual web/CLI runtime. The automated Laravel/MySQL/worker workflows use PHP 8.4. The worker requires PCNTL timeout signal support (a Linux/Unix CLI runtime).
- Use the committed Composer and npm lockfiles. Build Vite assets with development build dependencies available on the build host, then ship the generated release artifacts.
- Serve only the application's `public/` directory. Never expose `.env`, source, `vendor/`, `bootstrap/cache/`, `storage/` or logs through the web server.
- Use an HTTPS origin with verified certificates. Configure the edge to discard client-supplied forwarding headers and supply the actual forwarded protocol; only explicitly configured proxy addresses or non-blanket CIDR ranges are trusted.
- Use a supported MySQL database, InnoDB, strict SQL behavior, utf8mb4, a dedicated application schema and a non-administrative account. Grant only the privileges required by the service; use a controlled migration account if schema changes require additional privileges.
- Keep database sessions, database cache/locks, the authentication rate limiter and database queues shared across application instances. All instances of one deployment use the same cache namespace; separate deployments require distinct namespaces.
- Provide a protected local private storage filesystem shared consistently by the web processes and export workers. Verify ownership, permissions, capacity, backup coverage, and availability in the target topology. Local storage is not automatically shared across multiple machines.

PHP extensions, the actual network route to MySQL, database grants, TLS termination, certificate renewal, process limits, filesystem permissions, shared storage topology, and server access rules require operational verification. The application's preflight does not probe live services.

## 2. Environment and secrets

Start with [the production environment template](../.env.production.example), not the development example. Supply the deployed configuration through the authorized deployment mechanism. Never commit real credentials or the resulting cached configuration, print secret values in CI, or send them to diagnostic tooling.

| Area | Production expectation |
| --- | --- |
| Application | `APP_ENV=production`, `APP_DEBUG=false`, HTTPS `APP_URL`; valid cipher-compatible `APP_KEY`. Preserve the key across releases. |
| Transport | Explicit `SECURITY_TRUSTED_PROXIES` and `SECURITY_TRUSTED_HOSTS`; only enable HSTS after HTTPS is verified. |
| Session | Database driver, encrypted payload, Secure and HttpOnly cookie, host-only domain, lax/strict SameSite, 1–120 minute idle lifetime. |
| Database | MySQL, individually configured host/port/name/account/password, no unvalidated connection URL or read/write overrides. For remote MySQL, configure a readable absolute CA path and explicit server certificate verification. |
| Cache | Database store and limiter, unique 3–64-character lowercase deployment prefix ending in a separator; do not enable cached object deserialization. |
| Queues | Database queue, 90–900 second reservation lease, dispatch after commit, UUID database failed jobs, migrated queue/batch tables. |
| Filesystem | Verified local private disks, dedicated roots, private visibility, no generic signed file serving or public URLs; only the approved public storage link. |
| Mail | Use the default array mailer until an authorized real transport is configured and tested. |
| Logging | Use approved Laravel-managed channels and restricted log storage, with separate emergency diagnostics. |

Create an application key only for a new installation. Preserve the active key and authorized previous keys in controlled secret storage; rotation may affect encrypted sessions and existing encrypted data. Review the application cipher, rotation plan and recoverability before any key change. Do not regenerate the key as part of every deployment.

HSTS has persistent browser effects. Roll out a suitable max age only after TLS works, and enable subdomains only after every affected hostname is ready. An explicit zero max age clears a policy; merely disabling the header does not clear browser state.

## 3. Stage and verify the release

For the automated workflow, see [Production Deployment Automation and Infrastructure Management](deployment-automation.md). The automated path uses separate releases, protected shared storage, release-specific caches and an atomic code pointer. The manual sequence below remains useful for reference and debugging.

Execute the following only in the intended new release environment with authorized configuration and operator access. They are a guide, not commands that CI or this project runs on a production host.

1. Check out the reviewed commit/tag and confirm lockfile integrity.
2. Install dependencies and build assets in the release/build workspace:

   ```bash
   composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
   composer check-platform-reqs --no-dev
   npm ci
   npm run build
   ```

3. Supply the production configuration and run an initial configuration-only check:

   ```bash
   php artisan security:check-production --require-production --no-interaction
   ```

   Use a fresh release/cache directory. Do not copy stale configuration caches from another environment. Configuration caches contain resolved secrets; protect them like the environment file.

4. Verify the migration plan against an isolated database and take a recoverable backup before running authorized schema changes on the target. Review `php artisan migrate:status` and any pending migrations. When the operator explicitly approves the migration, run `php artisan migrate --force --no-interaction` against the verified target using an appropriate account. Never use `migrate:fresh`, `db:wipe`, destructive seeders, or test commands on production data.

5. Build release-specific caches and verify the prepared artifacts:

   ```bash
   php artisan config:cache --no-interaction
   php artisan route:cache --no-interaction
   php artisan event:cache --no-interaction
   php artisan view:cache --no-interaction
   php artisan security:verify-deployment --no-interaction
   ```

6. A zero exit status is necessary but not sufficient to release. Verify the deployed web user can read artifacts and private roots, confirm the public document root, test the actual HTTPS origin and authorized health endpoint, and smoke-test authentication, CSRF, API responses, document authorization and report exports using an authorized synthetic account.

### Preflight commands

| Command | Scope |
| --- | --- |
| `security:check-production --require-production` | Inspect resolved environment and security settings; report fixed setting labels and remediation. Does not open external service connections. |
| `security:verify-deployment` | Require production configuration, readable nonempty config/route/event cache artifacts, no Vite hot file, a bounded valid production manifest with both application entrypoints, and in-build referenced assets. Fail nonproduction rather than silently skipping. |

Both commands are read-only. Neither regenerates caches, runs migrations, starts workers, or prints raw configuration, filesystem paths, malformed manifest contents, or exception details. They return fixed diagnostic labels and a nonzero exit status when checks fail.

The release checker validates artifact presence, shape, and local containment. It does **not** cryptographically attest file integrity, prove that a cache matches a source revision, or certify the runtime web server. Build caches afresh for the release and verify them using the actual deployment identity. Blade compilation, migration execution, and the worker/scheduler integration are covered separately by isolated CI checks.

## 4. Worker and scheduler operations

Run supervised workers with the approved production settings. Use one worker group per queue, for example:

```bash
php artisan queue:work database --queue=default --timeout=60 --tries=1 --no-interaction
php artisan queue:work database --queue=report-exports --timeout=60 --tries=1 --no-interaction
```

The guarded worker checks the verified database/cache/queue profile, queue name, timeout, tries and PCNTL availability before resolving worker dependencies. Do not use production `--once` or JSON output. For a bounded run after authorization use the daemon-capable `--max-jobs=1 --stop-when-empty` options. Configure supervision, graceful process termination, resource limits and restart policy on the target host. Restart workers through the supervisor or Laravel's designed graceful restart mechanism after a compatible release.

Schedule `php artisan schedule:run` once per minute under the deployment scheduler. The production scheduler uses the shared database cache for one-server execution and overlap locks. Maintenance includes:

- Daily Sanctum pruning of tokens expired for more than 24 hours.
- Production report export cleanup every five minutes.
- Production pending report redispatch on its staggered five-minute schedule.

Check scheduler exit codes, missed schedules, stale locks, job/failed-job backlogs, export generation time, disk capacity and recovery results. Review replay/retry behavior before replaying failed jobs; never edit queue payloads or delete locks blindly. Report cleanup and redispatch support operator-visible commands with guarded configuration; review dry-run output before authorized changes.

For opt-in operational health polling, safe alerts, worker and scheduler freshness, and protected snapshots, see [Application Monitoring and Operational Reliability](operational-monitoring.md). Configure external polling separately from the scheduler so a missed scheduler invocation can be detected.

## 5. Private storage, backups and restore

- Keep student documents and report exports in dedicated private local roots under `storage/app/private`. Use only authorized application routes for downloads. Do not link these roots to `public/`.
- The permitted public storage link, if needed, points to the public disk only. Keep public trees free of unapproved symlinks, hardlinks and special files. Restrict mutation to the deployment/service account.
- Verify that the worker and web process see the same private files. Monitor free space and failures; a committed database row and its corresponding file must be recoverable together.
- Back up the database, student document files, required report storage, configuration/secret references and encryption key material according to an approved retention policy. Protect and encrypt backups, limit access, and store them separately from the live host. Never publish backups or test against real student data.
- Use a consistent snapshot or coordinated quiescence when necessary; verify restore of related database records and files into an isolated environment. Test authentication, document access, historical academic relations and export recovery after restore.
- Backup frequency, retention, recovery-point and recovery-time objectives, and restore authorization are deployment-owner decisions. This repository does not configure or certify a backup service.

## 6. Operational diagnostics and monitoring

Production exception handling returns confidential error representations with existing status and security-header behavior, even when debug is accidentally enabled; the configuration preflight still rejects enabled debug. Managed exception reporting bypasses custom exception reporters/context in production and emits bounded diagnostic categories and severity. Managed operational logging sanitizes messages and context before events and adds a final Monolog record privacy boundary.

Recursive writes, listener failures, primary transport failures and emergency transport failures are isolated from the application outcome. The emergency file defaults to `storage/logs/emergency.log`, is separate from the primary application log and is created with restricted permissions where supported. A fixed last-resort diagnostic is used when the emergency sink fails. Monitor both sinks, protect them from web access, and configure log rotation, quotas, retention, and authorized operational access.

Do not treat sanitized diagnostics as a full observability platform. Direct third-party I/O, independent loggers, process stderr, infrastructure logs, underlying transports/formatters, remote log collectors and operating-system diagnostics can bypass the managed boundary and require separate privacy controls. Audit records are a distinct privacy-minimized business history; do not use them as a replacement for infrastructure monitoring.

## 7. Release decision and rollback

Before activation:

- Confirm the release commit and all required CI checks.
- Confirm expected deployment identity, environment, secrets, TLS, web root, database, cache and storage prerequisites.
- Validate recoverability and backups; use an isolated migration rehearsal.
- Stop or gracefully drain affected workers when needed; coordinate scheduler and compatible database schema transitions.
- Verify the prepared release and perform authorized smoke tests before accepting traffic.

If verification fails, do not activate the release. Keep the previous known-good release available. If reverting after activation, restore the prior application release and its compatible cached configuration/artifacts and restart workers under supervision. Review schema and data compatibility before reverting application code: a rollback is not automatically the inverse of a data migration. If a migration is incompatible, follow the approved recovery or forward-fix plan with verified backups; do not blindly run migration rollback commands.

## 8. Engineering evidence

The CI workflow uses synthetic credentials and isolated configuration-cache files. It checks production configuration and runtime boundaries, builds production assets, verifies release caches and the Vite manifest, compiles Blade views, and applies migrations to a disposable SQLite database. Dedicated MySQL and Linux report-export integration workflows run separately for pull requests. Release automation also migrates an isolated MySQL service and exercises the prepared production package, including authentication, student registration, API token revocation and audit persistence. Use the [Release Readiness and Acceptance](release-readiness.md) checklist for the final target decision.

The latest measured test totals and CI links are recorded in the repository's security documentation and pull request. CI does not establish production infrastructure compatibility, real workload capacity, formal compliance, or live deployment completion.
