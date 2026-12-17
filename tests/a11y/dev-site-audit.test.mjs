/**
 * The dev-site admin audit runs axe with the CI gate's policy (R5UX-30).
 * No browser: checks the option parsing and the violation split that
 * bin/dev-site/admin-audit.cjs applies to every tab.
 * Run with: node --test tests/a11y/dev-site-audit.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import audit from '../../bin/dev-site/admin-audit.cjs';
import * as rules from './axe-rules.mjs';

test('axe runs by default and blocks at serious and critical', () => {
	const opts = audit.parseOptions(['/tmp/out'], {});
	assert.equal(opts.out, '/tmp/out');
	assert.equal(opts.axe, true);
	assert.deepEqual(opts.failOn, ['serious', 'critical']);
});

test('--no-axe and ASC_DEV_AUDIT_AXE=0 skip the axe pass', () => {
	assert.equal(audit.parseOptions(['--no-axe', '/tmp/out'], {}).axe, false);
	assert.equal(audit.parseOptions(['--no-axe', '/tmp/out'], {}).out, '/tmp/out');
	for (const value of ['0', 'false', 'off', 'NO']) {
		assert.equal(audit.parseOptions(['/tmp/out'], { ASC_DEV_AUDIT_AXE: value }).axe, false, value);
	}
	assert.equal(audit.parseOptions(['/tmp/out'], { ASC_DEV_AUDIT_AXE: '1' }).axe, true);
});

test('ASC_DEV_AUDIT_AXE_FAIL_ON=none reports without failing', () => {
	assert.deepEqual(audit.parseOptions(['/tmp/out'], { ASC_DEV_AUDIT_AXE_FAIL_ON: 'none' }).failOn, []);
	assert.deepEqual(audit.parseOptions(['/tmp/out'], { ASC_DEV_AUDIT_AXE_FAIL_ON: 'critical' }).failOn, ['critical']);
});

test('the audit uses the CI gate rules: WCAG blocks, best-practice reports', () => {
	assert.equal(pathToFileURL(audit.AXE_RULES).href, new URL('./axe-rules.mjs', import.meta.url).href);
	const node = { target: ['#x'], failureSummary: 'Fix it' };
	const violations = [
		{ id: 'color-contrast', impact: 'serious', help: 'Contrast', helpUrl: 'u', tags: ['wcag2aa'], nodes: [node] },
		{ id: 'label', impact: 'moderate', help: 'Label', helpUrl: 'u', tags: ['wcag2a'], nodes: [node] },
		{ id: 'region', impact: 'serious', help: 'Landmarks', helpUrl: 'u', tags: ['best-practice'], nodes: [node] },
	];
	const summary = audit.summarizeAxe(violations, ['serious', 'critical'], rules);
	assert.deepEqual(summary.blocking.map((v) => v.id), ['color-contrast']);
	assert.deepEqual(summary.advisory.map((v) => v.id), ['region']);
	assert.equal(summary.violations.length, 3);
	assert.deepEqual(summary.violations[0].nodes, [{ target: ['#x'], summary: 'Fix it' }]);
});

const fakeAxe = (analyze) => ({
	rules,
	AxeBuilder: class {
		include() { return this; }
		withTags(tags) { assert.deepEqual(tags, rules.AXE_TAGS); return this; }
		analyze() { return analyze(); }
	},
});

test('a tab axe cannot check is a finding, not an aborted audit', async () => {
	const a11y = await audit.runAxe({}, fakeAxe(async () => { throw new Error('No elements found for include in page Context\nstack'); }), ['serious']);
	assert.equal(a11y.finding, 'axe could not run: No elements found for include in page Context');
	assert.deepEqual(a11y.violations, []);
});

test('blocking violations become the tab finding; best-practice does not', async () => {
	const node = { target: ['#x'], failureSummary: 'Fix it' };
	const violations = [
		{ id: 'color-contrast', impact: 'serious', help: 'Contrast', helpUrl: 'u', tags: ['wcag2aa'], nodes: [node] },
		{ id: 'heading-order', impact: 'moderate', help: 'Headings', helpUrl: 'u', tags: ['best-practice'], nodes: [node] },
	];
	const a11y = await audit.runAxe({}, fakeAxe(async () => ({ violations })), ['serious', 'critical']);
	assert.equal(a11y.finding, '1 axe violation(s): color-contrast (serious)');
	const clean = await audit.runAxe({}, fakeAxe(async () => ({ violations: violations.slice(1) })), ['serious', 'critical']);
	assert.equal(clean.finding, '');
	assert.deepEqual(clean.advisory.map((v) => v.id), ['heading-order']);
});

test('the audit passes the CI gate tags to axe and covers every tab', () => {
	const source = readFileSync(fileURLToPath(new URL('../../bin/dev-site/admin-audit.cjs', import.meta.url)), 'utf8');
	assert.match(source, /\.withTags\(axe\.rules\.AXE_TAGS\)/);
	assert.match(source, /await runAxe\(page, axe, opts\.failOn\)/);
	assert.match(source, /\.include\('\.ai-site-connector-wrap'\)/);
	const gate = readFileSync(fileURLToPath(new URL('./admin-a11y.mjs', import.meta.url)), 'utf8');
	const gateTabs = gate.match(/\|\| '([a-z,]+)'\)/)[1].split(',');
	assert.deepEqual([...audit.tabs].sort(), [...gateTabs].sort());
});
