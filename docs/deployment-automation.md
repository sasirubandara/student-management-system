# Production Deployment Automation and Infrastructure Management

## Scope

The release workflow builds a versioned artifact from reviewed Git source, installs production Composer dependencies, builds Vite assets from the lockfiles, validates the release lifecycle in a synthetic environment, and publishes checksummed artifacts for successful builds of main. It has no deployment credentials and never connects to or deploys to a production server. The infrastructure templates are intended for an operator-managed Linux host (PHP 8.4 or compatible, Node 24 on the build host, Python 3.11+, Composer 2, GNU utilities, nginx, PHP-FPM, systemd and MySQL). They are starting configurations, not provisioned infrastructure or capacity recommendations.

## Release artifact

GitHub Actions **Release Automation** publishes a compressed archive and SHA-256 value for main, retained for 14 days. Pull requests rehearse the same build and activation using synthetic configuration, but do not publish release artifacts. Select a successful reviewed main commit with all relevant checks. Download the matching artifact from the authenticated Actions run and verify the expected digest independently against the trusted run output. SHA-256 detects corruption or mismatch; it is not a digital signature, and an attacker able to replace both archive and digest is not prevented. For longer retention, archive verified release artifacts in the operator's approved release store.

To rebuild independently from a clean reviewed checkout, create an output directory and run:

~~~bash
mkdir -m 700 /path/to/release-output
bash scripts/deploy/build-release.sh /path/to/release-output
~~~

The build exports tracked runtime source, uses the committed dependency lockfiles, includes the production vendor tree and generated frontend assets, and excludes local environment files, runtime storage, generated configuration caches, dev dependencies, test fixtures, Git metadata and Node modules. Composer executable proxies are not packaged; platform verification on the target uses the installed Composer executable. The artifact is repeatably built; byte-identical dependency and frontend builds across different toolchains are not guaranteed.

## Target directory and identities

Use a dedicated non-root application/deployment identity (example: sms) and a dedicated web read-only group (example: sms-web). The application identity owns the release and shared directories, PHP-FPM pool and worker services. Only the web server needs group read/traverse permissions to the deployment root, releases directory and public trees. Do not grant the nginx identity access to shared storage or code, and do not use a privileged or general-purpose account to execute artifact content. The example is a single-host model with a trusted application/deployment identity: it does not isolate a compromised PHP process from releases owned by that same identity. For stronger process isolation, design and validate separate deployment/runtime identities and permissions.

Illustrative one-time directory provisioning by the authorized infrastructure administrator, after creating the dedicated identity/group:

~~~bash
sudo install -d -o sms -g sms-web -m 2750 /srv/student-management
sudo install -d -o sms -g sms-web -m 2750 /srv/student-management/releases
sudo install -d -o sms -g sms-web -m 0700 /srv/student-management/shared
sudo -u sms mkdir -m 700 /srv/student-management/shared/storage
sudo -u sms bash -c 'umask 077; mkdir -p /srv/student-management/shared/storage/{app/private,app/public,logs,framework/cache,framework/sessions,framework/views}'
~~~

All directories must be real, owned by the deployment identity and not group- or world-writable. Configure the nginx worker to be able to traverse the web group paths; verify the inherited group on the releases directory and all public files. Keep shared storage and the environment file owner-only. Place the actual production environment at shared/.env with mode 0600 through the trusted secret delivery procedure. Start from the production environment template; maintain the same APP_KEY and shared cache namespace for compatible releases. Do not commit or upload the environment file or caches.

The deployment tool uses Laravel's LARAVEL_STORAGE_PATH before bootstrap, so the stable storage directory is a real directory (not a symlink through the application's private roots). PHP-FPM and all systemd services must receive the same value. Blade views are compiled into each release's storage/framework/views, and config, routes, events and package caches remain release-local. The tool does not create a public storage link or expose shared private data.

## Deployment lifecycle

Use the deployment script from the reviewed source revision independently of the current application directory. Execute as the dedicated non-root application identity after the operator confirms target and artifact provenance. Replace RELEASE and SHA256 with the full reviewed Git commit and trusted artifact digest.

~~~bash
ROOT=/srv/student-management
RELEASE=REVIEWED_40_CHARACTER_COMMIT
SHA256=TRUSTED_64_CHARACTER_DIGEST
ARTIFACT=/protected/download/student-management-$RELEASE.tar.gz

python3 scripts/deploy/release.py stage "$ROOT" "$RELEASE" "$ARTIFACT" "$SHA256"
python3 scripts/deploy/release.py prepare "$ROOT" "$RELEASE"
~~~

Staging verifies the checksum of a private copy, validates the artifact identity and runtime contents, rejects traversal, duplicate entries, symlinks, hardlinks and unsupported archive types, and extracts to a private staging directory with bounded file count and size. It then moves the fully extracted directory into releases/<commit> without overwriting an existing release. A nonblocking host-local lock serializes release operations. Only public files receive web-group access; all other release content remains private to the owner.

Preparation targets only an inactive release. It copies the owner-only shared .env, clears only that release's generated PHP caches, verifies platform requirements and production configuration, rebuilds configuration, route, event and view caches, and verifies production deployment artifacts. No shared application cache is flushed, no key is generated, and no migration, seed or backup is run implicitly. Command output is reduced to fixed diagnostic labels; if a check fails, inspect it separately under the authorized deployment identity with protected logs. The prepared marker fingerprints the environment and PHP caches. Changed caches or a changed shared environment reject activation until the inactive release is prepared again.

Before accessing the target database, rehearse migrations in isolation and confirm recoverability. Drain traffic/queue workers and suspend the scheduler if required; validate the pending migration plan and schema compatibility with the current and next versions. The tool does not itself stop services or attest backup validity. If the application's deployment credentials are authorized for the planned migration, an operator may explicitly run:

~~~bash
python3 scripts/deploy/release.py migrate "$ROOT" "$RELEASE" \
  --confirm "$RELEASE" --backup-verified --maintenance-confirmed
~~~

This runs only the guarded Laravel migrate --force command on the prepared release. It never executes destructive reset or rollback commands. The flags are operator attestations, not independent proof of backup or maintenance. If migrations require a separate privileged account, use the approved migration-account procedure instead; do not grant permanent DDL permissions to the application solely to use this helper. A failed migration can leave partially applied schema changes: stop and review recovery/forward-fix options; the code pointer has not been changed.

When the intended target schema and application versions are compatible and the operational approval is complete:

~~~bash
python3 scripts/deploy/release.py activate "$ROOT" "$RELEASE" \
  --confirm "$RELEASE" --schema-compatible
~~~

Activation verifies the prepared marker and production artifacts again, then atomically replaces a relative current symlink on the same filesystem. Existing releases remain intact. Restart or gracefully reload the PHP-FPM service to remove stale realpath/opcache state; restart both supervised queue workers and resume the scheduler after confirming release compatibility. Check the actual HTTPS origin, /up, protected health status (if enabled), login, and authorized business operations with an approved synthetic account. The symlink change alone does not guarantee uninterrupted requests or restart existing processes.

## Code-only rollback

Prior releases are retained; the script never prunes releases or restores data. Explicitly select the prior reviewed release ID. If the shared configuration changed, prepare the inactive prior release again using the current compatible configuration. Verify the old code is compatible with the current database schema, worker payloads and persistent data, then use the same activation command with that ID and restart/reload services. Do not use code rollback to reverse schema migrations or restore backups; follow the documented disaster recovery procedures when data/schema recovery is required. Keep enough storage for retained releases, caches and artifacts and perform retention separately after approval.

## Infrastructure templates

The deploy directory contains example nginx TLS routing and a dedicated PHP-FPM pool, plus systemd units for:

- student-management-worker@default and student-management-worker@report-exports — isolated supervised queue groups, using the approved worker timeout and retry profile.
- student-management-scheduler.timer — minute-by-minute scheduled task execution.
- student-management-monitor.timer — independent health polling, only enable after enabling application monitoring.

Review and adapt paths, identities, service names, port/socket permissions, PHP extensions, Chromium runtime, TLS certificates, resource limits, MySQL access, external monitoring and persistent storage to the target. Install only after review by the infrastructure administrator. Validate nginx and PHP-FPM configurations with their native validation commands and validate units with systemd-analyze verify on the target. Use proper service stop/drain/restart procedures. The systemd sandbox permits writing only shared storage and release-specific compiled views for those CLI services; validate the actual Chromium/rendering workload and sandbox compatibility. The nginx template assumes direct HTTPS termination, denies dotfiles and arbitrary PHP execution, and intentionally does not expose /storage. Configure trusted forwarding headers only if a real proxy is used.

After activation and process reload, configure supervised workers and timers under the approved service management procedure. Independently verify health poll results and alerts, backup verification, logs and quotas. Service provisioning, package installation, certificate renewal, firewall configuration, secret delivery and external backup/alerting are operator-controlled; CI does not provision or mutate a server.

## Verification

The dedicated Release Automation workflow runs Python deployment lifecycle guard tests (including malicious archives, checksum mismatch, stale preparation, lock contention, failure preservation and code-only rollback). It then builds the real locked production release, stages it under a disposable directory, creates real Laravel caches using synthetic configuration, verifies the prepared artifacts and activates the temporary pointer. It then uses a disposable MySQL 8.0 CI service to run the explicit migration lifecycle, verifies complete migrations and InnoDB, rejects tampered prepared caches, activates and exercises the packaged HTTP application using synthetic users and loopback-only HTTPS-edge simulation. No real production database is contacted. See [Release Readiness and Acceptance](release-readiness.md) for scope and acceptance evidence. Infrastructure configuration syntax/permissions and live service compatibility must be verified on the eventual host; synthetic CI is not a live deployment, zero-downtime guarantee, or production certification.

## Stable release distribution

The published stable release includes the checksummed runtime archive built by the successful main-branch Release Automation workflow for the tagged commit. Follow [Release Distribution](release-distribution.md) to obtain and verify the archive and match its full commit identity. Do not substitute a GitHub-generated source archive for the prepared runtime package. Versioned packages include `VERSION` and `CHANGELOG.md`; deployment identity and integrity continue to use the full Git commit and SHA-256 digest. Earlier unversioned reviewed packages remain compatible with the deployment lifecycle.
