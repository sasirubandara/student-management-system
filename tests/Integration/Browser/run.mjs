import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { spawn, execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
import * as playwright from 'playwright-core';
import { engines, fixtureEnvironment, sameOrigin, summarizeAxe } from './contracts.mjs';

const fixture = dirname(fileURLToPath(import.meta.url));
const repository = resolve(fixture, '../../..');
const require = createRequire(import.meta.url);
const axeSource = await readFile(require.resolve('axe-core/axe.min.js'), 'utf8');
const [engine, output, ...extra] = process.argv.slice(2);

if (!engines.includes(engine) || !output || extra.length) {
    console.error('Usage: node run.mjs chromium|firefox|webkit output.json');
    process.exit(2);
}

const report = { schema_version: 1, browser: engine, version: null, checks: [], accessibility: [], layouts: [], page_errors: 0, blocked_external_requests: 0, passed: false };
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const root = await mkdtemp(join(tmpdir(), 'sms-browser-'));
const nonce = randomBytes(32).toString('hex');
const password = randomBytes(32).toString('hex');
let server;
let browser;
let origin;
let env;
let currentCheck = 'fixture-initialization';

async function check(name, action) {
    currentCheck = name;
    await action();
    report.checks.push({ name, passed: true });
    console.log('PASS: ' + name);
}

async function port() {
    const listener = createServer();
    listener.listen(0, '127.0.0.1');
    await once(listener, 'listening');
    const result = listener.address().port;
    await new Promise((resolve, reject) => listener.close(error => error ? reject(error) : resolve()));
    return result;
}

function php(command) {
    return execFileSync('php', [join(fixture, 'fixture.php'), command], {
        cwd: repository, env, stdio: command === 'verify' ? ['ignore', 'pipe', 'ignore'] : 'ignore', timeout: 120000,
    });
}

async function stop() {
    if (browser) await browser.close().catch(() => {});
    if (server?.pid) {
        try { process.kill(-server.pid, 'SIGTERM'); } catch {}
        if (server.exitCode === null && server.signalCode === null) {
            await Promise.race([once(server, 'exit'), sleep(3000)]);
        }
        try { process.kill(-server.pid, 'SIGKILL'); } catch {}
    }
    await rm(root, { recursive: true, force: true, maxRetries: 3 });
}

async function context() {
    const ctx = await browser.newContext({
        viewport: { width: 1440, height: 1000 },
        acceptDownloads: true, serviceWorkers: 'block',
        extraHTTPHeaders: { 'X-Browser-Fixture': nonce },
    });
    // Download navigations can use a separate browser network path; the
    // fixture cookie supplies the same random boundary without depending on
    // browser-specific extra-header handling.
    await ctx.addCookies([{ name: 'sms_browser_boundary', value: nonce, url: origin, httpOnly: true, sameSite: 'Strict' }]);
    await ctx.route('**/*', route => {
        if (sameOrigin(route.request().url(), origin)) {
            return route.continue({ headers: { ...route.request().headers(), 'x-browser-fixture': nonce } });
        }
        report.blocked_external_requests++;
        return route.abort();
    });
    const page = await ctx.newPage();
    page.setDefaultTimeout(15000);
    page.setDefaultNavigationTimeout(20000);
    page.on('pageerror', () => { report.page_errors++; });
    return { ctx, page };
}

async function visit(page, path, heading) {
    const response = await page.goto(origin + path, { waitUntil: 'domcontentloaded' });
    assert.equal(response.status(), 200);
    if (heading) await page.getByRole('heading', { name: heading, exact: true }).waitFor();
}

async function pathIs(page, path) {
    await page.waitForURL(url => url.origin === origin && url.pathname === path, { waitUntil: 'domcontentloaded' });
}

async function login(page, email, value = password) {
    await visit(page, '/login', 'Welcome Back');
    await page.getByLabel('Email Address', { exact: true }).fill(email);
    await page.getByLabel('Password', { exact: true }).fill(value);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
}

async function audit(page, name) {
    await page.evaluate(axeSource);
    const summary = await page.evaluate(async () => {
        const results = await window.axe.run(document, {
            runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] },
        });
        // Return aggregate rule identifiers only, not selectors, HTML or values.
        return {
            passes: results.passes.map(() => ({})),
            incomplete: results.incomplete.map(r => ({ id: r.id, nodes: r.nodes.map(() => ({})) })),
            violations: results.violations.map(r => ({ id: r.id, impact: r.impact, nodes: r.nodes.map(() => ({})) })),
        };
    });
    const result = summarizeAxe(summary);
    report.accessibility.push({ page: name, ...result });
    console.log('ACCESSIBILITY: ' + name + ' ' + JSON.stringify(result));
    assert.equal(result.violations.length, 0);
}

async function responsive(page, name, heading) {
    for (const width of [390, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.getByRole('heading', { name: heading, exact: true }).waitFor();
        const layout = await page.evaluate(() => ({
            viewport: window.innerWidth,
            width: document.documentElement.scrollWidth,
        }));
        report.layouts.push({ page: name, viewport: layout.viewport, document_width: layout.width });
        console.log('LAYOUT: ' + name + ' ' + layout.viewport + '/' + layout.width);
        // Horizontal scrolling is allowed inside named data-table regions, not the page.
        assert.ok(layout.width <= layout.viewport + 2, name + ' page has horizontal overflow');
    }
}

async function search(page, number) {
    await visit(page, '/students', 'Student Management');
    await page.getByLabel('Search students').fill(number);
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await page.waitForURL(url => url.searchParams.get('search') === number);
    return page.getByRole('row').filter({ hasText: number });
}

try {
    await writeFile(join(root, 'fixture.marker'), nonce, { mode: 0o600 });
    await writeFile(join(root, 'fixture.sqlite'), '', { mode: 0o600 });
    await writeFile(join(root, '.env'), '', { mode: 0o600 });
    for (const dir of ['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs']) {
        await mkdir(join(root, 'storage', dir), { recursive: true, mode: 0o700 });
    }
    const chosenPort = await port();
    origin = 'http://127.0.0.1:' + chosenPort;
    env = fixtureEnvironment(root, origin, nonce, password);
    php('seed');
    server = spawn('php', ['-S', '127.0.0.1:' + chosenPort, '-t', join(repository, 'public'), join(fixture, 'router.php')], {
        cwd: repository, env, stdio: 'ignore', detached: true,
    });
    let ready = false;
    for (let i = 0; i < 40; i++) {
        try {
            const response = await fetch(origin + '/__browser_fixture', {
                headers: { 'X-Browser-Fixture': nonce }, redirect: 'manual', signal: AbortSignal.timeout(1000),
            });
            if (response.status === 204 && response.headers.get('X-Browser-Fixture') === nonce) {
                ready = true;
                break;
            }
        } catch {}
        await sleep(250);
    }
    assert.equal(ready, true);
    browser = await playwright[engine].launch({ headless: true, timeout: 30000 });
    report.version = browser.version();
    report.checks.push({ name: currentCheck, passed: true });
    const { ctx, page } = await context();

    await check('guest-redirect-and-login-accessibility', async () => {
        await visit(page, '/dashboard', 'Welcome Back');
        await pathIs(page, '/login');
        await audit(page, 'login');
        await responsive(page, 'login', 'Welcome Back');
        // Autofocus starts at the email input; Tab reaches the password and checkbox.
        await page.getByLabel('Email Address', { exact: true }).focus();
        await page.keyboard.press('Tab');
        assert.equal(await page.getByLabel('Password', { exact: true }).evaluate(el => el === document.activeElement), true);
        const remember = page.getByLabel('Remember me');
        // WebKit's default tab preference skips some non-text controls.
        // Verify keyboard activation separately rather than assume that preference.
        if (engine === 'webkit') await remember.focus();
        else await page.keyboard.press('Tab');
        assert.equal(await remember.evaluate(el => el === document.activeElement), true);
        await page.keyboard.press('Space');
        assert.equal(await remember.isChecked(), true);
        await page.keyboard.press('Space');
        assert.equal(await remember.isChecked(), false);
    });

    await check('invalid-login-and-accessible-error', async () => {
        await login(page, 'browser-admin@example.test', 'incorrect-synthetic-password');
        const input = page.getByLabel('Email Address', { exact: true });
        await page.locator('#email-error').waitFor();
        assert.equal(await input.getAttribute('aria-invalid'), 'true');
        assert.equal(await input.getAttribute('aria-describedby'), 'email-error');
        await audit(page, 'login-error');
    });

    await check('admin-login-dashboard-and-keyboard-skip', async () => {
        await login(page, 'browser-admin@example.test');
        await pathIs(page, '/dashboard');
        await page.getByRole('heading', { name: 'Dashboard', exact: true }).waitFor();
        assert.equal(await page.getByRole('link', { name: 'Dashboard', exact: true }).getAttribute('aria-current'), 'page');
        const skip = page.getByRole('link', { name: 'Skip to main content', exact: true });
        if (engine === 'webkit') await skip.focus();
        else await page.keyboard.press('Tab');
        assert.equal(await skip.evaluate(el => el === document.activeElement), true);
        await page.keyboard.press('Enter');
        assert.equal(await page.locator('#main-content').evaluate(el => el === document.activeElement), true);
        await responsive(page, 'dashboard', 'Dashboard');
    });

    await check('student-validation-and-registration', async () => {
        await visit(page, '/students/create', 'Student Registration');
        await audit(page, 'student-registration');
        await responsive(page, 'student-registration', 'Student Registration');
        await page.getByLabel('Student Number').fill('E2E-EXISTING');
        await page.getByLabel('First Name').fill('Browser');
        await page.getByLabel('Last Name').fill('Student');
        await page.getByLabel('Enrollment Date').fill('2026-01-01');
        await page.getByRole('button', { name: 'Register Student', exact: true }).click();
        await page.locator('#student_number-error').waitFor();
        assert.equal(await page.getByLabel('Student Number').getAttribute('aria-invalid'), 'true');
        assert.equal(await page.getByLabel('Student Number').getAttribute('aria-describedby'), 'student_number-error');
        await page.getByRole('alert').filter({ hasText: 'Please correct' }).waitFor();
        await page.getByLabel('Student Number').fill('E2E-NEW');
        await page.getByRole('button', { name: 'Register Student', exact: true }).click();
        await page.getByText('Student registered successfully.').waitFor();
    });

    await check('student-search-edit-archive-restore', async () => {
        let row = await search(page, 'E2E-NEW');
        await row.waitFor();
        await audit(page, 'student-search');
        await responsive(page, 'student-search', 'Student Management');
        await row.getByRole('link', { name: 'View', exact: true }).click();
        await page.getByRole('heading', { name: 'Student Profile', exact: true }).waitFor();
        await page.getByRole('link', { name: 'Edit Student', exact: true }).click();
        await page.getByLabel('Last Name').fill('Updated');
        await page.getByRole('button', { name: /save|update/i }).click();
        await page.getByText('Student information updated successfully.').waitFor();
        row = await search(page, 'E2E-NEW');
        await row.getByText('Browser Updated').waitFor();
        await row.getByRole('link', { name: 'View', exact: true }).click();
        page.once('dialog', dialog => dialog.dismiss());
        await page.getByRole('button', { name: 'Archive Student' }).click();
        await page.getByRole('heading', { name: 'Student Profile', exact: true }).waitFor();
        page.once('dialog', dialog => dialog.accept());
        await page.getByRole('button', { name: 'Archive Student' }).click();
        await page.getByText('Student archived successfully.').waitFor();
        await visit(page, '/students/archived', 'Archived Students');
        const archived = page.getByRole('row').filter({ hasText: 'E2E-NEW' });
        await archived.waitFor();
        page.once('dialog', dialog => dialog.accept());
        await archived.getByRole('button', { name: 'Restore', exact: true }).click();
        await page.getByText('Student restored successfully.').waitFor();
        await (await search(page, 'E2E-NEW')).waitFor();
    });

    await check('attendance-marking-and-persisted-recovery', async () => {
        await visit(page, '/attendance-sessions', 'Attendance Management');
        await page.getByRole('link', { name: 'View', exact: true }).click();
        await page.getByRole('heading', { name: 'Attendance Session', exact: true }).waitFor();
        const field = page.locator('select[name="attendances[0][status]"]');
        await field.selectOption('late');
        await page.locator('input[name="attendances[0][remarks]"]').fill('Synthetic acceptance remark');
        await page.getByRole('button', { name: 'Save Attendance', exact: true }).click();
        await page.getByText('Student attendance saved successfully.').waitFor();
        await page.reload();
        assert.equal(await field.inputValue(), 'late');
        assert.equal(await page.locator('input[name="attendances[0][remarks]"]').inputValue(), 'Synthetic acceptance remark');
        await field.selectOption('present');
        await page.getByRole('button', { name: 'Save Attendance', exact: true }).click();
        await page.getByText('Student attendance saved successfully.').waitFor();
        assert.equal(await field.inputValue(), 'present');
    });

    await check('examination-creation-results-and-grade-persistence', async () => {
        await visit(page, '/examinations/create', 'Create Examination');
        await page.locator('#teaching_assignment_id').selectOption({ index: 1 });
        await page.locator('#title').fill('Synthetic Acceptance Examination');
        await page.locator('#exam_type').selectOption('quiz');
        await page.locator('#exam_date').fill('2026-02-02');
        await page.getByRole('button', { name: 'Create Examination', exact: true }).click();
        await page.getByText('Examination created successfully.').waitFor();
        await page.getByRole('heading', { name: 'Synthetic Acceptance Examination', exact: true }).waitFor();
        const marks = page.locator('input[name="results[0][marks_obtained]"]');
        await marks.fill('82');
        await page.getByRole('button', { name: 'Save Examination Results', exact: true }).click();
        await page.getByText('Examination results saved successfully.').waitFor();
        await page.reload();
        assert.equal(Number(await marks.inputValue()), 82);
        await page.getByRole('row').filter({ hasText: 'E2E-EXISTING' }).filter({ hasText: 'Passed' }).waitFor();
        await marks.fill('30');
        await page.getByRole('button', { name: 'Save Examination Results', exact: true }).click();
        await page.getByText('Examination results saved successfully.').waitFor();
        await page.getByRole('row').filter({ hasText: 'E2E-EXISTING' }).filter({ hasText: 'Failed' }).waitFor();
        assert.equal(Number(await marks.inputValue()), 30);
    });

    let exportPath;
    await check('export-queue-polling-and-rate-limit-feedback', async () => {
        await visit(page, '/reports/attendance', 'Attendance Reports');
        const statusRoute = url => url.origin === origin && /^\/reports\/exports\/[a-f0-9-]{36}$/.test(url.pathname);
        await page.route(statusRoute, route => route.fulfill({ status: 429, contentType: 'application/json', body: '{}' }));
        await page.getByRole('button', { name: 'Generate Excel in Background', exact: true }).click();
        await pathIs(page, '/reports/exports');
        await page.getByText('Your report export has been queued successfully.').waitFor();
        const row = page.locator('[data-export-row]');
        await row.getByText('Waiting for processing').waitFor();
        assert.equal(await row.locator('[data-export-download]').getByRole('link').count(), 0);
        await page.getByText('Status checks were temporarily limited. Refresh later.').waitFor();
        exportPath = new URL(await row.getAttribute('data-status-url')).pathname;
        assert.match(exportPath, /^\/reports\/exports\/[a-f0-9-]{36}$/);
        await page.unroute(statusRoute);
        await page.getByRole('link', { name: 'Refresh now', exact: true }).click();
        await row.getByText('Waiting for processing').waitFor();
        await audit(page, 'export-pending');
        await responsive(page, 'export-pending', 'Academic Report Export Center');
    });

    await check('real-export-worker-and-private-download', async () => {
        php('worker');
        const cliProbe = JSON.parse(php('verify').toString('utf8'));
        const httpProbe = await fetch(origin + '/__browser_fixture_export_probe', {
            headers: { 'X-Browser-Fixture': nonce }, redirect: 'manual', signal: AbortSignal.timeout(5000),
        });
        const httpResult = await httpProbe.json();
        console.log('PRIVATE FILE CHECK: ' + JSON.stringify({ cli: cliProbe, http: httpResult }));
        assert.ok(Object.values(cliProbe).every(value => value === true));
        assert.ok(Object.values(httpResult).every(value => value === true));
        const row = page.locator('[data-export-row]');
        await row.getByText('Ready to download').waitFor({ timeout: 25000 });
        const link = row.getByRole('link', { name: 'Download attendance report as XLSX' });
        await link.waitFor();
        assert.equal(await row.locator('.export-center-status').getAttribute('role'), 'status');
        assert.equal(new URL(await link.getAttribute('href')).pathname, exportPath + '/download');
        // Validate the exact private attachment response from the authenticated
        // browser before checking the native download event.
        const response = await page.evaluate(async href => {
            const reply = await fetch(href, { credentials: 'same-origin', redirect: 'error', cache: 'no-store' });
            const length = Number(reply.headers.get('content-length'));
            const safeLength = Number.isFinite(length) && length > 1000 && length <= 2 * 1024 * 1024;
            const bytes = reply.ok && safeLength ? new Uint8Array(await reply.arrayBuffer()) : new Uint8Array();
            return {
                status: reply.status,
                attachment: (reply.headers.get('content-disposition') || '').includes('academic-attendance-report.xlsx'),
                mime: (reply.headers.get('content-type') || '').startsWith('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                confidential: (reply.headers.get('cache-control') || '').includes('no-store'),
                marker: reply.headers.has('x-browser-fixture'),
                zip: bytes.length === length && bytes[0] === 80 && bytes[1] === 75 && bytes[2] === 3 && bytes[3] === 4,
            };
        }, await link.getAttribute('href'));
        console.log('PRIVATE DOWNLOAD: ' + JSON.stringify(response));
        assert.deepEqual(response, { status: 200, attachment: true, mime: true, confidential: true, marker: true, zip: true });
        const [download] = await Promise.all([page.waitForEvent('download', { timeout: 30000 }), link.click()]);
        assert.equal(download.suggestedFilename(), 'academic-attendance-report.xlsx');
        const bytes = await readFile(await download.path());
        assert.ok(bytes.length > 1000);
        assert.equal(bytes.subarray(0, 4).toString('hex'), '504b0304');
        await download.delete();
        await audit(page, 'export-completed');
    });

    await check('staff-permissions-notifications-and-private-download-boundary', async () => {
        const staff = await context();
        try {
            await login(staff.page, 'browser-staff@example.test');
            await pathIs(staff.page, '/dashboard');
            assert.equal(await staff.page.getByRole('link', { name: 'Users', exact: true }).count(), 0);
            const denied = await staff.page.goto(origin + '/users');
            assert.equal(denied.status(), 403);
            const status = await staff.page.goto(origin + exportPath);
            assert.equal(status.status(), 404);
            const download = await staff.page.goto(origin + exportPath + '/download');
            assert.equal(download.status(), 404);
            await visit(staff.page, '/notifications', 'Notification Center');
            const card = staff.page.locator('.notification-card').filter({ hasText: 'New student registered' });
            await card.waitFor();
            await card.getByRole('button', { name: 'Mark as Read', exact: true }).click();
            await card.getByText('Read', { exact: true }).waitFor();
        } finally {
            await staff.ctx.close();
        }
    });

    await check('expired-export-is-unavailable', async () => {
        php('expire');
        await visit(page, '/reports/exports', 'Academic Report Export Center');
        const row = page.locator('[data-export-row]');
        await row.getByText('Expired', { exact: true }).waitFor();
        assert.equal(await row.locator('[data-export-download]').getByRole('link').count(), 0);
        const expired = await page.goto(origin + exportPath + '/download');
        assert.equal(expired.status(), 410);
    });

    await check('logout-and-protected-route-redirect', async () => {
        await visit(page, '/dashboard', 'Dashboard');
        await page.getByRole('button', { name: 'Logout', exact: true }).click();
        await pathIs(page, '/login');
        await page.getByRole('status').filter({ hasText: 'logged out' }).waitFor();
        await visit(page, '/students', 'Welcome Back');
        await pathIs(page, '/login');
        await ctx.close();
        assert.equal(report.page_errors, 0);
    });
    report.passed = true;
} catch (error) {
    const line = Number(error?.stack?.match(/run\.mjs:(\d+):\d+/)?.[1] || 0);
    report.checks.push({ name: currentCheck, passed: false, category: error?.name === 'AssertionError' ? 'assertion' : 'execution', line });
    console.error('FAIL: ' + currentCheck + ' (' + report.checks.at(-1).category + ', runner line ' + line + ')');
    process.exitCode = 1;
} finally {
    await stop();
    await writeFile(output, JSON.stringify(report, null, 2) + '\n', { flag: 'wx', mode: 0o600 });
}
