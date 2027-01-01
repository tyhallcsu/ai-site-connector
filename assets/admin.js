(function () {
	'use strict';

	// Strings come from wp_localize_script (UX-07); English fallbacks keep the
	// script usable if localization did not run.
	var cfg = window.aiSiteConnectorAdmin || {};
	var i18n = cfg.i18n || {};
	function t(key, fallback) {
		return typeof i18n[key] === 'string' && i18n[key] !== '' ? i18n[key] : fallback;
	}

	// sprintf-style placeholders from translated strings: %s, %1$s, %2$s...
	function fmt(str, args) {
		var next = 0;
		return String(str).replace(/%(?:(\d+)\$)?s/g, function (match, pos) {
			var idx = pos ? parseInt(pos, 10) - 1 : next++;
			return idx < args.length ? String(args[idx]) : match;
		});
	}

	/*
	 * Administrator confirmation row (R5UX-26): the server renders it
	 * visible so the confirmation works without JavaScript; this hides it
	 * unless Administrator is selected and makes the phrase required then.
	 */
	function syncAdminWarning() {
		var roleSelect = document.querySelector('[data-asc-role]');
		var warnRow = document.getElementById('asc-admin-warn-row');
		var confirm = document.getElementById('ai_admin_confirm');
		if (!roleSelect || !warnRow) return;
		var isAdmin = roleSelect.value === 'administrator';
		warnRow.hidden = !isAdmin;
		if (confirm) {
			if (isAdmin) {
				confirm.setAttribute('required', 'required');
			} else {
				confirm.removeAttribute('required');
				confirm.value = '';
			}
		}
	}
	document.addEventListener('change', function (e) {
		if (e.target && e.target.matches('[data-asc-role]')) syncAdminWarning();
	});

	/*
	 * Format picker: WAI-ARIA tabs with automatic activation (UX-08).
	 * The server renders every panel visible and the tab strip hidden, so
	 * without this script the snippets are still all on the page.
	 */
	function selectTab(tabs, tab, focus) {
		tabs.forEach(function (other) {
			var selected = other === tab;
			var panel = document.getElementById(other.getAttribute('aria-controls'));
			other.setAttribute('aria-selected', selected ? 'true' : 'false');
			other.tabIndex = selected ? 0 : -1;
			if (panel) panel.hidden = !selected;
		});
		if (focus) tab.focus();
	}

	function initTabs(root) {
		var list = root.querySelector('[role="tablist"]');
		if (!list) return;
		var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
		if (!tabs.length) return;
		var current = tabs.filter(function (tab) {
			return tab.getAttribute('aria-selected') === 'true';
		})[0] || tabs[0];
		list.hidden = false;
		root.classList.add('asc-tabs-ready');
		selectTab(tabs, current, false);

		list.addEventListener('click', function (e) {
			var tab = e.target.closest('[role="tab"]');
			if (tab && list.contains(tab)) selectTab(tabs, tab, true);
		});
		list.addEventListener('keydown', function (e) {
			var idx = tabs.indexOf(document.activeElement);
			if (idx < 0) return;
			var next = null;
			switch (e.key) {
				case 'ArrowRight':
				case 'ArrowDown':
					next = tabs[(idx + 1) % tabs.length];
					break;
				case 'ArrowLeft':
				case 'ArrowUp':
					next = tabs[(idx - 1 + tabs.length) % tabs.length];
					break;
				case 'Home':
					next = tabs[0];
					break;
				case 'End':
					next = tabs[tabs.length - 1];
					break;
				default:
					return;
			}
			e.preventDefault();
			selectTab(tabs, next, true);
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		syncAdminWarning();
		Array.prototype.forEach.call(document.querySelectorAll('[data-asc-tabs]'), initTabs);
	});

	/*
	 * Copy buttons (UX-21): Clipboard API first, then execCommand; every
	 * outcome is shown on the button and announced through the nearest
	 * role="status" region. On failure the text is selected so Ctrl+C works.
	 */
	function legacyCopy(text) {
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.setAttribute('readonly', '');
		ta.style.position = 'fixed';
		ta.style.top = '-1000px';
		document.body.appendChild(ta);
		ta.select();
		var ok = false;
		try {
			ok = document.execCommand('copy');
		} catch (err) {
			ok = false;
		}
		document.body.removeChild(ta);
		return ok;
	}

	function copyText(text) {
		if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext !== false) {
			return navigator.clipboard.writeText(text).catch(function () {
				if (!legacyCopy(text)) throw new Error('copy failed');
			});
		}
		return new Promise(function (resolve, reject) {
			if (legacyCopy(text)) {
				resolve();
			} else {
				reject(new Error('copy failed'));
			}
		});
	}

	function selectNode(node) {
		var sel = window.getSelection ? window.getSelection() : null;
		if (!sel || !document.createRange) return;
		var range = document.createRange();
		range.selectNodeContents(node);
		sel.removeAllRanges();
		sel.addRange(range);
	}

	function announce(btn, message) {
		var region = btn.nextElementSibling;
		if (!region || region.getAttribute('role') !== 'status') return;
		region.textContent = '';
		// Clear, then set after a tick so screen readers announce a repeat.
		setTimeout(function () { region.textContent = message; }, 50);
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-asc-copy="prev"]');
		if (!btn) return;
		e.preventDefault();
		var prev = btn.previousElementSibling;
		while (prev && prev.tagName !== 'PRE') {
			prev = prev.previousElementSibling;
		}
		if (!prev) return;
		if (!btn.dataset.label) btn.dataset.label = btn.textContent;
		clearTimeout(btn.ascTimer);
		copyText(prev.textContent).then(function () {
			btn.textContent = t('copied', 'Copied!');
			announce(btn, t('copiedStatus', 'Copied to the clipboard.'));
			btn.ascTimer = setTimeout(function () {
				btn.textContent = btn.dataset.label;
				var region = btn.nextElementSibling;
				if (region && region.getAttribute('role') === 'status') region.textContent = '';
			}, 1500);
		}, function () {
			selectNode(prev);
			announce(btn, t('copyFailed', 'Copy failed: the text is selected, press Ctrl+C (Cmd+C on a Mac).'));
		});
	});

	/*
	 * "Generate secret" (R5SEC-13): fill the webhook secret field with 64
	 * random alphanumeric characters (the wp_generate_password( 64, false )
	 * alphabet) from crypto.getRandomValues, and reveal it so the admin can
	 * copy it to the receiver before saving. The button stays hidden when
	 * the browser has no Web Crypto, so it never offers a weak fallback.
	 */
	var SECRET_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

	function randomSecret(length) {
		var out = '';
		var buf = new Uint8Array(length * 2);
		// 248 = 4 * 62: rejecting bytes at or above it keeps every character equally likely.
		while (out.length < length) {
			window.crypto.getRandomValues(buf);
			for (var i = 0; i < buf.length && out.length < length; i++) {
				if (buf[i] < 248) out += SECRET_CHARS.charAt(buf[i] % 62);
			}
		}
		return out;
	}

	document.addEventListener('DOMContentLoaded', function () {
		if (!window.crypto || !window.crypto.getRandomValues) return;
		document.querySelectorAll('[data-asc-generate-secret]').forEach(function (btn) {
			btn.hidden = false;
		});
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-asc-generate-secret]');
		if (!btn) return;
		e.preventDefault();
		var field = document.getElementById(btn.getAttribute('data-asc-generate-secret'));
		if (!field || !window.crypto || !window.crypto.getRandomValues) return;
		field.value = randomSecret(64);
		field.type = 'text';
		// R21UX-02: a generated secret is meant to be saved, so untick
		// "Remove the stored secret" (id <field>_clear) if it is ticked.
		var clearBox = document.getElementById(field.id + '_clear');
		if (clearBox) clearBox.checked = false;
		// R32UX-01: the generated value is valid, so drop the server-side
		// "invalid" flag and stop describing the field with the stale
		// "not saved" notice (id <field>_dropped) before focus moves here.
		field.removeAttribute('aria-invalid');
		var describedBy = field.getAttribute('aria-describedby');
		if (describedBy) {
			var dropped = field.id + '_dropped';
			var ids = describedBy.split(/\s+/).filter(function (id) {
				return id && id !== dropped;
			});
			if (ids.length) {
				field.setAttribute('aria-describedby', ids.join(' '));
			} else {
				field.removeAttribute('aria-describedby');
			}
		}
		field.focus();
		field.select();
		announce(btn, t('secretGenerated', 'A new secret was generated and is shown in the field. Copy it to your receiver, then save.'));
	});

	/*
	 * Confirmation before destructive admin-post forms (UX-24): the form
	 * carries its translated question in data-asc-confirm instead of an
	 * inline onclick/onsubmit handler.
	 */
	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || !form.getAttribute) return;
		var question = form.getAttribute('data-asc-confirm');
		if (!question) return;
		if (!window.confirm(question)) {
			e.preventDefault();
			return;
		}
		// R20UX-05: tell the handler the dialog was accepted, so it skips
		// the server-side confirmation page shown when scripts are off.
		if (!form.querySelector('input[name="ai_site_connector_confirmed"]')) {
			var flag = document.createElement('input');
			flag.type = 'hidden';
			flag.name = 'ai_site_connector_confirmed';
			flag.value = '1';
			form.appendChild(flag);
		}
	});

	/*
	 * Forms that must be sent once (R57UX-06): data-asc-submit-once holds
	 * the translated progress text. aria-disabled keeps focus on the button;
	 * the server refuses a repeat too, so without scripts nothing is lost.
	 * A button with data-asc-submit-plain (Search users) does not run the
	 * form's main action, so it shows no progress (R62UX-02).
	 */
	var SUBMIT_ONCE_RESET_MS = 60000;

	function setSubmitting(form, running) {
		var btn = form.querySelector('button[type="submit"]');
		var status = form.querySelector('[role="status"]');
		if (running) {
			form.setAttribute('data-asc-submitting', '1');
		} else {
			form.removeAttribute('data-asc-submitting');
		}
		if (btn) {
			btn.classList.toggle('disabled', running);
			if (running) {
				btn.setAttribute('aria-disabled', 'true');
			} else {
				btn.removeAttribute('aria-disabled');
			}
		}
		if (status) status.textContent = running ? form.getAttribute('data-asc-submit-once') : '';
	}

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || !form.getAttribute || !form.getAttribute('data-asc-submit-once') || e.defaultPrevented) return;
		if (form.getAttribute('data-asc-submitting')) {
			e.preventDefault();
			return;
		}
		if (e.submitter && e.submitter.hasAttribute('data-asc-submit-plain')) return;
		setSubmitting(form, true);
		// The page is replaced on success; free the form if that never happens.
		setTimeout(function () { setSubmitting(form, false); }, SUBMIT_ONCE_RESET_MS);
	});

	// Back button: a page restored from the back/forward cache is usable again.
	if (window.addEventListener) {
		window.addEventListener('pageshow', function (e) {
			if (!e.persisted) return;
			document.querySelectorAll('form[data-asc-submitting]').forEach(function (form) {
				setSubmitting(form, false);
			});
		});
	}

	/*
	 * API Explorer "Try it" (UX-04, UX-05). Endpoint, action and nonce come
	 * from wp_localize_script (UX-24) rather than an inline script.
	 */
	var explorer = cfg.explorer || {};
	// R5UX-14: give up on a request that has not answered in 30 seconds.
	var TRY_IT_TIMEOUT_MS = 30000;
	var tryItRunning = false;

	// One request at a time: every Try it shares the result region, and a
	// double click must not send a second write (R5UX-14).
	function setRunning(running) {
		tryItRunning = running;
		document.querySelectorAll('.asc-try-it').forEach(function (b) {
			b.disabled = running;
		});
		var wrap = document.getElementById('asc-try-it-result');
		if (wrap) wrap.setAttribute('aria-busy', running ? 'true' : 'false');
	}

	function isJsonObject(text) {
		try {
			var value = JSON.parse(text);
			return value !== null && typeof value === 'object' && !Array.isArray(value);
		} catch (err) {
			return false;
		}
	}

	// R14UX-07: admin-ajax.php answers a bare -1 (bad or expired nonce) or 0
	// (signed out), and a PHP fatal returns HTML: none of those is the
	// explorer's JSON, so each is reported as what it is.
	var MAX_SHOWN_TEXT = 2000;
	function readResponse(r) {
		return r.text().then(function (text) {
			var trimmed = String(text).trim();
			if (trimmed === '-1' || trimmed === '0') {
				return { session: trimmed, status: r.status };
			}
			var json = null;
			try {
				json = JSON.parse(text);
			} catch (err) {
				json = null;
			}
			if (json && typeof json === 'object') {
				return { json: json, status: r.status };
			}
			return { status: r.status, text: trimmed.slice(0, MAX_SHOWN_TEXT) };
		});
	}

	/*
	 * R22UX-01: the route with each (?P<name>…) group replaced by the value
	 * typed for it, so the confirmation and status lines name the post or
	 * block the request will hit. Mirrors route_groups() in
	 * class-api-explorer.php: escapes and character classes are skipped
	 * when matching the group's closing parenthesis.
	 */
	function fillRoute(route, params) {
		var out = '';
		var pos = 0;
		var start;
		while ((start = route.indexOf('(?P<', pos)) !== -1) {
			var nameEnd = route.indexOf('>', start + 4);
			if (nameEnd === -1) break;
			var name = route.slice(start + 4, nameEnd);
			var depth = 1;
			var inClass = false;
			var i = nameEnd + 1;
			for (; i < route.length && depth > 0; i++) {
				var c = route.charAt(i);
				if (c === '\\') {
					i++;
					continue;
				}
				if (inClass) {
					if (c === ']') inClass = false;
					continue;
				}
				if (c === '[') inClass = true;
				else if (c === '(') depth++;
				else if (c === ')') depth--;
			}
			if (depth !== 0) break;
			var value = Object.prototype.hasOwnProperty.call(params, name) ? params[name] : '';
			out += route.slice(pos, start) + encodeURIComponent(value);
			pos = i;
		}
		return out + route.slice(pos);
	}

	function tryIt(btn) {
		if (tryItRunning || btn.disabled) return;
		var row = btn.closest('.asc-explorer-row');
		if (!row || !explorer.ajaxUrl) return;
		var route = row.dataset.route;
		var picker = row.querySelector('.asc-try-method');
		var method = picker ? picker.value : 'GET';
		var confirmWrite = method !== 'GET';
		var params = {};
		var missing = '';
		row.querySelectorAll('.asc-try-param').forEach(function (input) {
			params[input.dataset.param] = input.value.trim();
			if (!missing && params[input.dataset.param] === '') {
				missing = input.dataset.param;
			}
		});
		if (missing) {
			window.alert(fmt(t('missingParam', 'Enter a value for the path parameter "%s" first.'), [missing]));
			var field = row.querySelector('.asc-try-param[data-param="' + missing + '"]');
			if (field) field.focus();
			return;
		}
		var bodyField = document.getElementById('asc-try-body');
		var bodyText = bodyField ? bodyField.value.trim() : '';
		// R14UX-01: a body that is not a JSON object stops the request here,
		// before the confirmation, instead of being dropped on the server.
		if (confirmWrite && bodyText !== '' && !isJsonObject(bodyText)) {
			bodyField.setAttribute('aria-invalid', 'true');
			window.alert(t('invalidBody', 'The JSON body is not a valid JSON object, so nothing was sent. Fix the body, for example remove a trailing comma or quote the keys, or clear it to send no body.'));
			bodyField.focus();
			return;
		}
		if (bodyField) bodyField.removeAttribute('aria-invalid');
		var sendBody = confirmWrite && bodyText !== '';
		// Query arguments (R5UX-24): re-encoded with URLSearchParams and sent
		// as their own field, so they never reach the route, action or nonce.
		var queryField = document.getElementById('asc-try-query');
		var queryText = queryField ? new URLSearchParams(queryField.value.trim().replace(/^\?/, '')).toString() : '';
		var target = fillRoute(route, params);
		var shown = queryText !== '' ? target + '?' + queryText : target;
		// Non-GET requests run a real action as this admin: ask first (UX-04).
		var question = sendBody
			? t('confirmWriteBody', 'Send a real %1$s request to %2$s with the JSON body from the box below as your administrator account?')
			: t('confirmWrite', 'Send a real %1$s request to %2$s as your administrator account?');
		if (confirmWrite && !window.confirm(fmt(question, [method, shown]))) {
			return;
		}

		var meta = document.getElementById('asc-try-it-meta');
		var body = document.getElementById('asc-try-it-body');
		var wrap = document.getElementById('asc-try-it-result');
		// R18UX-04: the live region sits outside the hidden result wrapper, so
		// it is already in the accessibility tree when the first status lands.
		var live = document.getElementById('asc-try-it-status');
		if (!meta || !body || !wrap) return;
		function setStatus(text) {
			meta.textContent = text;
			if (live) live.textContent = text;
		}
		wrap.hidden = false;
		setStatus(fmt(t('running', '%1$s %2$s — running…'), [method, shown]));
		body.textContent = '';

		var form = new FormData();
		form.append('action', explorer.action);
		form.append('nonce', explorer.nonce);
		form.append('method', method);
		form.append('route', route);
		if (queryText !== '') {
			form.append('query', queryText);
		}
		if (confirmWrite) {
			form.append('confirm_write', '1');
			if (sendBody) {
				form.append('body', bodyText);
			}
		}
		Object.keys(params).forEach(function (name) {
			form.append('params[' + name + ']', params[name]);
		});

		setRunning(true);
		var controller = typeof window.AbortController === 'function' ? new AbortController() : null;
		var timedOut = false;
		var rejectTimeout = null;
		// Ends the wait in the UI even where fetch cannot be aborted.
		var timeout = new Promise(function (resolve, reject) {
			rejectTimeout = reject;
		});
		var timer = window.setTimeout(function () {
			timedOut = true;
			if (controller) controller.abort();
			rejectTimeout(new Error('timeout'));
		}, TRY_IT_TIMEOUT_MS);
		var init = { method: 'POST', body: form, credentials: 'same-origin' };
		if (controller) init.signal = controller.signal;

		function finish() {
			window.clearTimeout(timer);
			setRunning(false);
			// Move focus to the response so screen readers hear it (R5UX-14).
			wrap.focus();
		}

		// Race the whole request, body included, so a stalled body times out too.
		var request = fetch(explorer.ajaxUrl, init).then(readResponse);
		Promise.race([request, timeout])
			.then(function (res) {
				var j = res.json;
				if (res.session === '-1') {
					// check_ajax_referer() failed: the page's nonce is too old (R14UX-07).
					setStatus(fmt(t('sessionExpired', '%1$s %2$s — your session expired. Reload the page, then try again.'), [method, shown]));
					body.textContent = '';
				} else if (res.session === '0') {
					// admin-ajax.php answers 0 when nobody is signed in.
					setStatus(fmt(t('signedOut', '%1$s %2$s — you are signed out. Sign in again, then reload the page.'), [method, shown]));
					body.textContent = '';
				} else if (!j) {
					// Not JSON, for example a PHP fatal error page.
					setStatus(fmt(t('serverError', '%1$s %2$s — the server returned HTTP %3$s instead of a response'), [method, shown, res.status]));
					body.textContent = res.text;
				} else if (j.success) {
					setStatus(fmt(t('httpStatus', '%1$s %2$s — HTTP %3$s'), [method, shown, j.data && j.data.status]));
					body.textContent = JSON.stringify(j.data && j.data.data, null, 2);
				} else if (j.data && typeof j.data.message === 'string' && j.data.message !== '') {
					// R22UX-02: say why the explorer refused, not just "error".
					setStatus(fmt(t('requestErrorWithReason', '%1$s %2$s — refused: %3$s'), [method, shown, j.data.message]));
					body.textContent = JSON.stringify(j, null, 2);
				} else {
					setStatus(fmt(t('requestError', '%1$s %2$s — error'), [method, shown]));
					body.textContent = JSON.stringify(j, null, 2);
				}
				finish();
			})
			.catch(function (err) {
				if (timedOut) {
					setStatus(fmt(t('timedOut', '%1$s %2$s — no response after 30 seconds. The request may still finish on the server: check the Audit tab before you send it again.'), [method, shown]));
					body.textContent = '';
				} else {
					setStatus(fmt(t('networkError', '%1$s %2$s — network error'), [method, shown]));
					body.textContent = String(err);
				}
				finish();
			});
	}

	/*
	 * R15UX-04: the Try it controls and the query/body fields are rendered
	 * hidden, so without JavaScript nobody reaches buttons that do nothing.
	 * R16UX-07: the Copy buttons too; their <pre> stays selectable.
	 */
	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('[data-asc-js-only]').forEach(function (el) {
			el.hidden = false;
		});
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest && e.target.closest('.asc-try-it');
		if (btn) tryIt(btn);
	});

	/*
	 * R5UX-25: Permissions tab "Enable all" / "Disable all". The bar is
	 * hidden in the markup, so without JavaScript the buttons are simply
	 * absent. Reserved (disabled) switches are left alone, and nothing is
	 * saved until the form is submitted.
	 */
	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('[data-asc-perm-bulk-bar]').forEach(function (bar) {
			bar.hidden = false;
		});
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest && e.target.closest('[data-asc-perm-bulk]');
		if (!btn) return;
		e.preventDefault();
		var form = btn.closest('form');
		if (!form) return;
		var on = btn.getAttribute('data-asc-perm-bulk') === 'on';
		form.querySelectorAll('input[type="checkbox"][name^="ai_site_connector_perms["]').forEach(function (box) {
			if (!box.disabled) box.checked = on;
		});
		var status = btn.parentNode.querySelector('[role="status"]');
		var message = btn.getAttribute('data-asc-perm-bulk-done') || '';
		if (status && message) {
			status.textContent = '';
			setTimeout(function () { status.textContent = message; }, 50);
		}
	});
})();
