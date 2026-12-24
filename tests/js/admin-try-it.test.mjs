// R14UX-08 (with R14UX-01, R14UX-07): API Explorer "Try it", the format
// picker tabs and the copy fallback in assets/admin.js, run against a
// minimal fake DOM (no deps), like admin-perm-bulk.test.mjs.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SRC = readFileSync(new URL('../../assets/admin.js', import.meta.url), 'utf8');

function attrs(initial = {}) {
	const map = { ...initial };
	return {
		map,
		getAttribute: (k) => (k in map ? map[k] : null),
		setAttribute: (k, v) => { map[k] = String(v); },
		removeAttribute: (k) => { delete map[k]; },
	};
}

/**
 * Loads admin.js into a fresh context. `extra` lets a test add elements by
 * id and selector-matched lists to the fake document.
 */
function load({ byId = {}, lists = {}, windowExtra = {}, documentExtra = {} } = {}) {
	const listeners = {};
	const state = { activeElement: null };
	const document = {
		get activeElement() { return state.activeElement; },
		addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
		querySelectorAll(sel) { return lists[sel] || []; },
		querySelector() { return null; },
		getElementById(id) { return byId[id] || null; },
		...documentExtra,
	};
	const timers = [];
	const window = {
		aiSiteConnectorAdmin: {
			explorer: { ajaxUrl: '/wp-admin/admin-ajax.php', action: 'asc_api_explorer', nonce: 'TEST_FAKE_NONCE' },
		},
		setTimeout(fn) { timers.push(fn); return timers.length; },
		clearTimeout() {},
		...windowExtra,
	};
	const ctx = {
		window,
		document,
		navigator: {},
		FormData,
		URLSearchParams,
		setTimeout(fn) { timers.push(fn); return timers.length; },
		clearTimeout() {},
		console,
		fetch: windowExtra.fetch,
	};
	vm.runInNewContext(SRC, ctx);
	function fire(type, target, extra = {}) {
		let prevented = false;
		const e = { target, key: extra.key, preventDefault() { prevented = true; } };
		(listeners[type] || []).forEach((fn) => fn(e));
		return prevented;
	}
	return { fire, state, timers, document, window };
}

/* ---------------------------------------------------------------- Try it */

function tryItFixture({ method = 'GET', body = '', confirm = true, respond, withLive = true, route = '/ai-site-connector/v1/cache/purge', params = {} } = {}) {
	const calls = { confirm: [], alert: [], fetch: [] };
	const focused = [];
	const bodyField = { value: body, ...attrs(), focus() { focused.push('body'); } };
	const meta = { textContent: '' };
	const live = { textContent: '' };
	const out = { textContent: '' };
	const wrap = { hidden: true, ...attrs(), focus() {} };
	const row = {
		dataset: { route },
		querySelector(sel) { return sel === '.asc-try-method' ? { value: method } : null; },
		querySelectorAll(sel) {
			if (sel !== '.asc-try-param') return [];
			return Object.keys(params).map((name) => ({ dataset: { param: name }, value: params[name] }));
		},
	};
	const btn = {
		disabled: false,
		closest(sel) {
			if (sel === '.asc-try-it') return btn;
			if (sel === '.asc-explorer-row') return row;
			return null;
		},
	};
	let pending = null;
	const fetchImpl = (url, init) => {
		const fields = {};
		for (const [k, v] of init.body.entries()) fields[k] = v;
		calls.fetch.push(fields);
		if (respond) return Promise.resolve(respond());
		// Never settles unless the test resolves it, to hold the lock.
		return new Promise((resolve) => { pending = resolve; });
	};
	const env = load({
		byId: { 'asc-try-body': bodyField, 'asc-try-it-meta': meta, 'asc-try-it-body': out, 'asc-try-it-result': wrap, ...(withLive ? { 'asc-try-it-status': live } : {}) },
		lists: { '.asc-try-it': [btn] },
		windowExtra: {
			confirm(q) { calls.confirm.push(q); return confirm; },
			alert(m) { calls.alert.push(m); },
			fetch: fetchImpl,
		},
	});
	return { ...env, btn, calls, focused, bodyField, meta, out, wrap, live, release: () => pending };
}

function textResponse(status, text) {
	return { ok: status >= 200 && status < 300, status, text: () => Promise.resolve(text) };
}

const settle = () => new Promise((r) => setImmediate(r));

test('a write the admin does not confirm sends nothing', () => {
	const f = tryItFixture({ method: 'POST', confirm: false });
	f.fire('click', f.btn);
	assert.equal(f.calls.confirm.length, 1);
	assert.equal(f.calls.fetch.length, 0);
	assert.equal(f.btn.disabled, false);
});

test('a confirmed write sends confirm_write and the body', () => {
	const f = tryItFixture({ method: 'POST', body: '{"dry_run": true}' });
	f.fire('click', f.btn);
	assert.equal(f.calls.fetch.length, 1);
	assert.equal(f.calls.fetch[0].confirm_write, '1');
	assert.equal(f.calls.fetch[0].body, '{"dry_run": true}');
	assert.match(f.calls.confirm[0], /JSON body/, 'the confirmation mentions the body');
});

test('GET never asks and never sends confirm_write or a body', () => {
	const f = tryItFixture({ method: 'GET', body: '{"dry_run": false}' });
	f.fire('click', f.btn);
	assert.equal(f.calls.confirm.length, 0);
	assert.equal(f.calls.fetch.length, 1);
	assert.equal('confirm_write' in f.calls.fetch[0], false);
	assert.equal('body' in f.calls.fetch[0], false);
});

test('a second click while a request runs is ignored', () => {
	const f = tryItFixture({ method: 'GET' });
	f.fire('click', f.btn);
	assert.equal(f.btn.disabled, true);
	f.btn.disabled = false; // even if the button were re-enabled, the lock holds
	f.fire('click', f.btn);
	assert.equal(f.calls.fetch.length, 1);
});

test('R14UX-01: an invalid JSON body stops before the confirmation', () => {
	for (const body of ['{"dry_run": false,}', '{title:"x"}', '[1]', 'null']) {
		const f = tryItFixture({ method: 'POST', body });
		f.fire('click', f.btn);
		assert.equal(f.calls.confirm.length, 0, body);
		assert.equal(f.calls.fetch.length, 0, body);
		assert.equal(f.calls.alert.length, 1, body);
		assert.deepEqual(f.focused, ['body'], body);
		assert.equal(f.bodyField.map['aria-invalid'], 'true', body);
	}
});

test('R14UX-01: an invalid body does not block a GET', () => {
	const f = tryItFixture({ method: 'GET', body: '{oops' });
	f.fire('click', f.btn);
	assert.equal(f.calls.alert.length, 0);
	assert.equal(f.calls.fetch.length, 1);
});

test('R14UX-07: a -1 answer says the session expired', async () => {
	const f = tryItFixture({ respond: () => textResponse(403, '-1') });
	f.fire('click', f.btn);
	await settle();
	assert.match(f.meta.textContent, /session expired.*Reload the page/);
	assert.equal(f.out.textContent, '');
	assert.equal(f.btn.disabled, false);
});

test('R14UX-07: a 0 answer says the admin is signed out', async () => {
	const f = tryItFixture({ respond: () => textResponse(400, '0') });
	f.fire('click', f.btn);
	await settle();
	assert.match(f.meta.textContent, /signed out/);
});

test('R14UX-07: an HTML error page reports the HTTP status, not a network error', async () => {
	const f = tryItFixture({ respond: () => textResponse(500, '<html><body>Fatal error</body></html>') });
	f.fire('click', f.btn);
	await settle();
	assert.match(f.meta.textContent, /HTTP 500/);
	assert.doesNotMatch(f.meta.textContent, /network error/);
	assert.match(f.out.textContent, /Fatal error/);
});

test('a JSON error from the explorer is still shown as an error', async () => {
	const f = tryItFixture({
		method: 'POST',
		respond: () => textResponse(400, JSON.stringify({ success: false, data: { code: 'asc_explorer_invalid_body' } })),
	});
	f.fire('click', f.btn);
	await settle();
	assert.match(f.meta.textContent, /— error$/);
	assert.match(f.out.textContent, /asc_explorer_invalid_body/);
});

test('R22UX-01: the write confirmation and status name the filled route, not the regex', async () => {
	const f = tryItFixture({
		method: 'POST',
		route: '/ai-site-connector/v1/content/blocks/(?P<id>\\d+)',
		params: { id: ' 42 ' },
		respond: () => textResponse(200, JSON.stringify({ success: true, data: { status: 200, data: {} } })),
	});
	f.fire('click', f.btn);
	assert.match(f.calls.confirm[0], /POST request to \/ai-site-connector\/v1\/content\/blocks\/42 /);
	assert.doesNotMatch(f.calls.confirm[0], /\(\?P</);
	assert.match(f.live.textContent, /blocks\/42 — running…$/);
	assert.equal(f.calls.fetch[0].route, '/ai-site-connector/v1/content/blocks/(?P<id>\\d+)', 'the template still goes to the server');
	assert.equal(f.calls.fetch[0]['params[id]'], '42');
	await settle();
	assert.match(f.meta.textContent, /blocks\/42 — HTTP 200$/);
});

test('R22UX-01: nested groups and several params are filled and encoded', () => {
	const f = tryItFixture({
		route: '/ai-site-connector/v1/users/(?P<user_id>(?:[\\d]+|me))/x/(?P<slug>[a-z(]+)',
		params: { user_id: 'me', slug: 'a b/c' },
	});
	f.fire('click', f.btn);
	assert.match(f.meta.textContent, /^GET \/ai-site-connector\/v1\/users\/me\/x\/a%20b%2Fc — running…$/);
});

test('R22UX-02: a refusal with a message says why in the status and live region', async () => {
	const f = tryItFixture({
		route: '/ai-site-connector/v1/content/blocks/(?P<id>\\d+)',
		params: { id: 'abc' },
		respond: () => textResponse(400, JSON.stringify({ success: false, data: { message: 'The value for "id" does not match the route pattern \\d+.', code: 'asc_explorer_invalid_param' } })),
	});
	f.fire('click', f.btn);
	await settle();
	assert.match(f.meta.textContent, /blocks\/abc — refused: The value for "id" does not match/);
	assert.equal(f.live.textContent, f.meta.textContent);
	assert.match(f.out.textContent, /asc_explorer_invalid_param/);
});

test('a success shows the REST status and data', async () => {
	const f = tryItFixture({ respond: () => textResponse(200, JSON.stringify({ success: true, data: { status: 201, data: { ok: true } } })) });
	f.fire('click', f.btn);
	await settle();
	assert.match(f.meta.textContent, /HTTP 201$/);
	assert.match(f.out.textContent, /"ok": true/);
});

test('R18UX-04: the first status goes to the permanent live region', () => {
	const f = tryItFixture({ method: 'GET' });
	f.fire('click', f.btn);
	assert.equal(f.wrap.hidden, false);
	assert.match(f.live.textContent, /running…$/, 'the running status is announced from the always-present region');
	assert.equal(f.live.textContent, f.meta.textContent, 'visible and announced status match');
});

test('R18UX-04: the final status reaches the live region too', async () => {
	const f = tryItFixture({ respond: () => textResponse(200, JSON.stringify({ success: true, data: { status: 200, data: {} } })) });
	f.fire('click', f.btn);
	await settle();
	assert.match(f.live.textContent, /HTTP 200$/);
	assert.equal(f.live.textContent, f.meta.textContent);
});

test('R18UX-04: a page without the live region still shows the status', async () => {
	const f = tryItFixture({ withLive: false, respond: () => textResponse(200, JSON.stringify({ success: true, data: { status: 204, data: null } })) });
	f.fire('click', f.btn);
	await settle();
	assert.match(f.meta.textContent, /HTTP 204$/);
	assert.equal(f.live.textContent, '');
});

/* ------------------------------------------------------------------ Tabs */

function tabsFixture() {
	const panels = {};
	const env = { state: null };
	const tabs = ['a', 'b', 'c'].map((id, i) => {
		panels['panel-' + id] = { hidden: false };
		const tab = {
			id,
			tabIndex: 0,
			...attrs({ 'aria-controls': 'panel-' + id, 'aria-selected': i === 0 ? 'true' : 'false' }),
			focus() { env.state.activeElement = tab; },
			closest(sel) { return sel === '[role="tab"]' ? tab : null; },
		};
		return tab;
	});
	const listListeners = {};
	const list = {
		hidden: true,
		querySelectorAll: (sel) => (sel === '[role="tab"]' ? tabs : []),
		addEventListener(type, fn) { listListeners[type] = fn; },
		contains: (el) => tabs.includes(el),
	};
	const classes = [];
	const root = {
		classList: { add: (c) => classes.push(c) },
		querySelector: (sel) => (sel === '[role="tablist"]' ? list : null),
	};
	const loaded = load({ byId: panels, lists: { '[data-asc-tabs]': [root] } });
	env.state = loaded.state;
	loaded.fire('DOMContentLoaded', {});
	function key(k) {
		let prevented = false;
		listListeners.keydown({ key: k, preventDefault() { prevented = true; } });
		return prevented;
	}
	const selected = () => tabs.filter((t) => t.getAttribute('aria-selected') === 'true').map((t) => t.id);
	return { tabs, panels, list, classes, key, selected, state: loaded.state, listListeners };
}

test('tabs: the strip is revealed and only the selected panel shows', () => {
	const f = tabsFixture();
	assert.equal(f.list.hidden, false);
	assert.deepEqual(f.selected(), ['a']);
	assert.deepEqual(Object.values(f.panels).map((p) => p.hidden), [false, true, true]);
	assert.deepEqual(f.tabs.map((t) => t.tabIndex), [0, -1, -1]);
});

test('tabs: Arrow keys wrap, Home and End jump, focus follows', () => {
	const f = tabsFixture();
	f.tabs[0].focus();
	assert.equal(f.key('ArrowRight'), true);
	assert.deepEqual(f.selected(), ['b']);
	assert.equal(f.state.activeElement, f.tabs[1]);
	f.key('ArrowDown');
	f.key('ArrowRight');
	assert.deepEqual(f.selected(), ['a'], 'ArrowRight wraps to the first tab');
	f.key('ArrowLeft');
	assert.deepEqual(f.selected(), ['c'], 'ArrowLeft wraps to the last tab');
	f.key('Home');
	assert.deepEqual(f.selected(), ['a']);
	assert.equal(f.state.activeElement, f.tabs[0]);
	f.key('End');
	assert.deepEqual(f.selected(), ['c']);
	assert.equal(f.state.activeElement, f.tabs[2]);
	assert.equal(f.panels['panel-c'].hidden, false);
	assert.equal(f.panels['panel-a'].hidden, true);
	assert.equal(f.key('Tab'), false, 'other keys are left to the browser');
});

test('tabs: a click selects the tab', () => {
	const f = tabsFixture();
	f.listListeners.click({ target: f.tabs[1] });
	assert.deepEqual(f.selected(), ['b']);
	assert.equal(f.state.activeElement, f.tabs[1]);
});

/* ------------------------------------------------------------------ Copy */

function copyFixture({ execResult }) {
	const status = { textContent: '', ...attrs({ role: 'status' }) };
	const pre = { tagName: 'PRE', textContent: 'TEST_FAKE_KEY snippet' };
	const btn = {
		textContent: 'Copy',
		dataset: {},
		previousElementSibling: pre,
		nextElementSibling: status,
		closest: (sel) => (sel === '[data-asc-copy="prev"]' ? btn : null),
	};
	const copied = [];
	const selected = [];
	const env = load({
		windowExtra: {
			getSelection: () => ({ removeAllRanges() {}, addRange(r) { selected.push(r.node); } }),
		},
		documentExtra: {
			body: { appendChild() {}, removeChild() {} },
			createElement: () => ({ value: '', style: {}, setAttribute() {}, select() {} }),
			createRange: () => ({ selectNodeContents(n) { this.node = n; } }),
			execCommand(cmd) {
				copied.push(cmd);
				if (execResult === 'throw') throw new Error('blocked');
				return execResult;
			},
		},
	});
	return { ...env, btn, pre, status, copied, selected };
}

test('copy: without the Clipboard API, execCommand copies and the button says so', async () => {
	const f = copyFixture({ execResult: true });
	assert.equal(f.fire('click', f.btn), true);
	await settle();
	assert.deepEqual(f.copied, ['copy']);
	assert.equal(f.btn.textContent, 'Copied!');
	f.timers.forEach((fn) => fn());
	assert.equal(f.btn.textContent, 'Copy', 'label restored');
});

test('copy: when every method fails the text is selected and the failure announced', async () => {
	for (const execResult of [false, 'throw']) {
		const f = copyFixture({ execResult });
		f.fire('click', f.btn);
		await settle();
		assert.deepEqual(f.selected, [f.pre], String(execResult));
		f.timers.forEach((fn) => fn());
		assert.match(f.status.textContent, /Copy failed/, String(execResult));
	}
});

/* ------------------------------------------------ R15UX-04: JS-only reveal */

test('Try it controls and query/body fields stay hidden until the script runs', () => {
	const controls = { hidden: true };
	const fields = { hidden: true };
	const { fire } = load({ lists: { '[data-asc-js-only]': [controls, fields] } });
	assert.equal(controls.hidden, true);
	assert.equal(fields.hidden, true);
	fire('DOMContentLoaded', {});
	assert.equal(controls.hidden, false);
	assert.equal(fields.hidden, false);
});
