/**
 * WordPress login for the admin accessibility check (R5UX-06).
 *
 * The first request to a cold php -S site can be slow (opcache warm-up,
 * first-run upgrade checks), and a single 30 s waitForURL flaked in CI on
 * 2026-12-15. The login is tried twice with a longer wait, and a failure
 * reports where the browser ended up instead of a bare timeout.
 */

export const LOGIN_TIMEOUT_MS = 60000;
export const LOGIN_ATTEMPTS = 2;

/**
 * Describe the page after a failed login attempt: URL, title and any
 * #login_error text, so a CI log says why the redirect did not happen.
 *
 * @param {import('playwright').Page} page Playwright page.
 * @returns {Promise<string>} One-line diagnostic.
 */
export async function describeLoginPage(page) {
	const parts = [`url=${page.url()}`];
	try {
		parts.push(`title=${JSON.stringify(await page.title())}`);
	} catch (error) {
		parts.push(`title=<unavailable: ${error.message}>`);
	}
	try {
		const notice = page.locator('#login_error');
		if (await notice.count() > 0) {
			parts.push(`login_error=${JSON.stringify((await notice.first().innerText()).trim())}`);
		}
	} catch (error) {
		parts.push(`login_error=<unavailable: ${error.message}>`);
	}
	return parts.join(' ');
}

/**
 * Sign in and wait until wp-admin loads, retrying once.
 *
 * @param {import('playwright').Page} page     Playwright page.
 * @param {object}                    options  base, user, password; optional
 *                                             timeout, attempts and log.
 * @returns {Promise<void>}
 */
export async function login(page, { base, user, password, timeout = LOGIN_TIMEOUT_MS, attempts = LOGIN_ATTEMPTS, log = console.error }) {
	const failures = [];
	for (let attempt = 1; attempt <= attempts; attempt++) {
		try {
			await page.goto(`${base}/wp-login.php`, { waitUntil: 'domcontentloaded', timeout });
			await page.fill('#user_login', user, { timeout });
			await page.fill('#user_pass', password, { timeout });
			await Promise.all([
				page.waitForURL(/\/wp-admin\//, { timeout }),
				page.click('#wp-submit', { timeout }),
			]);
			return;
		} catch (error) {
			const where = await describeLoginPage(page);
			const message = `login attempt ${attempt}/${attempts} failed: ${error.message.split('\n')[0]} (${where})`;
			failures.push(message);
			log(message);
		}
	}
	throw new Error(`Could not sign in to ${base}/wp-login.php after ${attempts} attempt(s):\n  ${failures.join('\n  ')}`);
}
