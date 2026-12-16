/**
 * Unit test for the a11y login retry (R5UX-06). No browser: a fake page
 * records calls. Run with: node --test tests/a11y/login.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { login, LOGIN_TIMEOUT_MS, LOGIN_ATTEMPTS } from './login.mjs';

function fakePage({ failWaits = 0, loginError = '' } = {}) {
	const calls = [];
	let waits = 0;
	let url = 'about:blank';
	return {
		calls,
		url: () => url,
		title: async () => 'Log In',
		locator: () => ({
			count: async () => (loginError ? 1 : 0),
			first: () => ({ innerText: async () => loginError }),
		}),
		goto: async (target, opts) => { calls.push(['goto', target, opts.timeout]); url = target; },
		fill: async (selector, value) => { calls.push(['fill', selector, value]); },
		click: async (selector) => { calls.push(['click', selector]); },
		waitForURL: async (pattern, opts) => {
			calls.push(['waitForURL', String(pattern), opts.timeout]);
			waits++;
			if (waits <= failWaits) {
				throw new Error(`page.waitForURL: Timeout ${opts.timeout}ms exceeded.\n=== logs ===`);
			}
			url = 'http://127.0.0.1:8765/wp-admin/';
		},
	};
}

const credentials = { base: 'http://127.0.0.1:8765', user: 'admin', password: 'TEST_FAKE_PASSWORD' };

test('waits longer than the old 30 s default and retries once', () => {
	assert.ok(LOGIN_TIMEOUT_MS >= 60000);
	assert.equal(LOGIN_ATTEMPTS, 2);
});

test('signs in on the first attempt', async () => {
	const page = fakePage();
	await login(page, { ...credentials, log: () => {} });
	assert.equal(page.calls.filter((c) => c[0] === 'goto').length, 1);
	const wait = page.calls.find((c) => c[0] === 'waitForURL');
	assert.equal(wait[2], LOGIN_TIMEOUT_MS);
});

test('a slow first login is retried and succeeds', async () => {
	const page = fakePage({ failWaits: 1 });
	const logged = [];
	await login(page, { ...credentials, log: (m) => logged.push(m) });
	assert.equal(page.calls.filter((c) => c[0] === 'goto').length, 2);
	assert.equal(logged.length, 1);
	assert.match(logged[0], /attempt 1\/2 failed: page\.waitForURL: Timeout/);
	assert.match(logged[0], /url=http:\/\/127\.0\.0\.1:8765\/wp-login\.php/);
});

test('gives up after two attempts with diagnostics', async () => {
	const page = fakePage({ failWaits: 5, loginError: 'Error: The password you entered is incorrect.' });
	await assert.rejects(
		login(page, { ...credentials, log: () => {} }),
		(error) => {
			assert.match(error.message, /after 2 attempt\(s\)/);
			assert.match(error.message, /attempt 2\/2 failed/);
			assert.match(error.message, /title="Log In"/);
			assert.match(error.message, /login_error="Error: The password you entered is incorrect\."/);
			assert.doesNotMatch(error.message, /=== logs ===/);
			return true;
		},
	);
	assert.equal(page.calls.filter((c) => c[0] === 'waitForURL').length, 2);
});
