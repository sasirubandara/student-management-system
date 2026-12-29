# End-to-End Browser Testing, Accessibility and User Experience Assurance

## Scope

The separate Playwright browser integration suite exercises the actual Laravel application in Chromium, Firefox and WebKit. Each engine runs against its own disposable SQLite database, private storage, generated application key, random synthetic credentials and loopback-only PHP development server. Browser contexts represent an administrator and a staff user. The established Chromium CSP integration and Pest tests remain separate regression layers.

The suite verifies:

- Guest redirects, invalid login feedback, successful login, keyboard focus and skip navigation, logout and protected-route redirects.
- Student registration, duplicate-number validation, search, edit, archive confirmation/cancellation and restoration.
- Dashboard, registration, student list and Export Center responsive layout at phone, tablet and desktop viewport widths (390, 768 and 1440 CSS pixels).
- Attendance XLSX export creation via the UI, real pending status, controlled rate-limit feedback and refresh, real database queue processing, live completion and private browser download with XLSX signature validation, and expired-download rejection.
- Staff authorization, cross-owner status/download rejection and notification read-state changes.
- Automated axe-core WCAG 2.0/2.1 A/AA and WCAG 2.2 AA rule-tag checks on login (including error state), registration, student search and pending/completed Export Center pages. Any detected violation in those scanned states fails the suite; incomplete checks are reported for manual review.

The test uses one controlled synthetic HTTP 429 for the polling feedback scenario; generation, completion, downloads and authorization use actual application requests and the real report worker.

## Running locally

Use Linux or WSL, PHP 8.4, Node 24, Composer dependencies and the browser system libraries. Install the separately locked development-only dependencies; they are not included in production application assets.

```bash
composer install --no-interaction
npm ci
npm run build
npm ci --prefix tests/Integration/Browser --ignore-scripts
npm audit --prefix tests/Integration/Browser
node --test tests/Integration/Browser/contracts.test.mjs
tests/Integration/Browser/node_modules/.bin/playwright-core install --with-deps chromium firefox webkit
node tests/Integration/Browser/run.mjs chromium chromium-results.json
node tests/Integration/Browser/run.mjs firefox firefox-results.json
node tests/Integration/Browser/run.mjs webkit webkit-results.json
```

Output paths must not already exist. The runner accepts an engine and output filename only, never a remote base URL or user-supplied credentials. It creates an owner-only temporary fixture, migrates only an empty isolated database and verifies the server's random identity marker before navigation. Test browser requests are restricted to the exact loopback origin, with service workers blocked. The fixture routes and credentials are never added to the application routes. The process group, browser and fixture are cleaned up on normal completion or handled failure; an abrupt forced termination may require manual cleanup.

## UI accessibility improvements

Shared authenticated navigation includes a focusable skip link and a main content target on authenticated views, with visible focus indicators and current-page state for primary navigation. Login and student validation messages have explicit field associations and invalid states; operation feedback and Export Center changes expose status announcements without replacing the refresh link or repeatedly announcing unchanged states. Important scrollable tables expose keyboard-focusable named regions. Responsive navigation wraps, and selected muted text colors meet stronger contrast.

## CI verification and diagnostics

The End-to-End Browser and Accessibility Integration workflow runs the same suite for all three engines on pull requests, pushes to main and manual dispatch. The matrix fails on any workflow or detected accessibility regression. Each job produces an aggregate-only JSON report with browser version, named pass/fail checks, rule identifiers and counts, page-error count and external-request block count. No raw HTML, element selectors, screenshots, traces, request headers, session cookies, passwords, student information or downloaded report bytes are uploaded. Reports are retained for 14 days; use a local synthetic fixture for deeper investigation.

## Limitations and manual review

Passing automated checks does not establish complete WCAG 2.2 conformance, production deployment readiness or parity with every physical browser/device. WebKit is an engine test, not certification on Apple devices. Its default keyboard tab preference differs from Chromium and Firefox; the suite separately verifies explicit focus and activation of non-text controls in WebKit, and tests the natural Tab sequence in Chromium and Firefox. Test manual keyboard navigation, screen-reader announcements, zoom/reflow, contrast in all application states, text scaling, touch target usability and document accessibility on representative devices. Review axe incomplete rules rather than interpreting them as passes. Additional academic pages, unusual data distributions, print layouts and real production browser monitoring remain separate verification work. Never use real student or staff data for browser fixture testing.

Related: [Content Security Policy](content-security-policy.md), [Export Center](report-export-center.md), [Load Testing](load-testing.md) and [Application Performance](application-performance.md).

## Release acceptance scenarios

The browser workflow additionally verifies persisted attendance changes and the examination creation, marks entry, and passing/failing result transition across the three supported browser engines. These synthetic scenarios supplement the release artifact's MySQL acceptance rehearsal; see [Release Readiness and Acceptance](release-readiness.md). They do not replace manual academic policy or stakeholder review.
