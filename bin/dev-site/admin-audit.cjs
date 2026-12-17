// Headless audit of every AI Site Connector admin tab on the local dev site,
// at desktop (1280 px) and phone (375 px) widths. Run it through
// `bin/dev-site.sh audit [--no-axe] [OUT_DIR]`, which supplies the site URL
// and admin credentials as environment variables and the module path.
//
// Per tab it reports horizontal page overflow, visible form controls without
// an accessible name, duplicate id attributes, PHP warnings in the page,
// JavaScript errors and HTTP >= 400 responses. Screenshots and report.json
// go to OUT_DIR. Exits 1 when any tab has a finding.
//
// It also runs axe-core on the plugin markup of every tab (R5UX-30), with the
// policy of the CI gate tests/a11y/admin-a11y.mjs (tests/a11y/axe-rules.mjs):
// WCAG 2.0/2.1 A and AA violations at a blocking impact are findings, axe
// best-practice rules are printed and stored in report.json but never fail.
// The CI gate runs on php -S; this site serves loopback requests properly, so
// it is the harness that reaches every tab as a real install renders it.
//
//   --no-axe or ASC_DEV_AUDIT_AXE=0     skip the axe pass
//   ASC_DEV_AUDIT_AXE_FAIL_ON           impacts that fail (default
//                                       serious,critical; "none" reports only)
'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

const tabs = ['onboarding', 'overview', 'connection', 'wizard', 'credentials', 'permissions', 'audit', 'api', 'diagnostics', 'export', 'docs'];
const AXE_RULES = path.join(__dirname, '..', '..', 'tests', 'a11y', 'axe-rules.mjs');

/**
 * Command line and environment options.
 *
 * @param {string[]} argv Arguments after the script path.
 * @param {object} env Environment.
 * @returns {{out: string, axe: boolean, failOn: string[]}}
 */
function parseOptions(argv, env) {
  const off = ['0', 'false', 'no', 'off'];
  const failOn = (env.ASC_DEV_AUDIT_AXE_FAIL_ON || 'serious,critical')
    .split(',').map((s) => s.trim()).filter((s) => s && s !== 'none');
  return {
    out: argv.find((a) => !a.startsWith('--')) || '',
    axe: !argv.includes('--no-axe') && !off.includes(String(env.ASC_DEV_AUDIT_AXE || '1').trim().toLowerCase()),
    failOn,
  };
}

/**
 * Map axe violations and split them with the CI gate's rules.
 *
 * @param {object[]} violations axe-core result violations.
 * @param {string[]} failOn Impacts that block.
 * @param {{isReportOnly: Function, splitViolations: Function}} rules tests/a11y/axe-rules.mjs.
 * @returns {{violations: object[], blocking: object[], advisory: object[]}}
 */
function summarizeAxe(violations, failOn, rules) {
  const mapped = violations.map((v) => ({
    id: v.id,
    impact: v.impact,
    help: v.help,
    helpUrl: v.helpUrl,
    reportOnly: rules.isReportOnly(v),
    nodes: v.nodes.map((n) => ({ target: n.target, summary: n.failureSummary })),
  }));
  return { violations: mapped, ...rules.splitViolations(mapped, failOn) };
}

function inspectPage() {
  const visible = (el) => !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
  const wrap = document.querySelector('.ai-site-connector-wrap') || document.body;
  const named = (el) => {
    if (el.getAttribute('aria-label') || el.getAttribute('aria-labelledby') || el.title) return true;
    if (el.id && document.querySelector('label[for="' + CSS.escape(el.id) + '"]')) return true;
    return !!el.closest('label') || ['submit', 'button', 'reset'].includes(el.type);
  };
  const unlabeled = [...wrap.querySelectorAll('input:not([type=hidden]), select, textarea')]
    .filter(visible).filter((el) => !named(el))
    .map((el) => el.tagName.toLowerCase() + '[name=' + (el.name || '') + ']');
  const ids = [...document.querySelectorAll('[id]')].map((el) => el.id);
  const duplicateIds = [...new Set(ids.filter((id, i) => ids.indexOf(id) !== i))];
  return {
    overflowX: document.documentElement.scrollWidth - window.innerWidth,
    unlabeled,
    duplicateIds,
    phpNoise: /(Warning|Notice|Deprecated|Fatal error):/.test(document.body.innerText),
  };
}

/**
 * Run axe on the plugin markup of the current page. A page axe cannot check
 * (no .ai-site-connector-wrap, e.g. an error screen) is a finding for that
 * tab instead of aborting the whole audit.
 *
 * @param {object} page Playwright page.
 * @param {{AxeBuilder: Function, rules: object}} axe Builder and axe-rules.mjs.
 * @param {string[]} failOn Impacts that block.
 * @returns {Promise<{violations: object[], blocking: object[], advisory: object[], finding: string}>}
 */
async function runAxe(page, axe, failOn) {
  let result;
  try {
    result = await new axe.AxeBuilder({ page })
      .include('.ai-site-connector-wrap')
      .withTags(axe.rules.AXE_TAGS)
      .analyze();
  } catch (e) {
    const message = String((e && e.message) || e).split('\n')[0].slice(0, 200);
    return { violations: [], blocking: [], advisory: [], finding: 'axe could not run: ' + message };
  }
  const summary = summarizeAxe(result.violations, failOn, axe.rules);
  summary.finding = summary.blocking.length
    ? summary.blocking.length + ' axe violation(s): ' + summary.blocking.map((v) => v.id + ' (' + v.impact + ')').join(', ')
    : '';
  return summary;
}

async function auditViewport(browser, label, viewport, report, ctx) {
  const { base, user, pass, out, opts, axe } = ctx;
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  let events = [];
  page.on('console', (m) => { if (m.type() === 'error') events.push('console: ' + m.text().slice(0, 200)); });
  page.on('pageerror', (e) => events.push('pageerror: ' + String(e).slice(0, 200)));
  page.on('response', (r) => { if (r.status() >= 400) events.push('http ' + r.status() + ' ' + r.url()); });

  await page.goto(base + '/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', pass);
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  if (!page.url().includes('/wp-admin')) throw new Error('wp-admin login failed');

  for (const tab of tabs) {
    events = [];
    const response = await page.goto(base + '/wp-admin/tools.php?page=ai-site-connector&tab=' + tab, { waitUntil: 'networkidle' });
    const facts = await page.evaluate(inspectPage);
    await page.screenshot({ path: path.join(out, label + '-' + tab + '.png'), fullPage: true });
    const findings = [];
    if (response.status() !== 200) findings.push('HTTP ' + response.status());
    if (facts.overflowX > 0) findings.push('page overflows by ' + facts.overflowX + 'px');
    if (facts.unlabeled.length) findings.push(facts.unlabeled.length + ' unlabeled control(s)');
    if (facts.duplicateIds.length) findings.push('duplicate ids: ' + facts.duplicateIds.join(', '));
    if (facts.phpNoise) findings.push('PHP warning text in page');
    if (events.length) findings.push(events.length + ' JS/HTTP error(s)');
    const a11y = axe ? await runAxe(page, axe, opts.failOn) : null;
    if (a11y && a11y.finding) findings.push(a11y.finding);
    report.push({ viewport: label, tab, findings, ...facts, events, axe: a11y && a11y.violations });
    console.log((label + ' ').padEnd(8) + tab.padEnd(12) + (findings.join('; ') || 'ok'));
    if (a11y) {
      for (const v of a11y.advisory) {
        console.log('         [best-practice, report-only, ' + v.impact + '] ' + v.id + ': ' + v.help);
      }
    }
  }
  await context.close();
}

async function main() {
  const base = process.env.ASC_DEV_URL;
  const user = process.env.ASC_DEV_ADMIN_USER;
  const pass = process.env.ASC_DEV_ADMIN_PASSWORD;
  const opts = parseOptions(process.argv.slice(2), process.env);
  const out = opts.out;
  if (!base || !user || !pass || !out) {
    console.error('usage: bin/dev-site.sh audit [--no-axe] [OUT_DIR]');
    process.exit(2);
  }
  fs.mkdirSync(out, { recursive: true });

  const { chromium } = require('playwright');
  let axe = null;
  if (opts.axe) {
    axe = {
      AxeBuilder: require('@axe-core/playwright').AxeBuilder,
      rules: await import(pathToFileURL(AXE_RULES).href),
    };
    console.log('axe: WCAG A/AA blocking at ' + (opts.failOn.join(',') || 'none') + '; best-practice report-only');
  } else {
    console.log('axe: skipped');
  }

  const browser = await chromium.launch({ headless: true });
  const report = [];
  const ctx = { base, user, pass, out, opts, axe };
  try {
    await auditViewport(browser, 'desktop', { width: 1280, height: 900 }, report, ctx);
    await auditViewport(browser, 'phone', { width: 375, height: 812 }, report, ctx);
  } finally {
    await browser.close();
  }
  fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify(report, null, 2));
  const failing = report.filter((r) => r.findings.length).length;
  console.log(failing ? failing + ' tab view(s) with findings; details in ' + out : 'all tabs clean');
  process.exit(failing ? 1 : 0);
}

module.exports = { parseOptions, summarizeAxe, runAxe, tabs, AXE_RULES };

if (require.main === module) {
  main().catch((e) => {
    console.error(e);
    process.exit(2);
  });
}
