# MySQL Scheduling Integration Tests

## Overview

The MySQL integration suite exercises concurrent scheduling, academic calendar changes the ordering of API token issuance and password changes, and enrollment and promotion integrity. The GitHub Actions workflow retains its original name, **MySQL Scheduling Integration**.

The suite converts previously performed manual concurrency experiments into repeatable automated regression tests executed through GitHub Actions.

These tests complement the existing SQLite-based unit and feature test suite rather than replacing it.

## Objectives

- Verify scheduling behavior against MySQL 8.0 and InnoDB.
- Execute competing operations through independent PHP processes.
- Verify database row-lock contention and transaction coordination.
- Prevent conflicting timetable and examination schedules from being committed.
- Preserve existing records when conflicting rescheduling operations are rejected.
- Verify coordination between examination scheduling and academic term modifications.
- Assert committed database state and audit integrity.
- Provide reproducible regression coverage through continuous integration.

## Integration Environment

The dedicated GitHub Actions workflow uses the following environment:

| Component | Configuration |
|---|---|
| Operating system | Ubuntu 24.04 |
| PHP | 8.4 |
| Database server | MySQL 8.0 |
| Storage engine | InnoDB |
| Database name | `scheduling_integration_ci` |
| Database user | `scheduling_ci` |
| Application environment | `testing` |
| Cache store | Array |
| Session driver | Array |
| Queue connection | Synchronous |
| Mail transport | Array |

The MySQL service is isolated from development and production databases. Credentials defined in the workflow are synthetic and intended exclusively for the disposable CI environment.

## Test Architecture

The integration suite consists of PHP worker scripts, Bash orchestration scripts, an environment verification script, and a dedicated GitHub Actions workflow.

```text
.github/
└── workflows/
    └── mysql-scheduling-integration.yml

tests/
└── Integration/
    └── MySQL/
        ├── Fixtures/
        │   └── lock-worker.php
        ├── academic-integrity-concurrency.php
        ├── api-token-concurrency.php
        ├── examination-concurrency.php
        ├── timetable-concurrency.php
        ├── term-examination-coordination.php
        ├── verify-environment.php
        ├── run-lock-contention.sh
        ├── run-timetable-concurrency.sh
        ├── run-examination-concurrency.sh
        └── run-term-examination-coordination.sh
```

The PHP workers bootstrap Laravel and use the application services against the isolated MySQL database.

The Bash orchestration scripts coordinate independent processes using temporary checkpoint files, bounded waits, process identifiers, and cleanup handlers.

Examination scenarios exercise the scheduling service with transactional persistence and audit callbacks. These scenarios are service-level integration tests rather than complete HTTP request simulations.

## Environment Verification

The environment verification script performs checks before and after database migration.

Preflight verification checks:

- Linux execution environment.
- Explicit CI integration-test opt-in.
- Laravel testing environment.
- Expected MySQL connection configuration.
- Connected database identity.
- MySQL 8.0 server version.

Post-migration verification additionally checks the InnoDB storage engine for the required scheduling tables and the existence of the shared scheduling lock records.

Unexpected environments cause the integration test to fail instead of proceeding against an unapproved database.

## Verified Scenarios

### Independent MySQL Row-Lock Contention

Two independent PHP processes compete for the shared timetable lock.

The test verifies that:

- The processes use different MySQL connection identifiers.
- The contender cannot acquire the held lock.
- The contender successfully acquires the lock after its release.

This establishes that the integration environment supports actual MySQL row-lock contention between independent processes.

### Concurrent Timetable Creation: Shared Class

Two teachers attempt to create overlapping lessons for the same academic class and academic term.

The expected outcome is:

- Exactly one timetable entry is committed.
- The conflicting operation is rejected.
- The committed entry corresponds to the successful worker.
- Exactly one matching timetable creation audit event is recorded.

### Concurrent Timetable Creation: Shared Teacher

Two different academic classes attempt to schedule overlapping lessons involving the same teacher.

The expected outcome is:

- Exactly one timetable entry is committed.
- The conflicting operation is rejected.
- No additional successful creation audit is recorded.

Both timetable scenarios explicitly verify distinct MySQL connection identifiers for the lock holder and the two scheduling workers.

### Concurrent Examination Creation

Two independent workers attempt to create overlapping examinations for the same academic class using different teachers.

The expected outcome is:

- Exactly one examination is committed.
- The conflicting examination is rejected.
- The committed examination corresponds to the successful worker.
- Exactly one matching examination creation audit event is recorded.

### Concurrent Examination Rescheduling

Two existing examinations belonging to the same academic class are independently rescheduled into overlapping time ranges.

The expected outcome is:

- Exactly one rescheduling operation succeeds.
- The conflicting rescheduling operation is rejected.
- Both original examination records remain present.
- The rejected examination retains its original schedule.
- The successful examination contains the expected updated schedule.
- Exactly one matching examination update audit event is recorded.
- No unexpected examination creation audit is recorded.

### Academic Term and Examination Coordination

Two independent operations compete to:

1. Shorten an existing academic term.
2. Schedule an examination on a date that would fall outside the shortened term.

The test accepts either of the following valid serialized outcomes:

| Winning operation | Required outcome |
|---|---|
| Academic term update | The term is shortened and examination creation is rejected. |
| Examination creation | The examination is committed and the incompatible term update is rejected. |

The test verifies the resulting academic term boundaries, examination records, and corresponding audit events.

Both workers must use distinct MySQL connections. The test does not require a predetermined winning worker.

## Token issuance and password changes

The **Verify token lifecycle and audit concurrency** step runs four service-level scenarios in separate PHP processes. Each invocation of `tests/Integration/MySQL/api-token-concurrency.php` requires the isolated Linux CI environment, the post-migration checks, `RUN_API_TOKEN_RACES=1` and InnoDB for `users`, `personal_access_tokens` and `audit_logs`.

| Scenario | Competing operations | Required committed audit history |
|---|---|---|
| `password-first` | The password change holds the account lock. Issuance reads the old credentials and fails the locked recheck. | `auth.password_changed`, then `auth.api_tokens_revoked` with count 1 |
| `issuance-first` | Issuance holds the lock while the password change waits. The change then removes both tokens. | `auth.api_token_issued`, `auth.password_changed`, then `auth.api_tokens_revoked` with count 2 |
| `revoke-commit` | Two requests target the same token. The parent commits and the waiting worker rejects its stale token. | Exactly one `auth.api_token_revoked` from the parent |
| `revoke-rollback` | The parent throws after the audit insert. Its deletion and audit roll back, then the waiting worker revokes the restored token. | Exactly one `auth.api_token_revoked` from the worker |

The setup tokens are created directly through Sanctum. The test checks the actor, target, event order and exact permitted metadata. The password cases verify the replacement password, one authentication version increment and no surviving tokens. The revocation cases verify that the sibling token remains usable and the uncommitted audit is invisible to the worker. The harness calls services directly. HTTP rejection logging, including `auth.api_login_failed`, is covered by the API feature suite.

The parent starts a Symfony Process worker and compares MySQL connection IDs. It polls `SHOW FULL PROCESSLIST` for the worker's `users` locking read with `FOR UPDATE` active for at least one second. This observes a competing statement while the parent holds the row. It does not inspect the InnoDB lock graph. Never print raw process lists, credentials or bearer tokens.

The observation deadline is 12 seconds, the MySQL lock wait timeout is 18 seconds and the child timeout is 25 seconds. Each scenario has a 40-second workflow timeout with a five-second termination grace period. Cleanup stops the worker and removes the synthetic account's audit fixtures, tokens and user. Verify a lock observation and a matching `PASS` line for each scenario on the pull request head. Competing account deactivation is outside these four scenarios.

## Concurrency Coordination

The row-lock, timetable, and examination scenarios use independent PHP processes to exercise database locking behavior.

The timetable and examination conflict scenarios use an independent lock holder to hold the shared timetable lock while both scheduling workers reach their attempt checkpoints.

After the contention window, the lock is released and the competing operations are allowed to complete.

The academic term coordination scenario uses a shared start barrier to initiate competing operations and validates the resulting committed state.

Checkpoint files provide explicit coordination between the orchestration scripts and worker processes.

Worker waits and workflow execution are bounded by timeouts. Cleanup handlers terminate remaining workers and remove temporary coordination files.

## Database and Audit Integrity

The suite validates persistent database state after competing workers complete.

Depending on the scenario, assertions include:

- Expected numbers of committed records.
- Successful worker and committed record identity.
- Preservation of original examination schedules following rejected updates.
- Academic term boundary consistency.
- Matching creation or update audit events.
- Absence of unexpected additional audit events.

These assertions verify the selected rejected-operation and committed-state outcomes without claiming coverage of every possible transactional failure.

## Continuous Integration

The dedicated workflow is located at:

`.github/workflows/mysql-scheduling-integration.yml`

Workflow name: **MySQL Scheduling Integration**

The workflow runs:

- When a pull request targets `main`.
- When manually triggered through GitHub Actions.

The workflow provisions a disposable MySQL service, installs application dependencies, prepares the Laravel environment, verifies database isolation, applies migrations, and executes the integration scenarios.

PHP and Bash syntax checks are performed before executing the relevant test scripts.

The normal Laravel CI workflow continues to execute the existing SQLite-based test suite independently.

## Reproducing the Tests

The supported reproduction method is the dedicated GitHub Actions workflow.

1. Open the repository on GitHub.
2. Navigate to the **Actions** tab.
3. Select **MySQL Scheduling Integration**.
4. Open the relevant pull request workflow run, or use **Run workflow** where available.
5. Select the appropriate branch when manually triggering the workflow.
6. Inspect the environment verification, contention, scheduling, and integrity-check output.

Each workflow run provisions a fresh integration database.

Manual execution on another Linux environment requires equivalent isolated MySQL service provisioning, environment configuration, application dependencies, and temporary-directory configuration.

The integration scripts intentionally reject ordinary development environments. They must not be executed against an existing development or production database.

## Failure Diagnostics

The orchestration scripts use explicit failure conditions and process exit statuses to identify unsuccessful tests.

The timetable, examination, and academic term coordination scripts expose worker logs during failure cleanup to support investigation.

When a workflow fails, inspect:

- Environment verification output.
- Worker checkpoint failures.
- Unexpected worker termination.
- Database connection identity assertions.
- Lock contention and timeout errors.
- Committed record verification failures.
- Audit integrity assertions.

A failed integration run must be investigated before the associated changes are merged.

## Relationship to SQLite Testing

SQLite remains the default database for the normal automated unit and feature test suite.

SQLite provides efficient coverage of application behavior, validation, authorization, and database interactions.

However, SQLite and MySQL have different concurrency and locking characteristics. Passing SQLite tests alone does not establish the behavior of MySQL/InnoDB row locks under competing database connections.

The dedicated MySQL integration suite provides complementary coverage for selected database-specific concurrency behavior.

## Security and Isolation

- Only synthetic academic records are used.
- Production credentials and real student information are not required.
- Database configuration and connected database identity are checked before test operations.
- Integration execution requires explicit CI opt-in.
- Temporary coordination files are restricted to a dedicated runner directory.
- The GitHub Actions workflow uses read-only repository permissions.
- Worker processes are subject to bounded execution and cleanup.
- Integration tests must never target production or ordinary development databases.

## Verified Results

On December 5, 2026, the following GitHub Actions workflows completed successfully against commit `6313b88` on the `test/mysql-scheduling-concurrency` branch:

- Laravel CI.
- Report Export Linux Integration.
- MySQL Scheduling Integration.

This historical run predates the Issue #77 token scenarios. Verify those scenarios on the revision under review.

They do not constitute production workload benchmarking or exhaustive concurrency certification.

## Limitations

The integration suite intentionally provides targeted regression coverage.

- It does not explore every possible transaction interleaving.
- Start barriers do not guarantee identical database execution ordering across runs.
- The timetable and examination contention checks include a bounded observation delay rather than direct verification of each worker's database lock-wait state.
- The academic term coordination scenario accepts either valid serialized outcome without forcing both orderings in a single run.
- Examination creation and rescheduling scenarios currently target same-class conflicts.
- The suite does not cover every possible related-record modification or scheduling operation.
- Service-level integration tests do not replace HTTP authorization, validation, or controller regression tests.
- The suite is not a load test, scalability benchmark, or production performance measurement.
- Successful results do not guarantee the absence of deadlocks or concurrency defects under every workload.

Future improvements may extend coverage to additional scheduling conflicts, related-record operations, explicit transaction-order scenarios, and database-level lock-wait observations.

## Related Development Work

- [Issue #77 — API authentication and token lifecycle](https://github.com/sasirubandara/student-management-system/issues/77)
- [API token security](security.md#api-token-lifecycle)
- [Issue #65 — MySQL concurrency regression tests](https://github.com/sasirubandara/student-management-system/issues/65)
- [Pull Request #66 — MySQL scheduling concurrency integration](https://github.com/sasirubandara/student-management-system/pull/66)
- [Academic Calendar Documentation](academic-calendar.md)

The integration suite is maintained as part of the project's ongoing reliability and automated quality assurance improvements.

## Academic enrollment and promotion integrity

The academic integrity step runs eight independent-process races in the same disposable MySQL 8.0 CI environment, with `RUN_ACADEMIC_INTEGRITY_RACES=1` and seven required InnoDB tables. Every contender begins a repeatable-read transaction and establishes a snapshot before the winning transaction commits. The holder observes the contender's own connection issuing a blocking locking read for at least one second through the process list; no raw SQL or personal data is emitted. Each process has a bounded lock wait and an overall timeout.

| Scenario | Expected result |
|---|---|
| Duplicate completed enrollment, commit | One enrollment and one audit; waiting request receives student validation feedback. |
| Duplicate completed enrollment, rollback | Parent write and audit roll back; waiting request commits exactly one enrollment and audit. |
| Competing active enrollments | One active enrollment; waiting request receives status validation feedback even with an older snapshot. |
| Competing promotions, commit | One completed source, one active destination, one promotion and one audit. |
| Competing promotions, rollback | Parent promotion and audit roll back; waiting promotion commits the same valid final shape. |
| Source class deactivation first | Promotion waits for the class and rejects the now-inactive source. |
| Class deactivation before activation | Enrollment activation waits and rejects the now-inactive class. |
| Academic year shortening first | Promotion waits for the year and rejects a date outside its updated bounds. |

Enrollment creation serializes on the student row, then locks the class and rechecks the unique student/class pair independently of status. Activation uses locking reads rather than a potentially stale snapshot. Promotion locks the verified administrator, student, source enrollment, both classes in ascending primary-key order, and destination year before validating dates and progression. The existing unique database constraint remains the final protection for student/class duplicates; the application validates the one-active-enrollment rule under the student lock. The new checks do not change the policy permitting later class archival or administrative status changes.

Audit records commit atomically with their corresponding academic mutations. The regression verifies the winning actor and audited record identity, original enrollment preservation and the absence of orphaned or duplicate writes. The tests exercise real controller/service methods, not HTTP middleware or every possible transaction order. Use isolated CI only; never point these fixture scripts at a development or production database.
