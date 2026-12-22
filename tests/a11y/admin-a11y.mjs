#!/usr/bin/env node
/**
 * Automated accessibility check of the AI Site Connector admin tabs (UX-36).
 *
 * Signs in to a disposable WordPress site, opens each admin tab and runs
 * axe-core (WCAG 2.0/2.1 A and AA rules) on the plugin's own markup
 * (.ai-site-connector-wrap). Every WAI-ARIA tab strip on a page is then
 * driven (each tab selected in turn, and a copy button pressed) and checked
 * again, because axe skips hidden panels. Serious and critical WCAG
 * violations fail the run; everything found is written to the JSON report.
 *
 * axe "best-practice" rules (heading-order, landmarks, ...) run too but are
 * report-only (R5UX-13): they are printed and annotated, never blocking.
 *
 * tests/runtime-smoke.sh (ASC_A11Y=1) runs php -S with several workers and
 * installs tests/a11y/asc-a11y-fixtures.php, so tabs that make a loopback
 * request to the site do not deadlock and nothing waits on GitHub (R5UX-04).
 *
 * Environment:
 *   ASC_A11Y_URL       Site URL, e.g. http://127.0.0.1:8765 (required)
 *   ASC_A11Y_USER      Administrator login (required)
 *   ASC_A11Y_PASSWORD  Its password (required; a disposable fixture value)
 *   ASC_A11Y_TABS      Comma-separated tab keys (default: every tab)
 *   ASC_A11Y_STATES    Comma-separated post-action states (default: every flash
 *                      fixture in tests/admin-snapshots/flashes.php; "none" skips
 *                      them). Each is loaded with ?asc_a11y_flash=<key>, which the
 *                      test-only mu-plugin tests/a11y/asc-a11y-fixtures.php turns
 *                      into the notice a real action would leave (R5UX-05).
 *   ASC_A11Y_REPORT    JSON report path (default: ./a11y-report.json)
 *   ASC_A11Y_FAIL_ON   Comma-separated impacts that fail (default: serious,critical;
 *                      "none" reports without failing)
 */
import { writeFileSync } from 'node:fs';
import { chromium } from 'playwright';
import { AxeBuilder } from '@axe-core/playwright';
import { login } from './login.mjs';
import { AXE_TAGS, isReportOnly, splitViolations } from './axe-rules.mjs';

const base = (process.env.ASC_A11Y_URL || '').replace(/\/+$/, '');
const user = process.env.ASC_A11Y_USER || '';
const password = process.env.ASC_A11Y_PASSWORD || '';
const list = (value) => value.split(',').map((t) => t.trim()).filter((t) => t && t !== 'none');
// Every tab (R5UX-04). Overview, Connection, Diagnostics and Onboarding make
// a loopback request, which needs php -S with PHP_CLI_SERVER_WORKERS > 1.
const tabs = list(process.env.ASC_A11Y_TABS
	|| 'overview,connection,diagnostics,onboarding,wizard,credentials,permissions,audit,api,export,docs');
// Post-action states (R5UX-05): flash fixture key => text its notice shows,
// so a missing fixture plugin fails loudly instead of checking a clean tab.
const stateText = {
	pack: 'Application Password generated.',
	'preflight-pass': 'Rotated.',
	withheld: 'Generated.',
	'cache-report': 'Caches purged.',
	success: 'Saved.',
	warning: 'Careful.',
	info: 'For your information.',
	error: 'Something failed.',
};
const states = list(process.env.ASC_A11Y_STATES ?? Object.keys(stateText).join(','));
const report = process.env.ASC_A11Y_REPORT || 'a11y-report.json';
const failOn = (process.env.ASC_A11Y_FAIL_ON || 'serious,critical').split(',').map((s) => s.trim());

if (!base || !user || !password) {
	console.error('ASC_A11Y_URL, ASC_A11Y_USER and ASC_A11Y_PASSWORD are required.');
	process.exit(2);
}

const browser = await chromium.launch();
const results = [];
let failures = 0;
try {
	const context = await browser.newContext();
	const page = await context.newPage();
	// Bounded waits (R5UX-06): a hung site fails the step with a message
	// instead of running until the job timeout.
	page.setDefaultTimeout(60000);
	page.setDefaultNavigationTimeout(90000);
	await login(page, { base, user, password });

	const pages = [
		...tabs.map((tab) => ({ name: tab, query: `tab=${encodeURIComponent(tab)}` })),
		...states.map((state) => ({
			name: `state:${state}`,
			state,
			query: `tab=overview&asc_a11y_flash=${encodeURIComponent(state)}`,
		})),
	];

	const check = async (name, url) => {
		const axe = await new AxeBuilder({ page })
			.include('.ai-site-connector-wrap')
			.withTags(AXE_TAGS)
			.analyze();
		const violations = axe.violations.map((v) => ({
			id: v.id,
			impact: v.impact,
			help: v.help,
			helpUrl: v.helpUrl,
			// A rule tagged only best-practice never blocks (R5UX-13).
			reportOnly: isReportOnly(v),
			nodes: v.nodes.map((n) => ({ target: n.target, summary: n.failureSummary })),
		}));
		const { blocking, advisory } = splitViolations(violations, failOn);
		failures += blocking.length;
		results.push({ tab: name, url, violations });
		console.log(`${name}: ${violations.length} violation(s), ${blocking.length} blocking, ${advisory.length} best-practice (report-only)`);
		for (const v of violations) {
			if (process.env.GITHUB_ACTIONS) {
				// Workflow annotation, so report-only runs are still visible.
				console.log(`::warning title=a11y ${name}::[${v.impact}${v.reportOnly ? ', best-practice' : ''}] ${v.id}: ${v.help} (${v.nodes.length} node(s))`);
			}
		}
		for (const v of advisory) {
			console.log(`  [best-practice, ${v.impact}] ${v.id}: ${v.help}`);
			for (const n of v.nodes.slice(0, 5)) {
				console.log(`    ${n.target.join(' ')}`);
			}
		}
		for (const v of blocking) {
			console.log(`  [${v.impact}] ${v.id}: ${v.help}`);
			for (const n of v.nodes.slice(0, 5)) {
				console.log(`    ${n.target.join(' ')}`);
			}
		}
	};

	for (const entry of pages) {
		const url = `${base}/wp-admin/tools.php?page=ai-site-connector&${entry.query}`;
		const response = await page.goto(url, { waitUntil: 'networkidle' });
		if (!response || response.status() >= 400) {
			throw new Error(`${entry.name}: HTTP ${response ? response.status() : 'no response'} for ${url}`);
		}
		await page.waitForSelector('.ai-site-connector-wrap');
		if (entry.state) {
			const expected = stateText[entry.state];
			const notice = page.locator('.ai-site-connector-wrap .notice', { hasText: expected || '' });
			if (!expected || await notice.count() === 0) {
				throw new Error(`${entry.name}: the post-action notice did not render. Is tests/a11y/asc-a11y-fixtures.php installed as a mu-plugin?`);
			}
		}
		await check(entry.name, url);

		// Drive each visible WAI-ARIA tab strip: axe only checks what is shown.
		const strips = page.locator('.ai-site-connector-wrap [role="tablist"]:visible');
		const stripCount = await strips.count();
		for (let s = 0; s < stripCount; s++) {
			const tabButtons = strips.nth(s).locator('[role="tab"]');
			const tabCount = await tabButtons.count();
			for (let t = 1; t < tabCount; t++) {
				const button = tabButtons.nth(t);
				await button.click();
				if (await button.getAttribute('aria-selected') !== 'true') {
					throw new Error(`${entry.name}: tab ${t} of strip ${s} did not become selected.`);
				}
				await check(`${entry.name} [tab ${s}.${t}: ${(await button.innerText()).trim()}]`, url);
			}
		}

		// The API Explorer response starts hidden, so axe never sees it until a
		// Try it runs (R17UX-05). Run a GET and check the shown, focused region.
		if (entry.name === 'api') {
			const row = page.locator('.ai-site-connector-wrap tr.asc-explorer-row:not(:has(.asc-try-param))', {
				has: page.locator('select.asc-try-method option[value="GET"]'),
			}).first();
			if (await row.count() === 0) {
				throw new Error('api: no GET route without path parameters to Try it.');
			}
			await row.locator('select.asc-try-method').selectOption('GET');
			// R18UX-04: the live region is in the accessibility tree before the
			// first Try it, so its first status is announced.
			const liveHidden = await page.evaluate(() => {
				const el = document.getElementById('asc-try-it-status');
				return !el || el.getAttribute('role') !== 'status' || !!el.closest('[hidden]');
			});
			if (liveHidden) {
				throw new Error('api: #asc-try-it-status must be a role="status" region outside any hidden wrapper.');
			}
			await row.locator('.asc-try-it').click();
			const result = page.locator('#asc-try-it-result');
			await result.waitFor({ state: 'visible' });
			await page.waitForFunction(() => document.activeElement && document.activeElement.id === 'asc-try-it-result');
			if (await result.getAttribute('role') !== 'region') {
				throw new Error('api: the Try it response container needs role="region".');
			}
			if ((await page.locator('#asc-try-it-status').textContent() || '').trim() === '') {
				throw new Error('api: the Try it result status never reached the #asc-try-it-status live region.');
			}
			await check(`${entry.name} [after Try it]`, url);
		}

		// Copy feedback is announced through a role="status" region; check
		// the page after a copy so that state is covered too.
		const copy = page.locator('.ai-site-connector-wrap [data-asc-copy]:visible').first();
		if (entry.state === 'pack' && await copy.count() > 0) {
			await copy.click();
			await page.waitForTimeout(200);
			await check(`${entry.name} [after copy]`, url);
		}
	}
} finally {
	await browser.close();
	writeFileSync(report, JSON.stringify({ tabs: results }, null, 2));
}

if (failures > 0) {
	console.error(`${failures} blocking accessibility violation(s). Report: ${report}`);
	process.exit(1);
}
console.log(`Admin accessibility check passed. Report: ${report}`);
