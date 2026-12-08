#!/usr/bin/env node
/**
 * Automated accessibility check of the AI Site Connector admin tabs (UX-36).
 *
 * Signs in to a disposable WordPress site, opens each admin tab and runs
 * axe-core (WCAG 2.0/2.1 A and AA rules) on the plugin's own markup
 * (.ai-site-connector-wrap). Serious and critical violations fail the run;
 * everything found is written to the JSON report.
 *
 * Environment:
 *   ASC_A11Y_URL       Site URL, e.g. http://127.0.0.1:8765 (required)
 *   ASC_A11Y_USER      Administrator login (required)
 *   ASC_A11Y_PASSWORD  Its password (required; a disposable fixture value)
 *   ASC_A11Y_TABS      Comma-separated tab keys (default: the offline tabs)
 *   ASC_A11Y_REPORT    JSON report path (default: ./a11y-report.json)
 *   ASC_A11Y_FAIL_ON   Comma-separated impacts that fail (default: serious,critical;
 *                      "none" reports without failing)
 */
import { writeFileSync } from 'node:fs';
import { chromium } from 'playwright';
import { AxeBuilder } from '@axe-core/playwright';

const base = (process.env.ASC_A11Y_URL || '').replace(/\/+$/, '');
const user = process.env.ASC_A11Y_USER || '';
const password = process.env.ASC_A11Y_PASSWORD || '';
// Tabs that render without loopback or GitHub requests: PHP's built-in
// server is single-threaded, so a loopback from the page would deadlock.
const tabs = (process.env.ASC_A11Y_TABS || 'wizard,credentials,permissions,audit,api,export,docs')
	.split(',').map((t) => t.trim()).filter(Boolean);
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
	await page.goto(`${base}/wp-login.php`, { waitUntil: 'domcontentloaded' });
	await page.fill('#user_login', user);
	await page.fill('#user_pass', password);
	await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);

	for (const tab of tabs) {
		const url = `${base}/wp-admin/tools.php?page=ai-site-connector&tab=${encodeURIComponent(tab)}`;
		await page.goto(url, { waitUntil: 'networkidle' });
		await page.waitForSelector('.ai-site-connector-wrap');
		const axe = await new AxeBuilder({ page })
			.include('.ai-site-connector-wrap')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		const violations = axe.violations.map((v) => ({
			id: v.id,
			impact: v.impact,
			help: v.help,
			helpUrl: v.helpUrl,
			nodes: v.nodes.map((n) => ({ target: n.target, summary: n.failureSummary })),
		}));
		const blocking = violations.filter((v) => failOn.includes(v.impact));
		failures += blocking.length;
		results.push({ tab, url, violations });
		console.log(`${tab}: ${violations.length} violation(s), ${blocking.length} blocking`);
		for (const v of violations) {
			if (process.env.GITHUB_ACTIONS) {
				// Workflow annotation, so report-only runs are still visible.
				console.log(`::warning title=a11y ${tab}::[${v.impact}] ${v.id}: ${v.help} (${v.nodes.length} node(s))`);
			}
		}
		for (const v of blocking) {
			console.log(`  [${v.impact}] ${v.id}: ${v.help}`);
			for (const n of v.nodes.slice(0, 5)) {
				console.log(`    ${n.target.join(' ')}`);
			}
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
