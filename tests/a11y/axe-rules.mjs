/**
 * Which axe results fail the admin a11y check (R5UX-13).
 *
 * WCAG 2.0/2.1 A and AA rules block at the configured impacts. axe
 * "best-practice" rules (heading-order, landmarks, ...) run too, but a rule
 * that carries no WCAG tag is report-only: printed, never blocking.
 */

/** axe tags whose rules can fail the run. */
export const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

/** Tags passed to AxeBuilder.withTags(). */
export const AXE_TAGS = [...WCAG_TAGS, 'best-practice'];

/**
 * @param {{tags: string[]}} violation An axe violation.
 * @returns {boolean} True when the rule only reports.
 */
export function isReportOnly(violation) {
	return !(violation.tags || []).some((t) => WCAG_TAGS.includes(t));
}

/**
 * @param {Array<{impact: string, reportOnly: boolean}>} violations Mapped violations.
 * @param {string[]} failOn Impacts that fail the run.
 * @returns {{blocking: object[], advisory: object[]}}
 */
export function splitViolations(violations, failOn) {
	return {
		blocking: violations.filter((v) => !v.reportOnly && failOn.includes(v.impact)),
		advisory: violations.filter((v) => v.reportOnly),
	};
}
