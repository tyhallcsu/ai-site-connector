// R5UX-25: behaviour of the Permissions tab "Enable all" / "Disable all"
// buttons in assets/admin.js, run against a minimal fake DOM (no deps).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SRC = readFileSync(new URL('../../assets/admin.js', import.meta.url), 'utf8');
const PERM_SELECTOR = 'input[type="checkbox"][name^="ai_site_connector_perms["]';

function box(name, { checked = false, disabled = false } = {}) {
	return { type: 'checkbox', name, checked, disabled };
}

function fixture() {
	const listeners = {};
	const status = { textContent: '' };
	const perms = [
		box('ai_site_connector_perms[read_content]', { checked: true }),
		box('ai_site_connector_perms[write_content]'),
		box('ai_site_connector_perms[reserved_tool]', { checked: false, disabled: true }),
	];
	const globals = [
		box('ai_site_connector_read_only_mode', { checked: true }),
		box('ai_site_connector_switches_cover_core', { checked: false }),
	];
	const form = {
		submitted: 0,
		submit() { this.submitted++; },
		querySelectorAll(sel) {
			// Only the selector admin.js is expected to use returns the switches.
			return sel === PERM_SELECTOR ? perms : [];
		},
	};
	const bar = {
		hidden: true,
		querySelector(sel) { return sel === '[role="status"]' ? status : null; },
	};
	function button(mode, done) {
		const attrs = { 'data-asc-perm-bulk': mode, 'data-asc-perm-bulk-done': done };
		const btn = {
			parentNode: bar,
			getAttribute: (k) => (k in attrs ? attrs[k] : null),
			closest(sel) {
				if (sel === '[data-asc-perm-bulk]') return btn;
				if (sel === 'form') return form;
				return null;
			},
		};
		return btn;
	}
	const document = {
		addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
		querySelectorAll(sel) { return sel === '[data-asc-perm-bulk-bar]' ? [bar] : []; },
		querySelector() { return null; },
		getElementById() { return null; },
	};
	const window = { aiSiteConnectorAdmin: {} };
	const timers = [];
	const ctx = {
		window,
		document,
		navigator: {},
		setTimeout(fn) { timers.push(fn); return timers.length; },
		clearTimeout() {},
		console,
	};
	vm.runInNewContext(SRC, ctx);
	function fire(type, target) {
		let prevented = false;
		const e = { target, preventDefault() { prevented = true; } };
		(listeners[type] || []).forEach((fn) => fn(e));
		return prevented;
	}
	return { perms, globals, form, bar, status, timers, button, fire };
}

test('bulk bar is revealed only once the script runs', () => {
	const f = fixture();
	assert.equal(f.bar.hidden, true);
	f.fire('DOMContentLoaded', {});
	assert.equal(f.bar.hidden, false);
});

test('Enable all checks every editable switch, skips reserved, does not submit', () => {
	const f = fixture();
	const prevented = f.fire('click', f.button('on', 'all on'));
	assert.equal(prevented, true);
	assert.deepEqual(f.perms.map((b) => b.checked), [true, true, false]);
	assert.deepEqual(f.globals.map((b) => b.checked), [true, false], 'global switches untouched');
	assert.equal(f.form.submitted, 0);
	f.timers.forEach((fn) => fn());
	assert.equal(f.status.textContent, 'all on');
});

test('Disable all clears every editable switch and leaves reserved alone', () => {
	const f = fixture();
	f.perms[2].checked = true;
	f.fire('click', f.button('off', 'all off'));
	assert.deepEqual(f.perms.map((b) => b.checked), [false, false, true]);
	assert.deepEqual(f.globals.map((b) => b.checked), [true, false], 'global switches untouched');
	assert.equal(f.form.submitted, 0);
	f.timers.forEach((fn) => fn());
	assert.equal(f.status.textContent, 'all off');
});
