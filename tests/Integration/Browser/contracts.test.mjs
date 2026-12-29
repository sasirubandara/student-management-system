import assert from 'node:assert/strict';
import test from 'node:test';
import { engines, fixtureEnvironment, sameOrigin, summarizeAxe } from './contracts.mjs';

test('only the exact isolated origin is accepted', () => {
    const origin = 'http://127.0.0.1:12345';
    assert.equal(sameOrigin(origin + '/students', origin), true);
    for (const target of ['http://127.0.0.1:12346', 'https://example.test', 'http://user:secret@127.0.0.1:12345', 'file:///tmp/test', 'invalid']) {
        assert.equal(sameOrigin(target, origin), false);
    }
});

test('aggregate accessibility diagnostics exclude DOM and private values', () => {
    const summary = summarizeAxe({
        passes: [{}],
        incomplete: [{ id: 'review', nodes: [{ html: 'private', target: ['private'] }] }],
        violations: [{ id: 'label', impact: 'serious', nodes: [{ html: 'private' }] }],
    });
    assert.deepEqual(summary, {
        passes: 1, incomplete: [{ rule: 'review', nodes: 1 }],
        violations: [{ rule: 'label', impact: 'serious', nodes: 1 }],
    });
    assert.equal(JSON.stringify(summary).includes('private'), false);
});

test('fixture environment excludes inherited credentials and paths', () => {
    const env = fixtureEnvironment('/tmp/sms-browser-test', 'http://127.0.0.1:12345', 'nonce', 'synthetic', {
        PATH: '/bin', DB_PASSWORD: 'private', DB_URL: 'private', APP_KEY: 'private',
        APP_CONFIG_CACHE: '/production/config', AWS_SECRET_ACCESS_KEY: 'private', HTTP_PROXY: 'private',
    });
    assert.equal(env.DB_CONNECTION, 'sqlite');
    assert.equal(env.DB_DATABASE, '/tmp/sms-browser-test/fixture.sqlite');
    assert.equal(env.APP_CONFIG_CACHE, '/tmp/sms-browser-test/config.php');
    assert.equal(env.DB_URL, '');
    assert.notEqual(env.APP_KEY, 'private');
    for (const key of ['DB_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'HTTP_PROXY']) assert.equal(key in env, false);
});

test('supported browsers are explicitly bounded', () => {
    assert.deepEqual(engines, ['chromium', 'firefox', 'webkit']);
});
