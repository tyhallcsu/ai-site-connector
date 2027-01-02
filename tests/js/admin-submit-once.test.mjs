// R57UX-06: a form with data-asc-submit-once is sent once, run against a
// minimal fake DOM (no deps), like admin-perm-bulk.test.mjs.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SRC = readFileSync(new URL('../../assets/admin.js', import.meta.url), 'utf8');

function element(initial = {}) {
	const map = { ...initial };
	const classes = new Set();
	return {
		classes,
		textContent: '',
		getAttribute: (k) => (k in map ? map[k] : null),
		hasAttribute: (k) => k in map,
		setAttribute: (k, v) => { map[k] = String(v); },
		removeAttribute: (k) => { delete map[k]; },
		classList: { toggle(c, on) { if (on) classes.add(c); else classes.delete(c); } },
	};
}

function fixture(attrs = { 'data-asc-submit-once': 'Generating…' }, confirms = []) {
	const listeners = {};
	const windowListeners = {};
	const timers = [];
	const btn = element();
	const status = element();
	const form = element(attrs);
	form.appendChild = () => {};
	form.querySelector = (sel) => ({ 'button[type="submit"]': btn, '[role="status"]': status }[sel] || null);
	const document = {
		addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
		querySelectorAll(sel) {
			return sel === 'form[data-asc-submitting]' && form.getAttribute('data-asc-submitting') ? [form] : [];
		},
		querySelector() { return null; },
		getElementById() { return null; },
		createElement: () => element(),
	};
	const window = {
		aiSiteConnectorAdmin: {},
		confirm: () => confirms.shift(),
		addEventListener(type, fn) { (windowListeners[type] = windowListeners[type] || []).push(fn); },
	};
	vm.runInNewContext(SRC, {
		window, document, navigator: {}, console, clearTimeout() {},
		setTimeout(fn) { timers.push(fn); return timers.length; },
	});
	function submit(submitter = btn) {
		const e = { target: form, submitter, defaultPrevented: false, preventDefault() { e.defaultPrevented = true; } };
		(listeners.submit || []).forEach((fn) => fn(e));
		return !e.defaultPrevented;
	}
	const pageshow = (persisted) => (windowListeners.pageshow || []).forEach((fn) => fn({ persisted }));
	return { btn, status, form, timers, submit, pageshow };
}

test('the first submit goes through and shows progress, the second is blocked', () => {
	const f = fixture();
	assert.equal(f.submit(), true);
	assert.equal(f.btn.getAttribute('aria-disabled'), 'true');
	assert.ok(f.btn.classes.has('disabled'));
	assert.equal(f.status.textContent, 'Generating…');
	assert.equal(f.submit(), false);
});

test('a page restored by the Back button, or one never replaced, can submit again', () => {
	const f = fixture();
	f.submit();
	f.pageshow(false);
	assert.equal(f.submit(), false);
	f.pageshow(true);
	assert.equal(f.btn.getAttribute('aria-disabled'), null);
	assert.equal(f.status.textContent, '');
	assert.equal(f.submit(), true);
	f.timers.forEach((fn) => fn());
	assert.equal(f.submit(), true);
});

test('other forms are left alone', () => {
	const f = fixture({});
	assert.equal(f.submit(), true);
	assert.equal(f.submit(), true);
	assert.equal(f.btn.getAttribute('aria-disabled'), null);
});

// R62UX-02: Search users submits the Generate form but creates nothing.
test('a search leaves the main button and status alone and can be repeated', () => {
	const f = fixture();
	const search = element({ 'data-asc-submit-plain': '' });
	assert.equal(f.submit(search), true);
	assert.equal(f.form.getAttribute('data-asc-submitting'), null);
	assert.equal(f.btn.getAttribute('aria-disabled'), null);
	assert.ok(!f.btn.classes.has('disabled'));
	assert.equal(f.status.textContent, '');
	assert.equal(f.timers.length, 0);
	assert.equal(f.submit(search), true);
	assert.equal(f.submit(), true);
	assert.equal(f.status.textContent, 'Generating…');
	// Leaving the page now would lose the password that is being created.
	assert.equal(f.submit(search), false);
});

test('a browser without event.submitter still sends the form once', () => {
	const f = fixture();
	assert.equal(f.submit(null), true);
	assert.equal(f.status.textContent, 'Generating…');
	assert.equal(f.submit(null), false);
});

test('Search users is marked as not the main action of the Generate form', () => {
	const php = readFileSync(new URL('../../includes/admin/class-admin-app-passwords.php', import.meta.url), 'utf8');
	assert.match(php, /USER_SEARCH_BUTTON \); \?>" value="1" formnovalidate data-asc-submit-plain</);
});

// R58UX-01: Rotate has both attributes.
test('a cancelled confirmation does not lock the form, an accepted one is sent once', () => {
	const f = fixture({ 'data-asc-confirm': 'Rotate?', 'data-asc-submit-once': 'Rotating…' }, [false, true, true]);
	assert.equal(f.submit(), false);
	assert.equal(f.btn.getAttribute('aria-disabled'), null);
	assert.equal(f.submit(), true);
	assert.equal(f.status.textContent, 'Rotating…');
	assert.equal(f.submit(), false);
});

test('the Rotate form is marked to be sent once', () => {
	const php = readFileSync(new URL('../../includes/admin/class-admin-app-passwords.php', import.meta.url), 'utf8');
	assert.match(php, /data-asc-confirm="[^\n]*rotate_confirm[^\n]*data-asc-submit-once="[^\n]*Rotating…/);
});

// R63UX-02: a repeat showed a false error or emailed everyone twice.
test('the Revoke and Send test digest forms are marked to be sent once and have a status', () => {
	for (const [file, action, text] of [
		['class-admin-app-passwords.php', 'ai_site_connector_revoke_password', 'Revoking…'],
		['class-admin-audit.php', 'ai_site_connector_send_test_digest', 'Sending…'],
	]) {
		const php = readFileSync(new URL(`../../includes/admin/${file}`, import.meta.url), 'utf8');
		const form = php.split('<form ').slice(1).map((f) => f.split('</form>')[0]).find((f) => f.includes(`value="${action}"`));
		assert.ok(form.includes(`data-asc-submit-once="<?php esc_attr_e( '${text}'`), action);
		assert.match(form, /role="status"/, action);
	}
});

// R61UX-02: both swap the plugin folder and can run for a long time.
test('the Update now and Rollback forms are marked to be sent once and have a status', () => {
	const php = readFileSync(new URL('../../includes/admin/class-admin-overview.php', import.meta.url), 'utf8');
	const forms = php.split('<form ').slice(1).map((f) => f.split('</form>')[0]);
	for (const [action, text] of [['ai_site_connector_run_update', 'Updating…'], ['ai_site_connector_rollback', 'Rolling back…']]) {
		const form = forms.find((f) => f.includes(`value="${action}"`));
		assert.ok(form.includes(`data-asc-submit-once="<?php esc_attr_e( '${text}'`), action);
		assert.match(form, /role="status"/, action);
	}
});
