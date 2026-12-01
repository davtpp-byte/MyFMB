/*
 * Browser flows against the running app (Apache + MariaDB in CI). Each user has its own browser context,
 * signs in with the real password and authenticator code, and is checked on what the page shows.
 * Run:  node flows.mjs   (env: FMB_BASE_URL, CHROME_PATH, FMB_E2E_ADMIN_PASSWORD)
 * Writes screenshots and results.json to ./out. Exits non-zero on the first failed check.
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import puppeteer from 'puppeteer-core';

const here = path.dirname(fileURLToPath(import.meta.url));
const out = path.join(here, 'out');
fs.mkdirSync(out, { recursive: true });
const BASE = process.env.FMB_BASE_URL || 'http://127.0.0.1:8080';
const ADMIN = { email: 'ops@example.test', password: process.env.FMB_E2E_ADMIN_PASSWORD || 'Long-enough-password-1' };
const seed = JSON.parse(fs.readFileSync(path.join(out, 'seed.json'), 'utf8'));
const CUSTOMER_PASSWORD = seed.password;
const ids = seed.ids;
const [EMAIL_INCLUDE, EMAIL_NONE, EMAIL_REJECT, EMAIL_NOCHOICE] = seed.people;
const golden = JSON.parse(fs.readFileSync(path.join(here, '..', 'fixtures', 'history-golden.json'), 'utf8'));
/** Original TypeScript history for the include customer (identity golden.one@example.test). */
const originalEvents = golden.history['golden.one@example.test'].events;
/** Sum of original generated amounts for one account, for postings dated before `before` (ISO instant). */
function originalSum(account, before) {
  const cut = Date.parse(before);
  return originalEvents.filter((e) => e.account === account && Date.parse(e.date) < cut).reduce((t, e) => t + e.amount, 0);
}

// ---- TOTP (RFC 6238, SHA-1, 6 digits, 30 s) -----------------------------------------------------------
const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
function base32Decode(s) {
  let bits = 0, value = 0; const bytes = [];
  for (const ch of s.toUpperCase().replace(/[^A-Z2-7]/g, '')) {
    value = (value << 5) | B32.indexOf(ch); bits += 5;
    if (bits >= 8) { bytes.push((value >>> (bits - 8)) & 0xff); bits -= 8; }
  }
  return Buffer.from(bytes);
}
function totpAt(keyBuf, unixSeconds) {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(unixSeconds / 30)));
  const h = crypto.createHmac('sha1', keyBuf).update(counter).digest();
  const o = h[h.length - 1] & 0x0f;
  const bin = ((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3];
  return String(bin % 1_000_000).padStart(6, '0');
}
// Self-check against the RFC 6238 SHA-1 vector (secret "12345678901234567890", T=59 -> 287082).
if (totpAt(Buffer.from('12345678901234567890'), 59) !== '287082') throw new Error('TOTP self-test failed');

// ---- harness -------------------------------------------------------------------------------------------
const results = [];
let page;
async function step(name, fn) {
  try {
    await fn();
    results.push({ name, ok: true });
    console.log(`ok   ${name}`);
  } catch (err) {
    results.push({ name, ok: false, error: String(err && err.message) });
    console.log(`FAIL ${name}: ${err && err.message}`);
    console.log(`::error title=browser-flow::${name}: ${String(err && err.message).replace(/\s+/g, ' ')}`);
    try { await page.screenshot({ path: path.join(out, `fail-${results.length}.png`), fullPage: true }); } catch {}
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(results, null, 2));
    throw err;
  }
}
const expect = (cond, msg) => { if (!cond) throw new Error(msg); };
const bodyText = () => page.evaluate(() => document.body.textContent);
async function expectText(t) {
  const txt = await bodyText();
  expect(txt.includes(t), `page should contain "${t}"`);
}
/** True when an element whose own text is exactly the label is on the page (a row badge, not the banner copy). */
const hasBadge = (label) => page.$$eval('span', (els, l) => els.some((el) => el.textContent.trim() === l), label);
async function notice() {
  await page.waitForSelector('[role=status], [role=alert]', { timeout: 10000 });
  return page.$eval('[role=status], [role=alert]', (el) => el.textContent.trim());
}
async function go(p) {
  await page.goto(BASE + p, { waitUntil: 'load' });
}
async function submitAndWait(selector) {
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(selector)]);
}
async function signIn(identifier, password) {
  await go('/login');
  await page.type('input[name=identifier]', identifier);
  await page.type('input[name=password]', password);
  await submitAndWait('form[action="/login"] button');
}
/** First sign-in: enrol the authenticator from the setup key shown on the page, then confirm a code. */
async function enrolAuthenticator() {
  await page.waitForSelector('[data-testid=totp-secret]');
  const secret = await page.$eval('[data-testid=totp-secret]', (el) => el.textContent);
  const code = totpAt(base32Decode(secret), Date.now() / 1000);
  await page.type('form[action="/mfa/setup"] input[name=code]', code);
  await submitAndWait('form[action="/mfa/setup"] button');
}
async function newCustomerPage() {
  const ctx = await browser.createBrowserContext();
  const p = await ctx.newPage();
  await p.setViewport({ width: 1280, height: 900 });
  return p;
}
function cents(text) {
  const m = /-?\$([\d,]+)\.(\d{2})/.exec(text);
  if (!m) return null;
  const v = Number(m[1].replace(/,/g, '')) * 100 + Number(m[2]);
  return text.trim().startsWith('-') || /-\$/.test(m[0]) ? -v : v;
}

// ---- browser -------------------------------------------------------------------------------------------
let browser;
async function launch() {
  if (process.env.CHROME_PATH) {
    return puppeteer.launch({ executablePath: process.env.CHROME_PATH, headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  }
  const { createRequire } = await import('node:module');
  const require = createRequire(import.meta.url);
  const chromium = require('@sparticuz/chromium');
  const exe = await chromium.default.executablePath();
  return puppeteer.launch({ executablePath: exe, headless: true, args: chromium.default.args });
}

browser = await launch();
try {
  // Customers who have not been decided yet cannot sign in.
  const pendingCtx = await newCustomerPage();
  page = pendingCtx;
  await step('pending customer is told the enrollment awaits approval', async () => {
    await signIn(EMAIL_NONE, CUSTOMER_PASSWORD);
    await expectText('waiting for administrator approval');
  });

  // ---- admin ----
  const adminPage = await newCustomerPage();
  page = adminPage;
  await step('admin signs in with password and enrols an authenticator', async () => {
    await signIn(ADMIN.email, ADMIN.password);
    await enrolAuthenticator();
    expect(page.url().endsWith('/dashboard'), `expected dashboard, got ${page.url()}`);
    expect(await page.$('[data-fictional-banner]'), 'fictional banner must show on every page');
    await page.screenshot({ path: path.join(out, 'admin-dashboard.png'), fullPage: true });
  });

  await step('approvals page lists enrollments and customers', async () => {
    await go('/admin');
    await expectText('Enrollments awaiting review');
    await expectText('Customers and history');
    expect(await page.$(`article[data-enrollment="${ids.include}"]`), 'include enrollment listed');
    await page.screenshot({ path: path.join(out, 'admin-approvals.png'), fullPage: true });
  });

  await step('approving without choosing a history option is refused', async () => {
    await page.click(`article[data-enrollment="${ids.nochoice}"] button[value=approve]`);
    await page.waitForNavigation({ waitUntil: 'load' });
    expect((await notice()).includes('Choose whether to include standard history'), 'refusal notice');
    await go('/admin');
    await expectText('Enrollments awaiting review');
  });

  await step('approve with "Include standard history" creates fictional history', async () => {
    await page.click(`article[data-enrollment="${ids.include}"] input[value=include]`);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-enrollment="${ids.include}"] button[value=approve]`)]);
    expect((await notice()) === 'Enrollment approved. Standard history was added.', 'include notice');
    const row = await page.$eval(`tr[data-customer="${ids.include}"]`, (tr) => [...tr.querySelectorAll('td')].map((td) => td.textContent.trim()));
    expect(Number(row[1]) === 2, `two accounts expected, row=${row}`);
    expect(Number(row[2]) > 1000, `fictional rows expected, row=${row}`);
    expect(row[3].startsWith('Running'), 'history running');
  });

  await step('approve with "No history" creates no accounts', async () => {
    await go('/admin');
    await page.click(`article[data-enrollment="${ids.none}"] input[value=none]`);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-enrollment="${ids.none}"] button[value=approve]`)]);
    expect((await notice()) === 'Enrollment approved. No history was added.', 'none notice');
    const row = await page.$eval(`tr[data-customer="${ids.none}"]`, (tr) => [...tr.querySelectorAll('td')].map((td) => td.textContent.trim()));
    expect(Number(row[1]) === 0 && Number(row[2]) === 0, `no accounts or rows expected, row=${row}`);
  });

  await step('reject marks the enrollment rejected', async () => {
    await go('/admin');
    await page.click(`article[data-enrollment="${ids.reject}"] button[value=reject]`);
    await page.waitForNavigation({ waitUntil: 'load' });
    expect((await notice()) === 'Enrollment rejected.', 'reject notice');
    expect(!(await page.$(`article[data-enrollment="${ids.reject}"]`)), 'rejected enrollment leaves the queue');
  });

  await step('pausing and resuming history for a customer updates the screen', async () => {
    await go('/admin');
    const rowSel = `tr[data-customer="${ids.include}"]`;
    const before = await page.$eval(rowSel, (tr) => [...tr.querySelectorAll('td')][2].textContent.trim());
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${rowSel} form[action="/admin/customers/history"] button`)]);
    expect((await notice()) === 'Automatic history paused for this customer.', 'pause notice');
    expect((await page.$eval(rowSel, (tr) => tr.textContent)).includes('Paused'), 'row shows Paused');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${rowSel} form[action="/admin/customers/history"] button`)]);
    expect((await notice()) === 'Automatic history resumed for this customer.', 'resume notice');
    const after = await page.$eval(rowSel, (tr) => [...tr.querySelectorAll('td')][2].textContent.trim());
    expect(before === after, 'pausing does not delete or add fictional rows');
  });

  await step('approvals page fits a phone-width screen without sideways scrolling', async () => {
    await page.setViewport({ width: 390, height: 844 });
    await go('/admin');
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    if (overflow > 1) {
      const widest = await page.evaluate(() => [...document.querySelectorAll('body *')]
        .map((el) => ({ w: el.getBoundingClientRect().right, tag: el.tagName.toLowerCase(), cls: (el.className && el.className.baseVal === undefined ? el.className : '').toString().slice(0, 80), text: (el.textContent || '').trim().slice(0, 40) }))
        .filter((x) => x.w > window.innerWidth + 1).sort((a, b) => b.w - a.w).slice(0, 4));
      const unclipped = await page.evaluate(() => [...document.querySelectorAll('body *')].filter((el) => {
        if (el.getBoundingClientRect().right <= window.innerWidth + 1) return false;
        for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
          const o = getComputedStyle(p).overflowX;
          if (o === 'auto' || o === 'hidden' || o === 'scroll') return false;
        }
        return true;
      }).slice(0, 6).map((el) => ({ tag: el.tagName.toLowerCase(), cls: String(el.className).slice(0, 80), right: Math.round(el.getBoundingClientRect().right), text: (el.textContent || '').trim().slice(0, 40) })));
      widest.push({ unclipped });
      throw new Error(`page overflows by ${overflow}px; widest: ${JSON.stringify(widest)}`);
    }
    await page.screenshot({ path: path.join(out, 'admin-phone.png'), fullPage: true });
    await page.setViewport({ width: 1280, height: 900 });
  });

  // ---- customers ----
  const includeCtx = await newCustomerPage();
  page = includeCtx;
  await step('customer with history signs in and sees simulated balances and labels', async () => {
    await signIn(EMAIL_INCLUDE, CUSTOMER_PASSWORD);
    await enrolAuthenticator();
    expect(page.url().endsWith('/dashboard'), `expected dashboard, got ${page.url()}`);
    expect(await page.$('[data-fictional-banner]'), 'fictional banner');
    expect(await hasBadge('Simulated'), 'generated rows carry a Simulated badge');
    await page.screenshot({ path: path.join(out, 'customer-dashboard.png'), fullPage: true });
  });

  await step('September 2026 statement reconciles to the original generated history', async () => {
    // Fully inside the generated history, so later continuation (which depends on the clock) cannot change it.
    await go('/statements');
    expect(await page.$('[data-simulated-statement]'), 'statements index is labelled simulated');
    const links = await page.$$('a[href$="/2026-09"]');
    expect(links.length === 2, `expected September 2026 statements for two accounts, found ${links.length}`);
    const hrefs = await Promise.all(links.map((l) => l.evaluate((a) => a.getAttribute('href'))));
    for (const href of hrefs) {
      await go(href);
      expect((await bodyText()).includes('SIMULATED STATEMENT'), 'statement is banner-labelled');
      const name = await page.$eval('h1', (h) => h.textContent.trim());
      const account = name.includes('Everyday Checking') ? 'CHECKING' : name.includes('High-Yield Savings') ? 'SAVINGS' : null;
      expect(account, `unexpected statement account: ${name}`);
      const opening = await page.$eval('[data-testid=statement-opening]', (el) => el.textContent.trim());
      const closing = await page.$eval('[data-testid=statement-closing]', (el) => el.textContent.trim());
      expect(cents(opening) === originalSum(account, '2026-09-01T00:00:00Z'), `${account} opening must equal the original balance at 1 Sep 2026`);
      expect(cents(closing) === originalSum(account, '2026-10-01T00:00:00Z'), `${account} closing must equal the original balance at 30 Sep 2026`);
      const [, credits, debits] = await page.$$eval('dl dd', (els) => els.map((el) => el.textContent.trim()));
      expect(cents(opening) + cents(credits) + cents(debits) === cents(closing), 'opening + credits + debits must equal closing');
      expect(await hasBadge('Simulated'), 'statement rows carry a Simulated badge');
      await page.screenshot({ path: path.join(out, `statement-${account.toLowerCase()}-2026-09.png`), fullPage: true });
    }
  });

  await step('customer dashboard fits a phone-width screen', async () => {
    await page.setViewport({ width: 390, height: 844 });
    await go('/dashboard');
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow <= 1, `dashboard overflows by ${overflow}px`);
    await page.setViewport({ width: 1280, height: 900 });
  });

  const noneCtx = await newCustomerPage();
  page = noneCtx;
  await step('customer approved with "No history" sees an empty dashboard', async () => {
    await signIn(EMAIL_NONE, CUSTOMER_PASSWORD);
    await enrolAuthenticator();
    await expectText('No accounts yet.');
  });

  const rejectCtx = await newCustomerPage();
  page = rejectCtx;
  await step('rejected customer is refused at sign-in', async () => {
    await signIn(EMAIL_REJECT, CUSTOMER_PASSWORD);
    await expectText('This enrollment was not approved.');
  });

  const noChoiceCtx = await newCustomerPage();
  page = noChoiceCtx;
  await step('customer whose decision was refused is still waiting', async () => {
    await signIn(EMAIL_NOCHOICE, CUSTOMER_PASSWORD);
    await expectText('waiting for administrator approval');
  });
} finally {
  fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(results, null, 2));
  await browser.close();
}
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
