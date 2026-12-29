# Final User Acceptance Testing and Release Readiness

This project is prepared incrementally for its first stable release. Automated acceptance and isolated deployment rehearsal are required engineering evidence, not substitutes for stakeholder acceptance or validation on the actual production infrastructure.

## Automated acceptance

The browser workflow exercises isolated Chromium, Firefox and WebKit sessions using synthetic data. The release workflow builds the locked no-development-dependency application artifact, verifies its checksum and stages and prepares it in a disposable deployment root. It provisions an isolated MySQL 8.0 service and verifies the cached production profile and empty fixture database before making changes. The test harness refuses non-CI execution and unexpected release paths, database identities or resolved connection settings.

The release rehearsal explicitly migrates the isolated database, confirms every migration is applied and checks that its tables use InnoDB. It creates only synthetic administrator and staff accounts with a randomly generated password. It rejects activation after alteration of the prepared configuration cache, restores the original verified cache, then activates the package. Acceptance requests use the staged package, not the source checkout. Requests run through the actual HTTP middleware and controllers via a loopback-only PHP server with synthetic trusted HTTPS-proxy metadata. The harness deliberately relays secure cookies inside that controlled simulation and checks secure HTTP-only host-only session cookies; it is not a TLS server test. No real account, DNS name, student data or production credentials are used, and raw credentials, tokens, response bodies and diagnostic contents are never published.

| Acceptance area | Automated evidence | Target validation |
| --- | --- | --- |
| Authentication and permissions | Guest redirect, CSRF rejection, administrator and staff login, staff access denial, logout and revoked API credentials | Approved test accounts, browser session and actual HTTPS edge |
| Student lifecycle | Packaged registration, duplicate rejection, persisted student and audit entry; browser registration, search, update, archive and restore | Representative records and operator acceptance |
| Academic administration | Browser attendance marking, examination creation and passing/failing result persistence; feature and MySQL concurrency regression suites | Class schedules, enrollment, promotions and grade policy review |
| Reports and private data | Browser worker/export lifecycle, authenticated private download and expiry; Linux integration; minimized API student resource | Real worker supervision, authorized synthetic document and report checks |
| Data integrity and recovery | MySQL migrations, InnoDB, persisted audit and credential invariants, backup and restore integration, activation rejection on cache alteration | Coordinated backup/restore rehearsal, migration compatibility and rollback approval |
| Operational readiness | Health response and security headers from packaged production application, dependency audits, load and monitoring integrations | Certificates, DNS, reverse proxy, external monitoring, capacity and service configuration |

The release workflow will not upload a main-branch release artifact if the packaged rehearsal fails. The generated artifact and checksum are CI evidence, not a published stable release or cryptographic signature. The rehearsal does not execute the actual nginx, PHP-FPM, systemd, remote database TLS or production backup infrastructure.

## Release decision checklist

Record the release commit and artifact digest, CI run links, target environment, date, reviewer or responsible operator, and outcome for each applicable check in the approved private release record. Never include actual credentials, tokens, personal records, raw logs or configuration. Each check must be marked **passed**, **failed**, **not run**, or **not applicable with rationale**. Required checks with failed, missing or not-run evidence prevent production approval.

### Engineering and artifact gates

- [ ] All required pull request checks and post-merge main checks completed for the selected commit.
- [ ] Composer and both npm locked dependency audits reviewed; unresolved findings assessed and fixed or explicitly dispositioned.
- [ ] Checksummed artifact acquired from the successful release workflow for the exact commit and reverified before staging.
- [ ] Browser, database, export, backup, load, security and deployment results reviewed.
- [ ] Database migration and release compatibility, including previous application version and persistent queue payloads, reviewed.

### Stakeholder acceptance in a non-production environment

- [ ] Authorized administrator and staff representatives confirm principal workflows and role restrictions.
- [ ] Representative synthetic student, teacher, class, enrollment, promotion, timetable, attendance and examination workflows accepted.
- [ ] Academic reports, notifications, private files, accessibility, mobile layouts and user-facing errors reviewed.
- [ ] Defects recorded with severity and ownership; release-blocking defects corrected and retested.
- [ ] Authorized reviewer records the acceptance decision against the exact release candidate.

### Target deployment readiness and authorized smoke testing

- [ ] Confirm host and deployment identity, actual DNS and TLS, trusted proxy boundary, public root and filesystem permissions.
- [ ] Confirm real environment secrets, MySQL connection and least privilege, shared cache/queue/session behavior and private storage.
- [ ] Rehearse restore and verify recovery objectives; review migration plan, maintenance window and previous release compatibility.
- [ ] Run read-only production configuration and artifact verification before approved activation.
- [ ] After activation, reload PHP-FPM and supervised workers, verify scheduler and independent health polling, and confirm log/alert delivery.
- [ ] Verify actual HTTPS health, authentication, role restrictions and authorized synthetic business actions; ensure synthetic data is removed using an approved cleanup procedure.
- [ ] Record evidence, residual risks and final go/no-go decision. Do not claim approval if target access or required sign-off is unavailable.

## Failure and recovery

A failing acceptance or release check must block promotion. Preserve the previous known-good release and verified recovery options. Do not bypass a failed migration or use destructive reset, seeding or test harnesses on production data. If activation fails, investigate in protected diagnostics and re-prepare the reviewed artifact. For post-activation defects, coordinate maintenance and decide between a schema-compatible code rollback, forward fix or authorized data recovery. Rollback does not undo database mutations automatically.

See [Production Deployment Readiness](production-deployment.md), [Deployment Automation](deployment-automation.md), [Backup and Recovery](backup-recovery.md), [Browser Testing and Accessibility](browser-testing-accessibility.md), [Load Testing](load-testing.md) and [Security](security.md) for detailed procedures and limitations.

The [stable release publication procedure](release-distribution.md) verifies the reviewed release commit and artifact before publishing a version tag. A software distribution is distinct from production authorization: the repository does not provision a production environment or grant stakeholder approval.
