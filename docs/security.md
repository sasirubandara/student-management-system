# Application Security

## Overview

The Student Management System incorporates application-level security controls to protect academic records, authenticated operations, private documents, academic report exports, and REST API access.

Security improvements are implemented incrementally, with automated regression testing and compatibility verification.

This document describes the HTTP security header architecture, authentication and session lifecycle protection, login rate limiting, sensitive response caching, authorization and resource access control, input validation and file security, configuration options, verification procedures, and known limitations.

## HTTP Security Headers

The application uses centralized HTTP security header middleware to establish a consistent browser security baseline.

### Architecture

| Component | Responsibility |
|---|---|
| `config/security.php` | Centralized security policy configuration |
| `app/Http/Middleware/SecurityHeaders.php` | Security header application |
| `bootstrap/app.php` | Global middleware registration and exception response integration |
| `.env.example` | Environment-specific configuration examples |
| `tests/Feature/SecurityHeadersTest.php` | Automated security regression coverage |

The middleware applies configured security headers without replacing response bodies, HTTP status codes, content types, or attachment filenames. Sensitive web responses receive centralized cache protection while existing restrictive response-specific caching directives are preserved.

Laravel-rendered exception responses use the same security header implementation.

## Default Security Headers

| Header | Default value |
|---|---|
| `X-Content-Type-Options` | `nosniff` |
| `X-Frame-Options` | `DENY` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=()` |

### MIME-Type Sniffing Protection

The `X-Content-Type-Options: nosniff` header instructs supported browsers to respect declared content types in applicable contexts rather than interpreting resources as another executable content type.

### Framing Protection

The `X-Frame-Options: DENY` header restricts framing of application pages, reducing exposure to clickjacking.

Applications requiring legitimate framing must explicitly review and configure their framing policy.

### Referrer Protection

The `strict-origin-when-cross-origin` policy limits cross-origin referrer information while preserving normal same-origin navigation behavior.

### Browser Permissions

Camera, microphone, and geolocation capabilities are disabled through the default Permissions Policy because the current application does not require these browser features.

## HTTP Strict Transport Security

HSTS instructs compatible browsers to use HTTPS for subsequent requests to the applicable host.

HSTS is disabled by default to preserve local HTTP development compatibility.

### Environment Configuration

```dotenv
SECURITY_HSTS_ENABLED=false
SECURITY_HSTS_MAX_AGE=31536000
SECURITY_HSTS_INCLUDE_SUBDOMAINS=false
```

The application emits its configured HSTS header only when HSTS is enabled and Laravel identifies the request as secure.

| Setting | Description |
|---|---|
| `SECURITY_HSTS_ENABLED` | Enables application-level HSTS |
| `SECURITY_HSTS_MAX_AGE` | Policy duration in seconds |
| `SECURITY_HSTS_INCLUDE_SUBDOMAINS` | Optionally extends the policy to subdomains |

### Production Considerations

Before enabling HSTS:

- Configure and verify HTTPS using a valid TLS certificate.
- Ensure that HTTP requests are redirected to HTTPS at the appropriate infrastructure layer.
- Configure trusted reverse proxies where applicable.
- Confirm that Laravel correctly identifies HTTPS requests.
- Begin with an appropriate short policy duration during deployment validation.
- Increase the duration after confirming stable HTTPS operation.
- Enable subdomain coverage only after verifying HTTPS compatibility across affected subdomains.

HSTS preload is not enabled by this implementation.

Setting the maximum age to zero sends a policy removal instruction when HSTS remains enabled and the response is delivered securely. Previously cached browser policies and inherited subdomain restrictions must be considered during configuration changes.

## Content Security Policy

CSP enforcement is explicitly opt-in through `SECURITY_CSP_ENFORCE_ENABLED=true`. The fixed policy permits same-origin scripts, styles, images, fonts and connections; it denies frames, objects and base URLs, and restricts form actions to same-origin. Interactive handlers are external Vite modules. The application does not require blanket inline script or style exceptions.

Legacy `SECURITY_CSP_REPORT_ONLY` remains independent, defaults to unset, and accepts printable ASCII up to 4096 bytes. Invalid settings are rejected by production preflight using fixed labels and omitted at runtime. Keep enforcement disabled while validating deployment origins, assets and HTTPS. See the [controlled CSP guide](content-security-policy.md) for activation and rollback.

## Response Compatibility

The security header implementation is designed to preserve:

- Public HTML responses.
- Authenticated application pages.
- Authentication redirects.
- REST API JSON responses.
- Authorization and validation errors.
- Laravel-rendered exception responses.
- Streamed downloads.
- PDF, XLSX, and CSV exports.
- Private student document downloads.
- Existing restrictive response-specific caching directives.

The middleware does not introduce blanket cache-control restrictions.

Authentication routes, protected web pages and API v1 responses receive centralized `private, no-store` protection. The web policy preserves existing restrictive download directives and leaves unrelated public responses unchanged.

## Existing Application Security Controls

The HTTP security header implementation complements existing application mechanisms, including:

- Authentication and password hashing.
- Login and selected endpoint rate limiting.
- Role-based authorization through Laravel policies and Gates.
- Active-account enforcement.
- Session authentication and request forgery protection.
- Laravel Sanctum token authentication and token abilities.
- Private document and report export storage.
- Field-specific CSV formatting and explicit XLSX string binding to mitigate spreadsheet formula interpretation.
- Sensitive audit property filtering.

These controls are maintained independently of the HTTP security header configuration.

## Authentication and Session Security

Authentication and session lifecycle protection is designed to prevent previously established authentication state from remaining valid after security-sensitive account changes.

### Architecture

| Component | Responsibility |
|---|---|
| `app/Services/SessionLifecycleService.php` | Authentication version advancement, remember-token rotation, personal access token deletion and database session revocation |
| `app/Services/ApiTokenService.php` | Credential verification and transactional token issuance |
| `app/Listeners/BindAuthenticationVersion.php` | Authentication version initialization following web login events |
| `app/Http/Middleware/EnsureAuthenticationVersionIsCurrent.php` | Authentication version enforcement on protected web requests |
| `app/Services/ProfileService.php` | Transactional password updates and authentication lifecycle changes |
| `app/Http/Controllers/ProfileController.php` | Current-session regeneration and authentication state initialization after password changes |
| `app/Http/Controllers/UserController.php` | Administrator-controlled account deactivation and session revocation |
| `app/Models/User.php` | Protected account authentication version |
| `app/Providers/AppServiceProvider.php` | Named web login rate limiter |
| `app/Http/Middleware/SecurityHeaders.php` | Sensitive web response cache protection |

### Authentication Version Lifecycle

Each user account has an internal `auth_version` attribute initialized to one.

The authentication version:

- Is stored as an integer.
- Is excluded from ordinary mass assignment and serialized user information.
- Advances after successful password changes and account deactivation.
- Remains unchanged during ordinary profile updates and account reactivation.
- Remains unchanged when a security-sensitive operation fails and its transaction is rolled back.

Successful web authentication binds the account's authentication version to the session through Laravel's login event. Protected web application routes require the stored session version to match the account's current authentication version.

Missing, invalid, or outdated authentication versions result in authentication invalidation and a redirect to the login page.

### Password Change Protection

Successful password changes:

- Validate the current password.
- Store the replacement password using Laravel's hashing mechanism.
- Advance the account authentication version.
- Rotate the persistent remember token and delete all personal access tokens for this account.
- Revoke existing database-backed sessions belonging to the account.
- Regenerate the current authenticated session and bind the updated authentication version.
- Clear previous password-confirmation state.
- Remove the current browser's previous remember-me cookie.

The current authenticated user can continue using the application after a successful password change. Failed password changes preserve existing account authentication state and session records.

### Account Deactivation and Reactivation

Account deactivation advances the authentication version, rotates the remember token, deletes personal access tokens and revokes database-backed sessions belonging to the affected account.

Reactivation does not restore revoked authentication credentials.

Existing protections against unauthorized account status changes, administrator self-deactivation, and deactivation of the last active administrator remain in place.

### Transactional Integrity

Security-sensitive account changes are performed within database transactions. Regression tests verify rollback of account state, authentication versions, remember tokens, and session revocation when applicable operations fail.

Atomic rollback of database session deletion depends on the session records and account updates participating in the same database transaction. Separate session database connections require additional operational consideration.

For non-database session drivers, authentication version enforcement continues to provide protected-request validation, but direct database-backed session deletion is not performed.

### Remember-Me Authentication

Laravel's existing remember-me authentication mechanism remains supported. The authentication version listener initializes legitimate remembered web authentication using the account's current authentication version.

Previously issued persistent credentials are invalidated following successful password changes and account deactivation; reactivation does not restore them.

Ordinary profile updates and unsuccessful password changes do not revoke otherwise valid persistent authentication credentials.

### Deployment Compatibility

Existing authenticated sessions created before authentication version enforcement may not contain the required session attribute. These sessions require fresh authentication before accessing protected application routes.

Valid remembered authentication can establish a new authenticated session when the framework's persistent credential checks succeed.

The authentication version migration must be applied before the updated application begins serving requests that depend on the new attribute.

## API token lifecycle

### Issuing a credential

`AuthTokenController` validates the email and password before calling `ApiTokenService::issue()`. The API accepts strings up to 255 and 4,096 characters respectively. The password ceiling applies to token requests. Existing password-setting forms may accept longer passwords, so check this limit when investigating a web login that succeeds while API validation fails.

The service verifies the initial password outside the transaction to keep hashing time outside the row lock. It then reloads the same user by primary key with `lockForUpdate()`. The account must still be active and have an administrator or staff role. Email, password hash, authentication version and exact role must match the verified snapshot. Missing accounts and stale credentials receive the same generic `422` as an incorrect password. This standardizes the response body without guaranteeing constant response time.

Sanctum creates `student-management-api` with only `read` and an explicit seven-day expiry inside the transaction. The database stores a hash of the secret. An exception after insertion rolls back that token. Laravel can attempt the transaction up to three times for concurrency errors. Each attempt repeats the locked checks.

### Revocation and authorization

- If the password update commits first, a pending issuance based on the old credentials fails. If issuance commits first, the password update revokes the new token along with older ones.
- Deactivation uses the same account lock and authentication version advancement. Reactivation does not restore deleted tokens. A rejected update or transaction rollback preserves the previous credentials.
- `SessionLifecycleService` deletes tokens through the affected user's relationship independently of the web session driver. The authenticated browser session is regenerated after a successful password change.
- API logout deletes only the current personal access token. Both logout and account lookup require a valid token and an eligible user. Neither requires `read`.
- Each directory additionally checks `abilities:read` and the matching `viewAny` policy. API Resources limit returned fields. A role change alone does not delete all credentials.

See the [client contract](rest-api.md) for exact fields and status codes. The [MySQL scenarios](mysql-scheduling-integration.md#token-issuance-and-password-changes) exercise password-change ordering with independent connections.

### API authentication throttling

The `api-token` limiter counts requests to `POST /api/v1/auth/token` separately from web login. It allows five requests per minute per IP and ten per ten minutes per normalized email/IP pair. All submissions consume the IP quota, including malformed requests. The longer limit uses a SHA-256 digest of a trimmed, lowercased, nonempty email string up to 255 characters. This key excludes the password and does not change credential matching.

A `429` response includes `Retry-After`. Throttling affects issuance only. Configure a shared cache across application instances and verify client IP resolution behind trusted proxies. A school network can share one public IP across many users.

### Expiration and scheduled cleanup

The Sanctum callback in `AppServiceProvider` preserves the guard's validity decision and requires any explicit expiry to be strictly in the future. An expired token returns `401` even while its record remains in the database. Continued use does not extend the lifetime. Global `sanctum.expiration` remains `null`, so independently created tokens without an expiry retain their existing behavior.

`routes/console.php` schedules `sanctum:prune-expired --hours=24` daily at midnight in the scheduler timezone. The command deletes records expired for **more than** 24 hours. A record exactly at the cutoff survives that run. With daily execution, expired records typically remain for 24 to 48 hours.

Verify registration and the test database behavior from the repository root.

```powershell
php artisan schedule:list
php -d memory_limit=512M vendor/bin/pest tests/Feature/Api/V1/ApiTokenExpirationTest.php
php -d memory_limit=512M vendor/bin/pest tests/Feature/Api/V1/ApiResponseCachingTest.php
```

Configure the deployment scheduler to run `php artisan schedule:run` every minute from the application root. Check execution logs for successful cleanup. Listing the schedule verifies registration only. If maintenance stops, expired rows accumulate but authentication still rejects them. The pruning command deletes records, so use the isolated test suite for verification.

### API security verification

Local checks on December 25, 2026 used PHP 8.5.12 and in-memory SQLite. The full suite grew from 2,226 to 2,340 tests and from 8,097 to 9,547 assertions. The 114 additional cases cover token issuance, revocation, transaction rollback, authorization, throttling, expiration and response caching.

| Run | Tests passed | Duration |
|---|---:|---:|
| Full suite on Laravel 13.44.1, before dependency updates | 2,340 | 212.80 s |
| Full suite on Laravel 13.49.0, after dependency updates | 2,340 | 212.80 s |
| API v1 on Laravel 13.49.0 | 177 | 20.83 s |
| Authentication session security on Laravel 13.49.0 | 22 | 3.82 s |
| HTTP security headers on Laravel 13.49.0 | 24 | 2.92 s |
| Report export downloads on Laravel 13.49.0 | 16 | 3.64 s |

The four focused runs cover 239 tests already included in the full suite. The updates changed `composer.lock` and `package-lock.json` while preserving both dependency manifests and Sanctum 4.5.0.

- Composer validation and platform checks passed. Composer reported no known advisories for either the complete or production dependency set.
- Both npm audits reported zero vulnerabilities after a clean install. The lockfile resolved Vite 8.4.6 and ws 8.23.4. The production build completed in 1.85 seconds.
- Laravel Pint 1.33.0 passed across 350 files.

These results describe the local runs and advisory data available on that date. Check Laravel CI, MySQL Scheduling Integration and Report Export Linux Integration on the pull request revision for independent verification.

## Web Login Rate Limiting

The web login submission endpoint uses a dedicated named `login` rate limiter registered in `AppServiceProvider`.

| Protection layer | Limit |
|---|---|
| IP-wide request limit | 5 requests per minute |
| Account-and-IP request limit | 10 requests per 10 minutes |

The longer-term limiter uses a normalized email identifier and client IP address. Email normalization is restricted to rate-limiting identifiers and does not change credential validation rules.

The normalized email identifier is represented using a SHA-256 digest rather than a raw email address in the limiter key. Passwords are not included in rate-limiting keys. Hashing does not make email identifiers anonymous.

Rate-limited requests receive HTTP 429 responses with Laravel-generated retry information.

The policy counts login submissions, including unsuccessful and successful authentication requests. It does not introduce a global account lockout mechanism.

The `login` and `api-token` limiters use separate counters. Exhausting one leaves the other available under its own limits.

### Operational Considerations

Production deployments must use a suitable persistent cache store and configure trusted proxies accurately.

Deployments serving schools with shared public IP addresses should evaluate the rate limits against legitimate concurrent usage.

The configured thresholds are initial application security policies, not universally applicable limits.

## Sensitive Response Cache Protection

`SecurityHeaders` applies cache protection to named authentication routes, protected web routes and every Laravel-rendered `/api/v1` response.

Sensitive responses receive the following cache directives:

```http
Cache-Control: private, no-store
```

The policy:

- Covers login and logout responses.
- Covers protected application pages and applicable authentication and authorization error responses.
- Removes contradictory public caching and shared-cache maximum-age directives.
- Preserves existing restrictive web download directives.
- Preserves response content, status, and download metadata.

For API v1, the middleware replaces conflicting cache instructions before checking for a matched route. The exception responder calls the same policy, including for unmatched paths, unsupported methods and server errors. This preserves status codes, JSON bodies, `Retry-After` and rate-limit headers. Public web responses and health checks retain their existing behavior.

HTTP cache directives cannot erase previously stored copies or prevent application logging. Keep credentials out of URLs, logs and diagnostic output.

HTTP cache restrictions do not guarantee that previously displayed information is removed from browser history, screenshots, downloaded files, or all browser navigation caches.

## Session Configuration

The environment template is intended to provide explicit session configuration suitable for local HTTP development.

```dotenv
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_EXPIRE_ON_CLOSE=false
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=false
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_PARTITIONED_COOKIE=false
```

### Recommended Production Configuration

Production values must be evaluated against the deployment environment.

| Setting | Recommended configuration |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | Verified HTTPS application URL |
| `SESSION_DRIVER` | `database` |
| `SESSION_LIFETIME` | Initially 120 minutes, subject to institutional policy |
| `SESSION_ENCRYPT` | `true`, following deployment validation |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_HTTP_ONLY` | `true` |
| `SESSION_SAME_SITE` | `lax` |
| `SESSION_DOMAIN` | Host-only unless explicitly required otherwise |
| `SESSION_PATH` | `/` |
| `SESSION_PARTITIONED_COOKIE` | `false` |
| `CACHE_STORE` | Suitable shared persistent cache store |

Session storage uses JSON serialization.

HTTPS-only cookies must be enabled in production after HTTPS configuration has been verified. Changing session encryption or related storage configuration may invalidate existing sessions and should be coordinated during deployment.

Application encryption keys must be protected and managed securely.

### Verification Limitations

Automated feature tests verify application-level authentication lifecycle behavior, cookie issuance, rate limiting, and HTTP cache directives.

They do not establish independent browser-process behavior, production HTTPS compatibility, concurrent MySQL session revocation guarantees, or distributed cache concurrency guarantees.

These concerns require separate deployment and integration verification.

## Configuration Management

After updating security environment settings, rebuild Laravel's cached configuration when required:

```bash
php artisan config:cache
php artisan config:show security
```

During local development, the configuration cache can be cleared using:

```bash
php artisan config:clear
```

Environment-specific security configuration should be managed outside committed application secrets.

Never commit production credentials, application encryption keys, API tokens, or private student records.

Use `.env.example` for local HTTP development and `.env.production.example` as a production configuration template. The production template deliberately leaves the application key, HTTPS URL and database credentials unpopulated. Keep the actual environment file outside version control and provision secrets through the deployment environment.

Run the non-mutating configuration preflight after provisioning the environment and rebuilding the configuration cache:

```bash
php artisan security:check-production --require-production
```

The command reports fixed setting labels and remediation messages, never configuration values. It checks production environment selection, disabled debugging, encryption cipher and current/previous key compatibility, and an absolute HTTPS application URL without user information, query or fragment. The `--require-production` option rejects any other environment; without it, local and testing environments are skipped. Keys may use the raw format supported by Laravel or canonical base64 encoding. The check does not generate or rotate keys, contact infrastructure, or validate actual TLS, database connectivity or filesystem access. Do not regenerate the key on an existing deployment because encrypted data and sessions may become unreadable.

The preflight reads the resolved Laravel configuration, including when configuration is cached. CI creates an isolated temporary configuration cache using synthetic credentials, verifies both valid and invalid cached settings, and confirms that conflicting process environment values cannot override the cached result. The temporary cache is removed before the application regression suite; no production configuration or external service is used. Rebuild the deployment configuration cache whenever environment settings change, and run the preflight again before activating the release.

## Automated Security Regression Tests

Run the dedicated security header tests:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/SecurityHeadersTest.php
```

The suite contains 24 regression tests covering:

- Default security headers.
- Public, login, and authenticated responses.
- Authentication redirects.
- Successful and rejected API requests.
- HTTP 404, 405, 422, and 500 responses.
- Conditional HSTS behavior.
- Configurable HSTS duration and subdomain coverage.
- HSTS policy removal.
- Optional report-only CSP configuration.
- Preservation of existing response-specific content and caching headers.
- JSON response body and status integrity.

Run the complete application regression suite:

```bash
php -d memory_limit=512M vendor/bin/pest
```

## Local Verification Results

On December 5, 2026, the HTTP security header implementation was verified locally using PHP 8.5.12.

| Verification | Result |
|---|---|
| Dedicated security regression tests | 24 passed |
| Complete application regression suite | 1,024 passed |
| Assertions | 3,741 |
| Test failures | 0 |
| Complete test execution time | 83.47 seconds |
| Laravel Pint | 306 files passed |
| Composer validation | Passed |
| Composer security audit | No advisories reported |
| Composer platform requirements | Passed |
| Blade compilation | Passed |
| Vite production build | Passed |
| Git whitespace validation | Passed |

Manual local browser compatibility checks were also reported as completed, covering authenticated navigation, frontend interactions, report printing, file downloads, and Export Center status updates.

These results represent the recorded local development verification baseline.

## Authentication and Session Security Regression Tests

The authentication and session security implementation adds 107 automated regression cases to the previous application baseline.

| Test suite | New regression cases |
|---|---:|
| `AuthenticationVersionTest` | 26 |
| `AuthenticationSessionSecurityTest` | 22 |
| `RememberMeSecurityTest` | 9 |
| `LoginRateLimitingTest` | 13 |
| `SensitiveResponseCachingTest` | 19 |
| `SessionCookieSecurityTest` | 7 |
| `WebMiddlewareConfigurationTest` | 11 |
| **Total** | **107** |

The middleware configuration test suite also retains its three previously implemented regression tests.

Run the dedicated authentication and session security suites:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/AuthenticationVersionTest.php tests/Feature/AuthenticationSessionSecurityTest.php tests/Feature/RememberMeSecurityTest.php tests/Feature/LoginRateLimitingTest.php tests/Feature/SensitiveResponseCachingTest.php tests/Feature/SessionCookieSecurityTest.php tests/Feature/WebMiddlewareConfigurationTest.php
```

### Local Verification Results

On December 6, 2026, authentication and session security hardening was verified locally using PHP 8.5.12.

| Verification | Result |
|---|---|
| New automated regression cases | 107 |
| Complete application regression suite | 1,131 passed |
| Assertions | 4,433 |
| Test failures | 0 |
| Complete test execution time | 109.66 seconds |
| Laravel Pint | 316 files passed |
| Composer validation | Passed |
| Composer security audit | No advisories reported |
| Composer platform requirements | Passed |
| Configuration caching | Passed |
| Route caching | Passed |
| Event caching and listener discovery | Passed |
| Blade compilation | Passed |
| Vite production build | Passed |
| Authentication version migration | Applied locally |
| Git whitespace validation | Passed |

These results establish the recorded local development verification baseline for authentication and session security hardening.

Dedicated CI workflows and production infrastructure compatibility require separate verification.

## Authorization and Resource Access Control

The application uses layered authorization to enforce account eligibility, role-specific permissions, resource ownership, academic relationships, and selected transactional authorization requirements.

### Authorization Architecture

| Component | Responsibility |
|---|---|
| `app/Http/Controllers/AuthController.php` | Restrict credential-based web login to active administrators and staff |
| `app/Http/Middleware/EnsureUserIsActive.php` | Reject inactive accounts and invalidate their authenticated sessions |
| `app/Http/Middleware/EnsureUserHasSupportedRole.php` | Restrict protected web routes to supported account roles |
| `app/Policies/` | Define resource-specific authorization decisions |
| Laravel Gates | Enforce policy decisions in controllers and participating services |
| `app/Services/Authorization/PersistedAdministrator.php` | Revalidate and lock persisted administrator accounts within transactions |
| `app/Services/StudentPromotions/StudentPromotionService.php` | Enforce persisted administrator eligibility for student promotion |
| `app/Services/Timetables/TimetableSchedulingService.php` | Enforce persisted administrator eligibility for timetable mutations |
| `app/Services/Reports/ReportExportAccess.php` | Enforce report export ownership and current resource permissions |

### Account Eligibility

The application supports two account roles: Administrator and Staff.

| Account role | Account status | Protected application access |
|---|---|---|
| Administrator | Active | Allowed, subject to resource permissions |
| Staff | Active | Allowed, subject to resource permissions |
| Administrator or Staff | Inactive | Denied |
| Unsupported role | Active or inactive | Denied |

New credential-based web login requires an active account with a supported role. Rejected login attempts use the existing generic authentication error and do not create a successful login session or success audit event.

The `supported.role` middleware restricts protected web routes. Active authenticated accounts with unsupported roles receive HTTP 403, including when accessing personal pages. The logout route remains outside this role check so that these users can terminate their sessions. Existing inactive-account handling, authentication version checks, session integrity protection, and login throttling are retained.

Previously issued remember-me credentials remain subject to Laravel's persistent authentication checks and protected-route middleware. Role eligibility does not independently revoke every existing session or token.

### Policy-Level Authorization

All 17 application policies enforce active-account eligibility alongside their existing role-specific permissions. The implementation preserves the Administrator and Staff permission model without introducing a new role hierarchy.

Automated tests cover all 79 policy methods, including resource listing, individual access, creation, modification, deletion, archive and restoration permissions, administrative account management, settings, and promotion permissions. Gate integration tests verify policy discovery, guest denial, undefined abilities, and explicit actor authorization.

Account eligibility checks complement, rather than replace, resource-specific authorization.

### Resource Ownership and Relationship Integrity

The regression suite verifies existing resource boundaries and rejection integrity:

- Notifications and private report export requests remain scoped to their owners, including administrator accounts.
- Report export access rechecks current resource permissions.
- Student document access is scoped to the associated student; archived student document routes reject access and deletion while preserving stored files and metadata.
- Attendance and examination result submissions reject enrollments outside the relevant academic class, including mixed valid and invalid batches.
- Class-subject removal rejects unrelated relationships without modifying valid associations.
- Selected rejected mutations preserve database state and do not produce successful-operation audit events.

Administrative privileges do not automatically grant access to another user's notifications or private report export requests.

### Persisted Administrator Authorization

Student promotion and timetable creation, update, and deletion revalidate administrator eligibility within their existing database transactions.

The `PersistedAdministrator` component requires an active transaction, rejects unsaved or missing accounts, reloads the account using a row lock, requires the persisted account to remain active and administrative, and returns the revalidated actor for subsequent operation and audit attribution.

Initial service-level authorization remains in place. Timetable operations acquire the shared timetable lock before the administrator row lock. Promotion operations acquire the administrator row lock before the academic record locks, preserving the relative order of the existing academic locks.

Regression tests verify that outdated administrator models cannot authorize these selected operations after persisted deactivation or demotion. Rejected operations preserve academic records and successful-operation audit counts.

### Authorization Regression Coverage

| Regression category | Additional cases |
|---|---:|
| Policy account eligibility | 85 |
| Policy action authorization | 372 |
| Laravel Gate integration | 143 |
| Resource ownership and archived resource access | 8 |
| Academic relationship integrity | 5 |
| Service authorization and rejection integrity | 9 |
| Persisted administrator service integration | 8 |
| Persisted administrator component | 12 |
| Transaction-required authorization guard | 1 |
| Web account eligibility | 15 |
| **Total** | **658** |

Run the six dedicated authorization regression suites (628 cases):

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/PolicyAccountEligibilityTest.php tests/Feature/PolicyActionAuthorizationTest.php tests/Feature/GateAuthorizationIntegrationTest.php tests/Feature/PersistedAdministratorTest.php tests/Unit/PersistedAdministratorTransactionTest.php tests/Feature/WebAccountEligibilityTest.php
```

The remaining 30 new cases extend existing resource and service regression suites. Run the complete suite to include these cases:

```bash
php -d memory_limit=512M vendor/bin/pest
```

### Local Verification Results

On December 6, 2026, the complete local application regression suite was reported passing following authorization hardening and report export regression recovery.

| Verification | Result |
|---|---|
| Previous application regression baseline | 1,131 tests |
| Additional authorization regression cases | 658 |
| Complete application regression suite | 1,789 passed |
| Test failures | 0 |
| Automated test count increase | 58.18% |
| New database migrations | None |
| New application dependencies | None |

The test count increase measures regression suite growth, not source code coverage. Final quality checks and CI verification for this feature are separate from this reported local test result.

### Authorization Limitations

Persisted administrator revalidation applies to selected academic services, not every application operation. The row-locking guarantee depends on the account and academic mutations sharing the same database connection and transaction.

SQLite feature tests verify authorization decisions and rejected-operation integrity but do not independently establish MySQL row-lock contention behavior. Existing MySQL scheduling integration scenarios provide complementary concurrency coverage; they do not establish concurrent administrator permission revocation safety, exhaustive lock-order compatibility, or application-wide deadlock freedom. Integration verification of this feature remains pending.

These application safeguards do not constitute comprehensive security certification. Input validation and file security are addressed in the following section. The [API token lifecycle](#api-token-lifecycle) adds checks around credential issuance and revocation.

## Input Validation and File Security Hardening

### Overview

The application applies defensive input validation, private file handling, configurable resource limits, spreadsheet export formatting, and type-safe form restoration while preserving existing authentication, authorization, academic business rules, and storage architecture.

### Security Architecture

| Component | Responsibility |
|---|---|
| Participating HTTP controllers | Search parameter and request validation |
| `app/Services/Documents/StudentDocumentPath.php` | Student-specific private document path validation |
| `app/Services/Documents/StudentDocumentFilename.php` | Original document filename sanitization |
| `app/Services/StudentCsvImporter.php` | CSV preflight validation, record processing, and bounded error reporting |
| `config/student_csv.php` | Configurable CSV resource limits |
| `app/Services/Exports/CsvCellFormatter.php` | Field-specific CSV export formatting |
| Academic XLSX export classes | Explicit spreadsheet string binding |
| `app/Services/Reports/ReportExportPath.php` | Validated report file and directory construction |
| `app/Jobs/GenerateReportExport.php` | Private generation and failure recovery |
| `app/Http/Controllers/ReportExportRequestController.php` | Authorized downloads and storage metadata validation |
| `app/Console/Commands/CleanupReportExports.php` | Validated expired and failed export cleanup |
| `app/Support/FormInput.php` | Type-safe restoration of previously submitted form input |

### Request Validation and Mass Assignment

Selected search endpoints validate input as a nullable string with a maximum length of 255 characters before applying search filters. Student promotion creation validates optional source enrollment identifiers as positive integers.

Regression tests verify protection of selected server-controlled attributes, including primary keys, timestamps, archive state, persistent authentication attributes, document metadata, and asynchronous report export lifecycle metadata.

Request validation and explicit persistence rules complement model mass assignment restrictions. Internal attributes are not universally immutable; trusted application services remain responsible for assigning them correctly.

### Student Document Security

Document uploads retain the existing PDF, JPG, JPEG, and PNG allowlist and a maximum upload size of 5,120 KiB.

The application validates permitted filename extensions and detected MIME types. Generated storage filenames use server-controlled identifiers and extensions derived from detected MIME types. Original filenames are sanitized to remove directory components and control characters, apply a safe fallback when needed, and restrict filename length.

Document download and deletion operations validate that stored paths belong to the associated student and follow the permitted private document path structure. Authorization and student relationship checks remain mandatory.

Downloads use attachment responses with an application-controlled content type and MIME-sniffing protection.

Newly written files are subject to cleanup when participating persistence operations fail. Database rollback and filesystem cleanup remain separate operations, and cleanup failures require operational attention.

Upload validation does not establish malware scanning, full document structural verification, or a guarantee that permitted documents contain no harmful content.

### CSV Import Security

Student CSV imports use preflight checks before student record persistence.

The importer:

- Enforces the configured file size against actual file bytes.
- Rejects invalid UTF-8 sequences and embedded null bytes.
- Supports valid UTF-8 content with or without a byte order mark.
- Normalizes supported header names and rejects empty, duplicate, and unsupported headers.
- Requires mandatory student columns.
- Counts non-empty logical CSV records before persistence, including malformed, invalid, and duplicate records.
- Preserves valid quoted fields and multiline field handling.

Valid records may still be imported when other records within an accepted file fail individual validation.

The importer uses PHP's CSV parsing behavior. These checks do not establish exhaustive validation of malformed CSV grammar or concurrent duplicate-import scenarios.

### Configurable CSV Resource Limits

The following defaults are defined in `config/student_csv.php`.

| Configuration key | Default | Purpose |
|---|---:|---|
| `max_file_size_kib` | 2048 | Maximum accepted file size in KiB |
| `max_records` | 5000 | Maximum non-empty logical records |
| `max_detailed_errors` | 100 | Maximum retained row error messages |
| `max_error_message_bytes` | 512 | Maximum UTF-8 bytes per retained message |

The file size limit applies to HTTP validation and importer preflight. The logical record limit excludes the header and empty rows; quoted multiline fields count as logical records rather than physical lines.

Error detail limits do not alter total failed-record counts. Individual retained messages are truncated at UTF-8-aware byte boundaries, including any truncation suffix.

With default settings, retained row error message strings are limited to a combined maximum of 51,200 bytes. This is not a limit on total serialized session size, request memory usage, or complete response size.

### CSV Error Data Minimization

Unsupported column errors do not reproduce uploaded column names. Duplicate-record errors do not reproduce supplied student numbers. Import summaries retain accurate imported, failed, and omitted-error counts independently of the retained detail limits.

These controls reduce unnecessary data reflection and session payload growth but do not establish comprehensive privacy protection for all validation, logging, or session data.

### Spreadsheet Export Protection

Student CSV exports use `CsvCellFormatter` for field-specific formatting. General text fields receive defensive apostrophe prefixes when values begin with recognized spreadsheet formula-like characters, including values preceded by applicable whitespace.

Telephone number formatting preserves supported international telephone number representations through a dedicated compatibility exception. This is not strict telephone number validation. CSV spreadsheet interpretation varies by application and import settings; the formatter is not universal formula-injection prevention.

Academic XLSX exports retain explicit string binding through the existing spreadsheet export classes. Workbook regression tests verify cell data types and content preservation for selected formula-like strings, leading-zero identifiers, institution information, student names, and Sinhala and Tamil text.

These checks complement existing report authorization and auditing.

### Private Academic Report File Security

`ReportExportPath` centralizes private report path construction while preserving the existing layout:

```text
report-exports/{export-uuid}/{processing-token}/report.{format}
```

Export identifiers and processing tokens must match the expected UUID structure. Supported formats are restricted to PDF and XLSX.

The generation job validates its intended path before generating content. Downloads require existing authorization, ownership, completion status, and expiration checks. Stored disk and path metadata must match the expected private location.

Failure handling derives file locations from validated identifiers rather than arbitrary stored paths. Unsuccessful deletion operations are handled through existing cleanup error handling mechanisms.

Expired and failed export cleanup validates the export directory and preserves existing database row locking and status revalidation. Cleanup remains scoped to the export directory and can remove files belonging to multiple generation attempts.

Existing attempt ownership, transactional completion, and stale-worker protection remain in place.

Canonical path validation does not independently establish protection against filesystem-level symbolic link manipulation, hostile local filesystem access, or every concurrent storage operation.

### Type-Safe Form Rendering

`FormInput` provides explicit scalar and selection-array restoration methods.

The scalar method preserves scalar values and null. Invalid non-scalar values fall back to an appropriate supplied scalar default or null.

The selection method preserves scalar entries and excludes incorrectly typed nested entries. Non-array input returns an empty selection.

Nested form input remains supported through Laravel's existing old-input lookup behavior.

Thirty existing Blade templates were migrated to the shared helper while preserving escaped output syntax.

Seventeen regression cases verify previously submitted text escaping, malformed scalar input recovery, student form rendering, scalar preservation, selection handling, nested fields, defaults, and HTTP validation redirect behavior.

The helper provides rendering type safety, not a replacement for request validation, authorization, or context-appropriate output escaping.

### Automated Regression Coverage

The implementation adds 437 automated regression cases across dedicated and existing test suites.

Dedicated coverage includes:

- `SearchInputValidationTest`
- `MassAssignmentProtectionTest`
- `StudentDocumentContentValidationTest`
- `StudentDocumentPathTest`
- `StudentDocumentFilenameTest`
- `StudentCsvImportSecurityTest`
- `StudentCsvExportSecurityTest`
- `CsvCellFormatterTest`
- `AcademicXlsxExportSecurityTest`
- `ReportExportPathTest`
- `UntrustedContentRenderingTest`

Existing document management, promotion, asynchronous report request, generation, download, and cleanup suites include additional cases.

Run the complete application regression suite:

```bash
php -d memory_limit=512M vendor/bin/pest
```

### Local Verification Results

On December 9, 2026, the complete local application regression suite passed following input validation and file security hardening.

| Verification | Result |
|---|---|
| Previous regression baseline | 1,789 tests |
| Additional regression cases | 437 |
| Complete regression suite | 2,226 passed |
| Assertions | 8,097 |
| Failed tests | 0 |
| Execution duration | 178.84 seconds |
| Laravel Pint | 341 files passed |
| PHP version | 8.5.12 |
| Automated test count increase | 24.43% |
| Composer validation | Passed |
| Composer security audit | No advisories reported |
| Composer platform requirements | Passed |
| Configuration caching | Passed |
| Route caching | Passed |
| Event caching | Passed |
| Blade compilation | Passed |
| Vite production build | Passed |
| New database migrations | None |
| New application dependencies | None |

The final complete regression and Pint results were recorded after the rendering compatibility tests were completed. Other quality gate results were recorded during earlier implementation verification.

Test count growth is not a source code coverage measurement.

### Operational and Verification Limitations

The recorded tests verify selected application behavior in the local development environment.

Production deployments must separately address malware scanning requirements, filesystem permissions, symbolic link handling, PHP and web server upload limits, session storage capacity, execution time limits, resource monitoring, storage recovery, and deployment-specific security configuration.

CSV formatting does not guarantee identical behavior in every spreadsheet application. File type validation does not guarantee that accepted documents are harmless. Local tests do not establish exhaustive concurrency safety, production security certification, or protection against every possible application vulnerability.

Dedicated CI workflows and production infrastructure compatibility require separate verification.

## Infrastructure Responsibilities and Limitations

Application middleware cannot guarantee security headers on responses generated outside Laravel.

Production deployment must separately address:

- Reverse proxy and web server security configuration.
- Static asset responses.
- Infrastructure-generated error responses.
- TLS certificate management.
- HTTPS redirection.
- Trusted proxy configuration.
- Production session and cookie security.
- Environment-specific caching policies.
- Dependency vulnerability monitoring.
- Operational logging and monitoring.

The current implementation does not establish comprehensive security certification, production deployment readiness, or protection against every possible application vulnerability.

## Security Logging and Audit Privacy

Issue #79 strengthens the centralized `AuditLogger` without changing the audit table schema or destructively removing historical records. Its implementation, originally reviewed in PR #80, was incorporated into PR #82 and squash-merged into main as `865623b`. Issue #79 was reconciled and closed; a separate merge of PR #80 was not required.

### Security event coverage

| Event | Attribution | Stored context |
| --- | --- | --- |
| `auth.login_succeeded`, `auth.logged_out` | Verified web account | Event and timestamp |
| `auth.login_failed`, `auth.api_login_failed` | No actor or account target | Event and timestamp |
| `auth.password_changed` | Verified account | Account reference |
| `auth.api_token_issued`, `auth.api_token_revoked` | Verified token owner | Account reference |
| `auth.api_tokens_revoked` | Account owner or authorizing administrator | Account reference, reason and revocation count |
| User account creation, role and status changes | Authorizing administrator | Permitted account change summaries |
| Academic, attendance, examination and document mutations | Authorizing user | Affected record reference and permitted change summaries |
| CSV import/export and template requests | Authorizing user | Counts and boolean indicators where applicable |
| Direct PDF/XLSX exports | Authorizing user | Format, report type and whether filters were applied, where applicable |
| Queued export requests and generation | Original requester | Export reference, format and report type |
| Queued export downloads | Authorized downloader | Export reference, format and report type |

Failed credential events are independently bounded to one entry per channel and source in a fixed 60-second cache window. The cache key uses an application-keyed digest rather than the raw source address. This is distinct from request throttling. It is a best-effort visibility mechanism, not a complete record of every rejected request or a distributed intrusion-detection system.

### Data minimization and historical access

- The recursive property sanitizer removes credential, secret, token, session identifier and network metadata keys, including common naming variants. Strings retained by the sanitizer are limited to 500 characters.
- Event-specific restrictions additionally reconstruct permitted student, teacher, settings, academic, document, CSV and report properties. Personal field values, institutional contact values, free-text academic remarks, raw export filters, file contents and storage paths are excluded from the corresponding new entries.
- New entries set `ip_address` and `user_agent` to null. Historical columns remain in the database for compatibility; the detail interface does not render their values.
- Active administrators retain read-only access to historical activity identifiers, actors, affected records, timestamps and minimized properties. Search operates on event, affected record identifiers and actor identity, not arbitrary property values. Module filters use literal prefixes, and list/detail responses prohibit caching.
- Historical properties are projected through the same sanitizer at display time. Historical rows remain unchanged. Unknown event properties are subject to the general key-based sanitizer; it is not a general-purpose detector of secrets hidden in arbitrary otherwise-permitted strings.
- Operational database access, backups, data retention periods and authorized historical data disposal require deployment-specific policy. No automatic deletion or retention period is introduced by this issue.

### Integrity and failure handling

Explicit actor capture preserves the authorized identity across transactions, observer callbacks, report rendering and asynchronous generation. The logger checks that the supplied actor is a persisted user with an unchanged primary key. System events use explicit actor-independent recording when appropriate.

Business mutations and success audit records share their transaction. Cancelled writes, rejected operations and audit persistence failures do not commit misleading success entries. Export content is validated before success auditing, and responses are released only after the audit succeeds. Queued report dispatch occurs after commit. Background completion uses conditional persistence and rollback-aware private file cleanup. An export or download entry records successful generation or download initiation, not delivery confirmation.

Web session authentication and rejected credential logging remain best effort so an audit or diagnostics outage does not turn a rejected login into a successful operation or disrupt a completed session transition. Diagnostics use generic messages without exception details or submitted credentials.

### Regression verification

The local checkpoint before the final academic actor-attribution and export/directory changes passed 3,022 Pest tests and Laravel Pint. The final implementation adds guard-transition regressions for report rendering, queued requests, CSV operations and downloads, plus historical privacy and audit search/filter tests.

The December 27, 2026 [Laravel CI run #184](https://github.com/sasirubandara/student-management-system/actions/runs/52122056110) verified the complete suite with the Composer-resolved security remediation subsequently committed to the lockfile.

| Check | Verified result |
| --- | --- |
| Complete Pest suite | 3,151 passed; 15,813 assertions; 47.02 s |
| Laravel Pint | 384 files passed |
| Composer validation and platform requirements | Passed |
| Composer security audit | No advisories reported |
| npm audit | Zero vulnerabilities reported |
| Frontend build | Passed |
| MySQL scheduling and token lifecycle integration ([run #24](https://github.com/sasirubandara/student-management-system/actions/runs/52122062109)) | Passed |
| Linux report export worker and Chromium integration ([run #37](https://github.com/sasirubandara/student-management-system/actions/runs/52122062046)) | Passed |

The first CI dependency audit detected two December 26 advisories affecting Carbon versions below 3.17.0 (GHSA-5cvh-686p-h46c and GHSA-3hfg-7jjg-93f8). The targeted Composer resolution updated Carbon from 3.16.1 to 3.17.0, Symfony Translation from 8.2.0 to 8.2.2, and Symfony Polyfill Mbstring from 1.43.3 to 1.44.1. The resolved lockfile passed the Laravel CI checks above. The integration runs verified the same application changes with the original committed lockfile; the subsequent PR runs verify deterministic installation from the remediated lockfile. The CI workflow enforces dependency audits rather than bypassing them.

## Production Configuration and Deployment Readiness (Issue #81)

### Configuration and runtime boundaries

The supported production profile is explicit and validated using resolved configuration, including cached settings:

- Valid production environment, disabled debug, compatible current/previous encryption keys and an absolute HTTPS application URL.
- Explicit trusted proxy and host settings, verified HTTPS URL generation and HSTS policy handling.
- Encrypted database-backed sessions, secure host-only cookies, bounded lifetime and CSRF origin/token protection.
- MySQL/InnoDB connection policy, remote certificate verification, shared database cache and rate limiter isolation.
- Guarded persistent queue workers and scheduler maintenance with verified failure handling and timeout/overlap policies.
- Dedicated private filesystem roots, authorization, canonical path checks, transactional mutation/cleanup coordination and prevention of generic signed serving.

### Exception responses and operational logs

The production exception handler prevents raw diagnostic payloads and debug rendering in ordinary error responses, while retaining established status and validation/authentication contracts. The managed logging boundary uses allowlisted messages, bounded severity/context, skips custom exception reporters/context in production, and sanitizes Monolog record output before formatting. It contains recursive writes, listener exceptions and failed transports; the default emergency file is `storage/logs/emergency.log` with restricted file permissions where supported.

This privacy boundary applies to managed application channels. Direct I/O, independent third-party logging, handler-specific behavior after the managed Monolog boundary, operating-system and infrastructure logs require independent configuration, access control and monitoring. Database audit records remain a separate minimized business history.

### Deployment verification and CI

`security:check-production --require-production` validates the supported resolved configuration without contacting live backends. `security:verify-deployment` additionally verifies readable nonempty configuration/route/event cache artifacts, rejects a Vite hot file and validates a bounded production manifest, required entrypoints and referenced local asset files. A valid empty generated JavaScript bundle is supported; missing files, unsafe links and malformed references are rejected.

The release command is read-only and reports fixed labels rather than values or paths. It is not a content attestation or proof of cache freshness, actual service connectivity, infrastructure permissions, or deployment success.

CI uses synthetic profiles and isolated cache paths; it verifies real config/route/event/Blade cache generation, cached runtime behavior, built release assets, rejection of an incomplete release, and disposable SQLite migrations with no pending migrations. The dedicated MySQL and Linux worker/Chromium workflows verify their own isolated integration scenarios on pull requests.

On December 28, 2026, post-merge [Laravel CI run #244](https://github.com/sasirubandara/student-management-system/actions/runs/52261825547) verified main commit `865623b` after the squash merge of [PR #82](https://github.com/sasirubandara/student-management-system/pull/82), closing Issue #81. The earlier [run #241](https://github.com/sasirubandara/student-management-system/actions/runs/52259226247) is retained as the pre-merge implementation checkpoint:

| Check | Verified result |
| --- | --- |
| Full Pest suite | 4,475 passed; 25,887 assertions; 93.13 s |
| Production deployment verification | 45 focused cases passed |
| Diagnostic confidentiality | 50 focused cases passed |
| Laravel Pint and Composer validation/platform checks | Passed |
| Composer audit and npm audit | No known vulnerabilities reported by the tools |
| Production Vite build and cached release/Blade/migration checks | Passed |

See [Production Deployment Readiness](production-deployment.md) for the operator checklist, infrastructure responsibilities, secret rotation, release commands, backup/restore and rollback limitations. These results establish an application and isolated CI checkpoint, not a live production installation or formal security certification.

## Final Security, Privacy and Dependency Assurance

### Validation recovery privacy

In production, ordinary web validation redirects restore only named form values from the request body. The policy is specific to the named route and explicitly rebuilds supported attendance, examination, subject and report filter arrays. Unrecognized routes, read requests, query parameters, credential fields, CSRF tokens, arbitrary nested keys, file uploads and unsupported values are excluded. Only scalar values or null are restored, subject to an 8 KiB individual string limit, a conservative 64 KiB aggregate representation budget and at most 1,000 numeric row indices per supported list. Values beyond these limits are omitted rather than truncated. Forms may require re-entry of omitted values; intentionally retained academic and contact fields remain personal data and depend on the existing encrypted production session configuration.

Validation redirects are restricted to approved HTTPS application authorities, using the existing transport URL policy. Invalid destinations fall back to the login or authenticated dashboard route. The validation errors remain available using the server-selected error bag; JSON responses and non-production validation behavior are unchanged.

### Repository and release privacy

`python3 scripts/security/check_tracked_files.py` checks the committed HEAD tree, including file paths, file types, known runtime and export artifacts, populated secret settings in the two root environment templates, registry credential directives, and selected high-confidence credential signatures. It fails closed on unsupported entries or scan limits and reports fixed finding categories and counts, without printing file contents or matched secrets. The release build executes this gate before creating the package; the archive verifier independently rejects additional runtime artifact patterns outside bundled vendor dependencies.

The scan is a preventive repository policy, not general secret or personal-data detection. It does not scan Git history, untracked files, remote systems, arbitrary credential formats, or licensed dependency internals. Verify suspected findings privately; revoke and rotate exposed credentials immediately and assess any historical exposure before rewriting history. Use synthetic test data and do not commit production records, backups, environment files or secrets.

### Locked dependencies and workflow integrity

The Security and Dependency Assurance workflow runs for pull requests to main, main pushes, weekly and manually. It validates the Composer manifest and lock, audits the locked PHP, frontend and browser-test dependency trees (including development dependencies), and checks that manifests are unchanged. It does not execute package installation scripts or automatically update dependencies. Existing build and integration workflows continue to exercise installed dependencies. CI uses read-only repository permissions, non-persistent checkout credentials and direct action references pinned to reviewed commit SHAs.

Review scheduled audit results, investigate both advisories and audit-service errors, update affected locks through a tested pull request, and review action pin updates separately. Passing audits indicate no findings reported by the participating registries at the time of execution; they are not a guarantee against undisclosed flaws, compromised transitive tooling or all supply-chain risk.

See [Security Policy](../SECURITY.md) for vulnerability reporting. No production systems or real student data are needed for these verification steps.

## Further Security Improvements

The planned implementation of HTTP security headers, authentication and session lifecycle protection, authorization and resource access control, and input validation and file security hardening is complete.

Remaining priorities include:

- Monitor token cleanup and review authentication limits against real deployment traffic.
- Review audit retention and monitoring policies against the actual deployment environment.
- Review scheduled locked dependency audits, maintain action pins and continue security regression verification.
- Target-environment deployment validation, operational monitoring, supervised workers and independently rehearsed backup/restore.
- Continued browser compatibility and database concurrency verification.

Operational file security, malware scanning requirements, infrastructure-level resource controls, and production monitoring remain subject to deployment-specific assessment.

Each improvement should be evaluated against the existing architecture and verified through focused regression testing.
