import { randomBytes } from 'node:crypto';
import { join } from 'node:path';

export const engines = ['chromium', 'firefox', 'webkit'];

export function sameOrigin(value, origin) {
    try {
        const url = new URL(value);
        return url.origin === origin && !url.username && !url.password;
    } catch {
        return false;
    }
}

export function summarizeAxe(results) {
    return {
        passes: results.passes.length,
        incomplete: results.incomplete.map(rule => ({ rule: rule.id, nodes: rule.nodes.length })),
        violations: results.violations.map(rule => ({ rule: rule.id, impact: rule.impact, nodes: rule.nodes.length })),
    };
}

export function fixtureEnvironment(root, origin, nonce, password, inherited = process.env) {
    const env = Object.fromEntries(['PATH', 'HOME', 'LANG', 'LC_ALL'].filter(key => inherited[key]).map(key => [key, inherited[key]]));
    return {
        ...env,
        APP_ENV: 'testing', APP_DEBUG: 'false', APP_URL: origin,
        APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
        DB_CONNECTION: 'sqlite', DB_DATABASE: join(root, 'fixture.sqlite'), DB_URL: '',
        CACHE_STORE: 'file', CACHE_LIMITER: 'file', SESSION_DRIVER: 'file',
        SESSION_COOKIE: 'sms_browser_fixture', SESSION_SECURE_COOKIE: 'false',
        QUEUE_CONNECTION: 'database', DB_QUEUE_AFTER_COMMIT: 'true',
        MAIL_MAILER: 'array', LOG_CHANNEL: 'single', LOG_LEVEL: 'error', BCRYPT_ROUNDS: '4',
        APP_CONFIG_CACHE: join(root, 'config.php'), APP_ROUTES_CACHE: join(root, 'routes.php'),
        APP_EVENTS_CACHE: join(root, 'events.php'), APP_PACKAGES_CACHE: join(root, 'packages.php'),
        APP_SERVICES_CACHE: join(root, 'services.php'), LARAVEL_STORAGE_PATH: join(root, 'storage'),
        VIEW_COMPILED_PATH: join(root, 'storage/framework/views'),
        BACKUP_ENABLED: 'false', BACKUP_SCHEDULE_ENABLED: 'false', OPERATIONS_MONITORING_ENABLED: 'false',
        BROWSER_FIXTURE_ROOT: root, BROWSER_FIXTURE_NONCE: nonce, BROWSER_FIXTURE_PASSWORD: password,
    };
}
