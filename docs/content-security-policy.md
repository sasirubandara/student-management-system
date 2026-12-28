# Controlled Content Security Policy

Issue #85 introduces an opt-in, fixed enforcement policy for browser HTML; deployment activation is not part of this change. The baseline after PR #84 was 4,586 tests and 26,168 assertions.

## Resource inventory and migration

All committed Blade templates were examined, and a regression test checks interactive templates for inline script/style blocks and event/style attributes. Three isolated server PDF templates retain their embedded styles; exported binary bytes and attachment responses are outside HTML enforcement.

| Resource | Treatment |
| --- | --- |
| Teaching assignment create/edit | Shared Vite subject filter; class-specific options and initial selections retained |
| Destructive forms | External submit confirmation; native associated attendance delete button retains CSRF and server authorization |
| Attendance, examination and student reports | External print listener |
| Dashboard distribution charts | Validated numeric CSSOM widths; accessible legends remain available without JS |
| Export Center | External polling module; same-origin URL validation, no redirect following, bounded duration/backoff and text-safe updates |
| Welcome | Existing fallback stylesheet served from a same-origin static file; removed inline font directive, system font fallback remains available |
| Vite CSS/JS | Same-origin production build; development HMR is not part of the enforcement profile |
| Server-generated PDFs | No interactive HTML enforcement; existing independent PDF integration tests |

## Configuration

```dotenv
SECURITY_CSP_ENFORCE_ENABLED=false
# SECURITY_CSP_REPORT_ONLY="default-src 'self'; object-src 'none'; base-uri 'self'"
```

Enforcement requires the resolved boolean true. Report-only is independently optional; invalid types, non-printable ASCII and values exceeding 4096 bytes are omitted, and production preflight reports fixed labels. This legacy setting is an operator policy, not an untrusted request input. Do not add reporting destinations without a privacy review.

Fixed enforcement profile:

```
default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'; frame-src 'none'
```

No wildcard or blanket inline/eval exemptions. The policy is applied to non-redirect, non-stream, non-attachment HTML including confidential production error HTML; JSON and binary downloads retain the existing security header baseline. Same-origin hosting must not expose executable untrusted uploads; private documents must continue to be served under their established authorization and download rules.

## Verification

The focused Pest suite exercises configuration, HTML and non-HTML boundaries, confidential errors and the Blade source inventory. Laravel CI includes a real Chromium browser check against a production-built asset bundle and a separate synthetic SQLite fixture, using configuration cached before serving. It tests login, navigation, filtering, confirmation cancellation, printing, polling requests and blocking injected inline code. The existing application and integration suites remain necessary. No student data or production endpoints are used.

## Deployment activation and rollback

1. Build and deploy all assets; remove the Vite hot file and confirm the same-origin manifest and CSS/JS resources, TLS and reverse proxy configuration.
2. Use report-only evaluation in a disposable deployment environment; test each role and actual browser, institutional resource and report workflow. Do not collect private URLs or student details in reporting systems.
3. Only after deployment-owner approval, set `SECURITY_CSP_ENFORCE_ENABLED=true`, run the production preflight, rebuild the config cache and restart relevant long-running processes. Confirm the resulting header on the actual hostname and application pages.
4. If incompatible, set the flag to false, rebuild the config cache and restart processes. Keep the existing HSTS, private caching and other security policies unchanged.

No production system was accessed or enabled during engineering verification. Live origin compatibility, external proxy-generated errors, browser/device coverage and deployment-specific policy changes require separate validation.
