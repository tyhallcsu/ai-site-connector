/**
 * Unit test for the a11y blocking rules (R5UX-13). No browser.
 * Run with: node --test tests/a11y/axe-rules.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { AXE_TAGS, WCAG_TAGS, isReportOnly, splitViolations } from './axe-rules.mjs';

test('best-practice rules are checked', () => {
	assert.ok(AXE_TAGS.includes('best-practice'));
	for (const tag of WCAG_TAGS) {
		assert.ok(AXE_TAGS.includes(tag));
	}
});

test('a best-practice-only rule never blocks, a WCAG rule still does', () => {
	const headingOrder = { id: 'heading-order', impact: 'moderate', tags: ['cat.semantics', 'best-practice'] };
	const region = { id: 'region', impact: 'serious', tags: ['cat.keyboard', 'best-practice'] };
	const contrast = { id: 'color-contrast', impact: 'serious', tags: ['cat.color', 'wcag2aa', 'wcag143'] };
	assert.equal(isReportOnly(headingOrder), true);
	assert.equal(isReportOnly(region), true);
	assert.equal(isReportOnly(contrast), false);

	const mapped = [headingOrder, region, contrast].map((v) => ({ ...v, reportOnly: isReportOnly(v) }));
	const { blocking, advisory } = splitViolations(mapped, ['serious', 'critical']);
	assert.deepEqual(blocking.map((v) => v.id), ['color-contrast']);
	assert.deepEqual(advisory.map((v) => v.id), ['heading-order', 'region']);
});

test('FAIL_ON=none reports WCAG violations without blocking', () => {
	const mapped = [{ id: 'label', impact: 'critical', reportOnly: false }];
	assert.deepEqual(splitViolations(mapped, []).blocking, []);
});
