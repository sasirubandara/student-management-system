# Controlled Content Security Policy — architecture assessment

Issue #85 builds on the report-only CSP protection introduced earlier and the verified post-merge recovery checkpoint. No enforcement header or production environment change is introduced by this assessment.

## Verified baseline

- Main commit: `9993cfdbcc6c51be5faeb179b84c493118f63da6` (squash merge of PR #84).
- [Laravel CI #266](https://github.com/sasirubandara/student-management-system/actions/runs/52308458578): 4,586 tests, 26,168 assertions, no failures, 81.29 seconds.
- Existing response policy: `config/security.php` resolves optional `SECURITY_CSP_REPORT_ONLY`, and `SecurityHeaders::applyReportOnlyCsp` sets the report-only header if configured. `SecurityHeadersTest` asserts no enforcement header by default. Existing HSTS, transport trust, private caching, exception and download protections remain independent.

## Initial source inventory

This is a representative static assessment of committed source via repository search and directed file inspection, not an exhaustive audit of all rendered pages.

| Area | Observed dependency | Compatibility requirement |
| --- | --- | --- |
| Teaching assignment forms | Inline DOM-ready script in create/edit; filters subject options by selected class | Shared external module; preserve initial selection, hidden/disabled options and invalid/empty class states |
| Attendance session detail | Inline button event handler submits an associated delete attendance form | Preserve explicit form target, CSRF and method spoofing plus existing server authorization; prefer native form association |
| Academic reports | Inline print button handlers on attendance, examinations and student reports | External event listener; preserve printable content and user-triggered printing |
| Export Center | Inline DOM-ready polling, backoff/expiry, status/description and download link updates | External Vite module; maintain bounded requests, same-origin validated endpoints, existing authorization and text-safe DOM updates |
| Asset pipeline | `resources/js/app.js` is effectively empty; Vite entries include CSS and JS; Instrument Sans font integration | Verify production manifest, compiled CSS, actual served fonts and resource URLs; do not assume development HMR origin policy applies to production |
| Welcome / PDF | Embedded style blocks in welcome fallback and PDF templates | Distinguish interactive browser documents from server PDF generation; inventory actual fallback, report and print behavior |
| Security response handling | Header middleware also applies HSTS and sensitive cache rules; exception response paths participate | Preserve header/caching scope across public and private HTML, redirects, JSON, 4xx/5xx, streams and downloads |

Existing documentation also notes selected inline styles. Automated source and rendered-page inventory must establish their full location and behavior before enabling a restrictive style policy.

## Design boundaries for implementation

1. Keep report-only compatibility and introduce only an explicitly opted-in controlled policy profile; default deployment behavior remains unchanged.
2. Externalize interactive code and styles where possible. Avoid broad `unsafe-inline`, `unsafe-eval`, wildcard sources and untrusted policy/header injection. If a nonce is needed, generate it per response and verify isolation, caching and Vite compatibility. A nonce is not a remedy for inline event attributes.
3. Confirm actual compiled resources and origin requirements using a synthetic app and production asset build. Development HMR and real deployment origins require separately documented treatment.
4. Apply enforcement only to deliberately verified compatible response types. Distinguish HTML from JSON, redirects, private downloads, streams and PDF rendering. Preserve established exception and cache rules.
5. Test actual browser behavior under enforced and disabled modes: teaching form state, submit and print controls, export polling and expiry, login/navigation, asset/font loads, blocked inline execution, network restrictions and functional regressions. Keep browser diagnostics fixed/bounded; no private URLs, report bodies, credentials or actual student information.
6. No remote CSP reporting collection or live enforcement is authorized by this milestone. Deployment owner must validate TLS, origins, browser compatibility and real frontend resources, then explicitly authorize activation or rollback.

Reference: [MDN script-src directive](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy/script-src) for nonce/hash and source-expression behavior. Exact policy decisions and browser support will be verified in the subsequent stages.

## Next RED stage

Introduce focused tests for the configuration contract (disabled-by-default, explicit opt-in, supported profile, bounded validation, existing report-only compatibility and cached config safety). Do not activate enforcement before migrating frontend interactions and proving browser compatibility.
