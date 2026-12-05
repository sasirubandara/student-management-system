# Application Security

## Overview

The Student Management System incorporates application-level security controls to protect academic records, authenticated operations, private documents, academic report exports, and REST API access.

Security improvements are implemented incrementally, with automated regression testing and compatibility verification.

This document describes the HTTP security header architecture, configuration options, verification procedures, and known limitations.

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

The middleware applies configured headers without replacing response bodies, HTTP status codes, content types, attachment filenames, or response-specific caching directives.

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

Strict Content Security Policy enforcement is intentionally deferred.

The existing application uses:

- Vite-generated frontend assets.
- Inline JavaScript in selected application pages.
- Inline event handlers for forms and report printing.
- Inline styles for selected interface components.
- Embedded styles in academic report templates.
- Locally integrated fonts.

Introducing strict CSP enforcement without preparing these resources could disrupt existing functionality.

### Optional Report-Only Policy

An optional report-only policy can be configured through the environment:

```dotenv
SECURITY_CSP_REPORT_ONLY="default-src 'self'; object-src 'none'; base-uri 'self'"
```

This is an illustrative compatibility-evaluation policy, not a validated production enforcement policy.

When configured, the application sends the `Content-Security-Policy-Report-Only` header.

Report-only mode does not block resources. Server-side violation collection requires a separately configured reporting mechanism.

No enforced CSP header is introduced by this implementation.

Future CSP work should include frontend resource inventory, externalization or nonce-based handling of eligible inline scripts, browser compatibility testing, and controlled enforcement.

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
- Existing response-specific caching directives.

The middleware does not introduce blanket cache-control restrictions.

Sensitive response caching policies remain the responsibility of their respective application components and will receive further security review.

## Existing Application Security Controls

The HTTP security header implementation complements existing application mechanisms, including:

- Authentication and password hashing.
- Login and selected endpoint rate limiting.
- Role-based authorization through Laravel policies and Gates.
- Active-account enforcement.
- Session authentication and request forgery protection.
- Laravel Sanctum token authentication and token abilities.
- Private document and report export storage.
- CSV and XLSX formula-injection protection.
- Sensitive audit property filtering.

These controls are maintained independently of the HTTP security header configuration.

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

## Further Security Improvements

Planned security work includes continued authentication and session review, authorization regression coverage, input and file security review, REST API security, security logging and privacy improvements, automated dependency security checks, and production security configuration.

Each improvement should be evaluated against the existing architecture and verified through focused regression testing.