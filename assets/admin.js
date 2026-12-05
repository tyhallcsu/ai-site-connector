(function () {
	'use strict';

	// Strings come from wp_localize_script (UX-07); English fallbacks keep the
	// script usable if localization did not run.
	var cfg = window.aiSiteConnectorAdmin || {};
	var i18n = cfg.i18n || {};
	function t(key, fallback) {
		return typeof i18n[key] === 'string' && i18n[key] !== '' ? i18n[key] : fallback;
	}

	function syncAdminWarning() {
		var roleSelect = document.querySelector('[data-asc-role]');
		var warnRow = document.getElementById('asc-admin-warn-row');
		var confirm = document.getElementById('ai_admin_confirm');
		if (!roleSelect || !warnRow) return;
		var isAdmin = roleSelect.value === 'administrator';
		warnRow.style.display = isAdmin ? '' : 'none';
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
})();
