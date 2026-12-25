// R16UX-09: behaviour of three assets/admin.js paths that only had markup
// tests: the "Generate secret" button (R5SEC-13), the data-asc-confirm
// submit gate (UX-24) and the Administrator-row toggle (R5UX-26). Runs
// against a minimal fake DOM (no deps), like admin-perm-bulk.test.mjs.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SRC = readFileSync(new URL('../../assets/admin.js', import.meta.url), 'utf8');
const ALPHABET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

function attrHolder(initial = {}) {
	const attrs = { ...initial };
	return {
		attrs,
		getAttribute: (k) => (k in attrs ? attrs[k] : null),
		setAttribute: (k, v) => { attrs[k] = String(v); },
		removeAttribute: (k) => { delete attrs[k]; },
		hasAttribute: (k) => k in attrs,
	};
}

/**
 * Loads admin.js into a fresh context.
 *
 * @param {object}   opts
 * @param {Function} [opts.getRandomValues] Fake crypto source; omit for none.
 * @param {Function} [opts.confirm]         Fake window.confirm.
 * @param {object}   [opts.byId]            Elements returned by getElementById.
 * @param {object}   [opts.bySelector]      Elements returned by querySelector.
 * @param {object}   [opts.allBySelector]   Lists returned by querySelectorAll.
 */
function load(opts = {}) {
	const listeners = {};
	const byId = opts.byId || {};
	const bySelector = opts.bySelector || {};
	const allBySelector = opts.allBySelector || {};
	const document = {
		addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
		querySelector: (sel) => bySelector[sel] || null,
		querySelectorAll: (sel) => allBySelector[sel] || [],
		getElementById: (id) => byId[id] || null,
		createElement: (tag) => ({ tagName: tag.toUpperCase() }),
	};
	const window = { aiSiteConnectorAdmin: {} };
	if (opts.getRandomValues) window.crypto = { getRandomValues: opts.getRandomValues };
	if (opts.confirm) window.confirm = opts.confirm;
	const timers = [];
	vm.runInNewContext(SRC, {
		window,
		document,
		navigator: {},
		setTimeout(fn) { timers.push(fn); return timers.length; },
		clearTimeout() {},
		console,
	});
	function fire(type, target) {
		let prevented = false;
		const e = { target, preventDefault() { prevented = true; } };
		(listeners[type] || []).forEach((fn) => fn(e));
		return prevented;
	}
	return { fire, timers, window };
}

/* ---------- Generate secret ---------- */

function secretFixture(getRandomValues) {
	const status = { textContent: '', getAttribute: (k) => (k === 'role' ? 'status' : null) };
	const field = {
		...attrHolder(),
		type: 'password',
		value: '',
		focused: 0,
		selected: 0,
		focus() { this.focused++; },
		select() { this.selected++; },
	};
	const btn = {
		...attrHolder({ 'data-asc-generate-secret': 'asc_webhook_secret' }),
		hidden: true,
		nextElementSibling: status,
		closest: (sel) => (sel === '[data-asc-generate-secret]' ? btn : null),
	};
	const env = load({
		getRandomValues,
		byId: { asc_webhook_secret: field },
		allBySelector: { '[data-asc-generate-secret]': [btn] },
	});
	return { ...env, btn, field, status };
}

// Fills each buffer from a fixed byte stream, then from a filler byte.
function streamSource(bytes, filler = 0) {
	let pos = 0;
	const calls = [];
	const fn = (buf) => {
		calls.push(buf.length);
		for (let i = 0; i < buf.length; i++) {
			buf[i] = pos < bytes.length ? bytes[pos++] : filler;
		}
		return buf;
	};
	fn.calls = calls;
	return fn;
}

test('Generate secret button is revealed only when Web Crypto exists', () => {
	const withCrypto = secretFixture(streamSource([]));
	withCrypto.fire('DOMContentLoaded', {});
	assert.equal(withCrypto.btn.hidden, false);

	const without = secretFixture(undefined);
	without.fire('DOMContentLoaded', {});
	assert.equal(without.btn.hidden, true, 'no weak fallback without crypto');
	const prevented = without.fire('click', without.btn);
	assert.equal(prevented, true);
	assert.equal(without.field.value, '', 'no secret generated without crypto');
	assert.equal(without.field.type, 'password');
});

test('Generate secret fills 64 chars from the alphanumeric alphabet and reveals the field', () => {
	const f = secretFixture((buf) => {
		for (let i = 0; i < buf.length; i++) buf[i] = Math.floor(Math.random() * 256);
		return buf;
	});
	const prevented = f.fire('click', f.btn);
	assert.equal(prevented, true);
	assert.equal(f.field.value.length, 64);
	assert.match(f.field.value, /^[A-Za-z0-9]{64}$/);
	assert.equal(f.field.type, 'text', 'field revealed so the admin can copy it');
	assert.equal(f.field.focused, 1);
	assert.equal(f.field.selected, 1);
	f.timers.forEach((fn) => fn());
	assert.match(f.status.textContent, /new secret was generated/);
});

test('Generate secret maps byte b to alphabet[b % 62] and covers the whole alphabet', () => {
	// 0..247 is exactly four passes over the 62-char alphabet.
	const bytes = [];
	for (let b = 0; b < 64; b++) bytes.push(b);
	const f = secretFixture(streamSource(bytes));
	f.fire('click', f.btn);
	const expected = bytes.map((b) => ALPHABET.charAt(b % 62)).join('');
	assert.equal(f.field.value, expected);
	assert.equal(new Set(f.field.value.slice(0, 62)).size, 62, 'all 62 symbols reachable');
});

test('Generate secret rejects bytes >= 248 (no modulo bias)', () => {
	// Interleave every rejected value 248..255 with accepted ones; 247 is the
	// last accepted byte and must still map to alphabet[247 % 62].
	const accepted = [];
	for (let i = 0; i < 64; i++) accepted.push((i * 37 + 247) % 248);
	const stream = [];
	accepted.forEach((b, i) => {
		stream.push(248 + (i % 8));
		stream.push(b);
	});
	const f = secretFixture(streamSource(stream));
	f.fire('click', f.btn);
	assert.equal(f.field.value, accepted.map((b) => ALPHABET.charAt(b % 62)).join(''));
});

test('Generate secret keeps drawing until 64 accepted bytes when a whole buffer is rejected', () => {
	const src = streamSource(new Array(128).fill(255), 5);
	const f = secretFixture(src);
	f.fire('click', f.btn);
	assert.equal(f.field.value, ALPHABET.charAt(5).repeat(64));
	assert.ok(src.calls.length >= 2, 'a fully rejected buffer triggers another draw');
});

/* ---------- data-asc-confirm submit gate ---------- */

// A form with the child-input lookups the gate uses (R20UX-05).
function confirmForm(attrs) {
	const children = [];
	return {
		...attrHolder(attrs),
		children,
		querySelector: (sel) => children.find((c) => sel === `input[name="${c.name}"]`) || null,
		appendChild(el) { children.push(el); return el; },
	};
}

function confirmFixture(answer) {
	const asked = [];
	const env = load({ confirm: (q) => { asked.push(q); return answer; } });
	return { ...env, asked };
}

test('confirm gate: cancel prevents the destructive submit', () => {
	const f = confirmFixture(false);
	const form = confirmForm({ 'data-asc-confirm': 'Revoke this key?' });
	assert.equal(f.fire('submit', form), true);
	assert.deepEqual(f.asked, ['Revoke this key?']);
	assert.deepEqual(form.children, [], 'no confirmed flag when the dialog is cancelled');
});

test('confirm gate: OK lets the submit through', () => {
	const f = confirmFixture(true);
	const form = confirmForm({ 'data-asc-confirm': 'Rotate this key?' });
	assert.equal(f.fire('submit', form), false);
	assert.deepEqual(f.asked, ['Rotate this key?']);
});

test('confirm gate: OK adds confirmed=1 once so the handler skips its no-JS confirmation page (R20UX-05)', () => {
	const f = confirmFixture(true);
	const form = confirmForm({ 'data-asc-confirm': 'Revoke this key?' });
	f.fire('submit', form);
	f.fire('submit', form);
	assert.equal(form.children.length, 1, 'one flag, even after a second submit');
	assert.equal(form.children[0].type, 'hidden');
	assert.equal(form.children[0].name, 'ai_site_connector_confirmed');
	assert.equal(form.children[0].value, '1');
});

test('confirm gate: forms without data-asc-confirm submit without asking', () => {
	const f = confirmFixture(false);
	assert.equal(f.fire('submit', attrHolder()), false);
	assert.equal(f.fire('submit', attrHolder({ 'data-asc-confirm': '' })), false);
	assert.deepEqual(f.asked, []);
});

/* ---------- Administrator-row toggle ---------- */

function roleFixture(role) {
	const select = {
		value: role,
		matches: (sel) => sel === '[data-asc-role]',
	};
	const warnRow = { hidden: false };
	const phrase = { ...attrHolder(), value: '' };
	const env = load({
		bySelector: { '[data-asc-role]': select },
		byId: { 'asc-admin-warn-row': warnRow, ai_admin_confirm: phrase },
	});
	return { ...env, select, warnRow, phrase };
}

test('role toggle: non-admin role hides the row on load', () => {
	const f = roleFixture('editor');
	f.fire('DOMContentLoaded', {});
	assert.equal(f.warnRow.hidden, true);
	assert.equal(f.phrase.hasAttribute('required'), false);
});

test('role toggle: choosing Administrator shows the row and requires the phrase', () => {
	const f = roleFixture('editor');
	f.fire('DOMContentLoaded', {});
	f.select.value = 'administrator';
	f.fire('change', f.select);
	assert.equal(f.warnRow.hidden, false);
	assert.equal(f.phrase.getAttribute('required'), 'required');
});

test('role toggle: leaving Administrator drops required and clears the typed phrase', () => {
	const f = roleFixture('administrator');
	f.fire('DOMContentLoaded', {});
	assert.equal(f.phrase.hasAttribute('required'), true);
	f.phrase.value = 'TEST_FAKE_PHRASE';
	f.select.value = 'author';
	f.fire('change', f.select);
	assert.equal(f.warnRow.hidden, true);
	assert.equal(f.phrase.hasAttribute('required'), false);
	assert.equal(f.phrase.value, '', 'phrase cleared so it is not submitted for a non-admin key');
});

test('role toggle: change events from other fields are ignored', () => {
	const f = roleFixture('administrator');
	f.fire('DOMContentLoaded', {});
	f.select.value = 'editor';
	f.fire('change', { matches: () => false });
	assert.equal(f.warnRow.hidden, false, 'only [data-asc-role] changes resync the row');
});

test('R21UX-02: Generate secret unticks "Remove the stored secret"', () => {
	const clearBox = { checked: true };
	const field = { ...attrHolder(), id: 'webhook_secret', type: 'password', value: '', focus() {}, select() {} };
	const status = { textContent: '', getAttribute: (k) => (k === 'role' ? 'status' : null) };
	const btn = {
		...attrHolder({ 'data-asc-generate-secret': 'webhook_secret' }),
		hidden: false,
		nextElementSibling: status,
		closest: (sel) => (sel === '[data-asc-generate-secret]' ? btn : null),
	};
	const env = load({
		getRandomValues: streamSource([], 1),
		byId: { webhook_secret: field, webhook_secret_clear: clearBox },
	});
	env.fire('click', btn);
	assert.equal(field.value.length, 64);
	assert.equal(clearBox.checked, false, 'a generated secret is saved, not discarded by Remove');
});

test('R32UX-01: Generate secret clears aria-invalid and the stale "not saved" description before focusing', () => {
	const status = { textContent: '', getAttribute: (k) => (k === 'role' ? 'status' : null) };
	const seenAtFocus = [];
	const field = {
		...attrHolder({
			'aria-invalid': 'true',
			'aria-describedby': 'webhook_secret_dropped webhook_secret_desc webhook_secret_rule',
		}),
		id: 'webhook_secret',
		type: 'password',
		value: '',
		focus() { seenAtFocus.push({ ...this.attrs }); },
		select() {},
	};
	const btn = {
		...attrHolder({ 'data-asc-generate-secret': 'webhook_secret' }),
		hidden: false,
		nextElementSibling: status,
		closest: (sel) => (sel === '[data-asc-generate-secret]' ? btn : null),
	};
	const env = load({ getRandomValues: streamSource([], 1), byId: { webhook_secret: field } });
	env.fire('click', btn);
	assert.equal(field.value.length, 64);
	assert.equal(field.hasAttribute('aria-invalid'), false, 'a generated secret is not announced as invalid');
	assert.equal(field.getAttribute('aria-describedby'), 'webhook_secret_desc webhook_secret_rule');
	assert.equal(seenAtFocus.length, 1);
	assert.equal('aria-invalid' in seenAtFocus[0], false, 'flag is gone before focus moves to the field');
	assert.ok(!seenAtFocus[0]['aria-describedby'].includes('webhook_secret_dropped'));
});

test('R32UX-01: Generate secret drops aria-describedby when the stale notice was its only target', () => {
	const status = { textContent: '', getAttribute: (k) => (k === 'role' ? 'status' : null) };
	const field = {
		...attrHolder({ 'aria-invalid': 'true', 'aria-describedby': 'webhook_secret_dropped' }),
		id: 'webhook_secret', type: 'password', value: '', focus() {}, select() {},
	};
	const btn = {
		...attrHolder({ 'data-asc-generate-secret': 'webhook_secret' }),
		hidden: false,
		nextElementSibling: status,
		closest: (sel) => (sel === '[data-asc-generate-secret]' ? btn : null),
	};
	const env = load({ getRandomValues: streamSource([], 1), byId: { webhook_secret: field } });
	env.fire('click', btn);
	assert.equal(field.hasAttribute('aria-describedby'), false);
	assert.equal(field.hasAttribute('aria-invalid'), false);
});
