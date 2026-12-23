/*
 * Browser flows against the running app (Apache + MariaDB in CI). Each user has its own browser context,
 * signs in with the real password and authenticator code, and is checked on what the page shows.
 * Run:  node flows.mjs   (env: FMB_BASE_URL, CHROME_PATH, FMB_E2E_ADMIN_PASSWORD)
 * Writes screenshots and results.json to ./out. Exits non-zero on the first failed check.
 */
import crypto from 'node:crypto';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import puppeteer from 'puppeteer-core';

const here = path.dirname(fileURLToPath(import.meta.url));
const out = path.join(here, 'out');
fs.mkdirSync(out, { recursive: true });
const BASE = process.env.FMB_BASE_URL || 'http://127.0.0.1:8080';
// The application folder: '/fmb.com' when served from a subfolder, '' at the domain root. Selectors use it.
const APP = new URL(BASE).pathname.replace(/\/+$/, '');
const sel = (s) => s.replace('action="/', `action="${APP}/`);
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
// An error that escapes a step (or happens before the first one) must still leave an annotation and the partial results.
const fatal = (where, err) => {
  const msg = String((err && (err.stack || err.message)) || err).replace(/\s+/g, ' ').slice(0, 900);
  console.log(`::error title=browser-flow::${where}: ${msg}`);
  try { fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(results, null, 2)); } catch { /* output folder missing */ }
};
process.on('uncaughtException', (err) => { fatal('uncaught exception', err); process.exit(1); });
process.on('unhandledRejection', (err) => { fatal('unhandled rejection', err); process.exit(1); });
const navLog = [];
let pageSeq = 0;
function trackNavigation(p) {
  const label = `p${++pageSeq}`;
  p.on('framenavigated', (frame) => {
    if (frame === p.mainFrame()) navLog.push(`${label} ${new Date().toISOString().slice(11, 19)} ${frame.url().replace(BASE, '') || '/'}`);
  });
}
let page;
let includeSecret = null;
let adminSecret = null;
// Time of the latest password sign-in attempt. The sign-in limit is 10 attempts per 15 minutes per client address, and every
// browser flow signs in from the same address, so the administration checks wait for that window to end (see below).
let lastPasswordAt = 0;
async function sidewaysScroll(page) {
  // What a person can actually do: scroll the page sideways, and find content cut off outside any scroll container.
  const before = await page.evaluate(() => window.scrollX);
  await page.evaluate(() => window.scrollTo(10000, 0));
  const after = await page.evaluate(() => window.scrollX);
  await page.evaluate(() => window.scrollTo(0, 0));
  const cutOff = await page.evaluate(() => [...document.querySelectorAll('body *')].filter((el) => {
    if (el.getBoundingClientRect().right <= window.innerWidth + 1) return false;
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      const o = getComputedStyle(p).overflowX;
      if (o === 'auto' || o === 'hidden' || o === 'scroll') return false;
    }
    return true;
  }).length);
  return { scrolled: Math.max(0, after - before), cutOff };
}

async function step(name, fn) {
  try {
    await fn();
    results.push({ name, ok: true });
    console.log(`ok   ${name}`);
  } catch (err) {
    const navTail = navLog.slice(-8).join(' | ');
    results.push({ name, ok: false, error: String(err && err.message), navigations: navTail });
    console.log(`FAIL ${name}: ${err && err.message}`);
    console.log(`navigations (latest last): ${navTail}`);
    console.log(`::error title=browser-flow::${name}: ${String(err && err.message).replace(/\s+/g, ' ')} || navigations: ${navTail}`);
    try { await page.screenshot({ path: path.join(out, `fail-${results.length}.png`), fullPage: true }); } catch {}
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(results, null, 2));
    throw err;
  }
}
const expect = (cond, msg) => { if (!cond) throw new Error(msg); };
const ROOT = path.resolve(here, '..', '..', '..');
/** Ledger state from the CI-only helper (real database values, not screen text). */
function ledger(args) {
  // ledger.php refuses unless FMB_E2E_SEED=1 and the database name ends in _ci (CI fixtures only).
  return JSON.parse(execFileSync('php', ['php/tests/browser/ledger.php', ...args], { cwd: ROOT, env: { ...process.env, FMB_E2E_SEED: '1' }, encoding: 'utf8' }));
}
/** Runs the cron command itself, so the notifications come from bin/worker.php exactly as in production. */
function runWorker() {
  return execFileSync('php', ['php/bin/worker.php'], { cwd: ROOT, env: process.env, encoding: 'utf8' });
}
/** Presses one simulator button inside a scope ('[data-sim-message]' or '[data-sim-reply]'), through the real POST route. */
async function simButton(label, scope) {
  const buttons = await page.$$(`${scope} form button`);
  for (const b of buttons) {
    const text = await b.evaluate((el) => el.textContent.trim());
    const hit = label instanceof RegExp ? label.test(text) : text.startsWith(label);
    if (hit) {
      await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), b.click()]);
      return;
    }
  }
  const seen = await page.$$eval(`${scope} form button`, (els) => els.map((el) => el.textContent.trim()));
  const shown = (await page.evaluate(() => document.querySelector('main, body').textContent)).replace(/\s+/g, ' ').trim().slice(0, 300);
  throw new Error(`simulator button "${label}" not found in ${scope} on ${page.url()}; buttons were ${JSON.stringify(seen)}; page shows: ${shown}`);
}
const replyText = () => page.$eval('[data-sim-reply] [role=status]', (el) => el.textContent.trim());
const bodyText = () => page.evaluate(() => document.body.textContent);
async function expectText(t) {
  const txt = await bodyText();
  expect(txt.includes(t), `page should contain "${t}"`);
}
/** True when an element whose own text is exactly the label is on the page (a row badge, not the banner copy). */
const hasBadge = (label) => page.$$eval('span', (els, l) => els.some((el) => el.textContent.trim() === l), label);
async function notice() {
  try {
    await page.waitForSelector('[role=status], [role=alert]', { timeout: 10000 });
  } catch (e) {
    // Show where we ended up and what the page said, so a server error or a redirect is visible in the report.
    const said = (await bodyText()).replace(/\s+/g, ' ').trim().slice(0, 300);
    throw new Error(`no notice on ${page.url()}; page says: "${said}"`);
  }
  return page.$eval('[role=status], [role=alert]', (el) => el.textContent.trim());
}
// The original requires a front and back check image before review. The server never receives the images
// (the file inputs have no name), so a one-pixel PNG is enough to satisfy the browser's required check.
const CHECK_PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
// Reports the first fields the browser would refuse to submit, so a blocked submit names its cause.
async function assertFormValid(p, sel) {
  const invalid = await p.$$eval(`${sel} :invalid`, (els) => els.map((el) => `${el.name || el.dataset.checkInput || el.tagName}: ${el.validationMessage}`));
  if (invalid.length) throw new Error(`form not submittable: ${invalid.join(' | ')}`);
}
async function attachCheckImages(p) {
  const file = path.join(out, 'check-test.png');
  fs.writeFileSync(file, CHECK_PNG);
  for (const input of await p.$$('input[data-check-input]')) await input.uploadFile(file);
}
// Enters a check, attaches both images, reviews on the page (client-side, no request) and submits.
async function submitMobileDeposit(amount, chk) {
  await go('/mobile-deposit');
  await page.type('form[data-deposit-form] input[name=amount]', amount);
  await page.type('form[data-deposit-form] input[name=checkNumber]', chk);
  await attachCheckImages(page);
  await assertFormValid(page, 'form[data-deposit-form]');
  await page.click('form[data-deposit-form] button[name=step][value=review]');
  await page.waitForSelector('button[name=step][value=submit]', { visible: true });
  await submitAndWait('button[name=step][value=submit]');
}
async function go(p) {
  await page.goto(BASE + p, { waitUntil: 'load' });
  // Original review cards are closed disclosures; open them so their controls are clickable.
  // Administrator rows keep their forms in closed disclosures; open them so the fields accept input.
  await page.evaluate(() => document.querySelectorAll('article[data-group] details, [data-customer-row] details, [data-admin-row] details').forEach((d) => { d.open = true; }));
}
async function submitAndWait(selector) {
  // Name the invalid fields when the browser would refuse to submit, instead of waiting for a navigation that never comes.
  const invalid = await page.$eval(selector, (b) => {
    const f = b.form;
    if (!f) return 'the button is not inside a form';
    const bad = [...f.elements].filter((e) => e.willValidate && !e.checkValidity()).map((e) => (e.name || e.type) + ': ' + e.validationMessage);
    return bad.join('; ');
  });
  if (invalid) throw new Error('form not submitted, invalid fields: ' + invalid);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(selector)]);
}
/** Throws with the page's own notice when a sign-in did not leave the sign-in page (for example a refused attempt). */
async function failIfStillOnLogin() {
  if (!new URL(page.url()).pathname.endsWith('/login')) return;
  const said = await page.evaluate(() => (document.querySelector('[role=alert], [role=status]') || document.body).textContent.replace(/\s+/g, ' ').trim().slice(0, 300));
  throw new Error(`sign-in did not leave /login: "${said}"`);
}
async function signIn(identifier, password) {
  await go('/login');
  await page.type('input[name=identifier]', identifier);
  await page.type('input[name=password]', password);
  lastPasswordAt = Date.now();
  await submitAndWait(sel('form[action="/login"] button[type="submit"]'));
}
/** First sign-in: enrol the authenticator from the setup key shown on the page, then confirm a code. */
/** Last authenticator secret and the 30-second step its code was used at, per enrolled customer (latest wins). */
let lastTotp = { secret: null, step: -1 };
async function enrolAuthenticator() {
  await page.waitForSelector('[data-testid=totp-secret]');
  const secret = await page.$eval('[data-testid=totp-secret]', (el) => el.textContent);
  lastTotp = { secret: base32Decode(secret), step: Math.floor(Date.now() / 30000) };
  const code = totpAt(base32Decode(secret), Date.now() / 1000);
  await page.type(sel('form[action="/mfa/setup"] input[name=code]'), code);
  await submitAndWait(sel('form[action="/mfa/setup"] button'));
}
/** A code for a 30-second step later than the last one used, waiting for the window to roll over if needed. */
async function freshTotp() {
  for (let i = 0; i < 40; i++) {
    const step = Math.floor(Date.now() / 30000);
    if (step > lastTotp.step) {
      lastTotp.step = step;
      return totpAt(lastTotp.secret, Date.now() / 1000);
    }
    await new Promise((r) => setTimeout(r, 1000));
  }
  throw new Error('no fresh authenticator window');
}
async function newCustomerPage() {
  const ctx = await browser.createBrowserContext();
  const p = await ctx.newPage();
  await p.setViewport({ width: 1280, height: 900 });
  trackNavigation(p);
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
    adminSecret = lastTotp.secret;
    expect(page.url().endsWith('/dashboard'), `expected dashboard, got ${page.url()}`);
    expect(!(await page.$('[data-fictional-banner]')), 'the replacement banner must not appear on any page');
    await page.screenshot({ path: path.join(out, 'admin-dashboard.png'), fullPage: true });
  });

  await step('approvals page lists enrollments and customers', async () => {
    await go('/admin?view=approvals');
    await expectText('Enrollment applications');
    await expectText('Approvals');
    expect(await page.$(`article[data-enrollment="${ids.include}"]`), 'include enrollment listed');
    await page.screenshot({ path: path.join(out, 'admin-approvals.png'), fullPage: true });
  });

  await step('approving without choosing a history option is refused', async () => {
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-enrollment="${ids.nochoice}"] button[value=approve]`)]);
    expect((await notice()).includes('Choose whether to include standard history'), 'refusal notice');
    await go('/admin?view=approvals');
    await expectText('Enrollment applications');
  });

  await step('approve with "Include standard history" creates fictional history', async () => {
    await page.click(`article[data-enrollment="${ids.include}"] input[value=include]`);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-enrollment="${ids.include}"] button[value=approve]`)]);
    expect((await notice()).includes('Enrollment approved. Standard history was added.'), 'include notice');
    await go(`/admin?view=customers&customer=${ids.include}`);
    const row = await page.$eval(`article[data-customer="${ids.include}"]`, (el) => [el.dataset.accountCount, el.dataset.historyRows, el.textContent]);
    expect(Number(row[0]) === 2, `two accounts expected, row=${row[0]}`);
    expect(Number(row[1]) > 1000, `fictional rows expected, row=${row[1]}`);
    expect(row[2].includes('History running'), 'history running');
  });

  await step('approve with "No history" creates no accounts', async () => {
    await go('/admin?view=approvals');
    await page.click(`article[data-enrollment="${ids.none}"] input[value=none]`);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-enrollment="${ids.none}"] button[value=approve]`)]);
    expect((await notice()).includes('Enrollment approved. No history was added.'), 'none notice');
    await go(`/admin?view=customers&customer=${ids.none}`);
    const row = await page.$eval(`article[data-customer="${ids.none}"]`, (el) => [el.dataset.accountCount, el.dataset.historyRows]);
    expect(Number(row[0]) === 0 && Number(row[1]) === 0, `no accounts or rows expected, row=${row}`);
  });

  await step('reject marks the enrollment rejected', async () => {
    await go('/admin?view=approvals');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-enrollment="${ids.reject}"] button[value=reject]`)]);
    expect((await notice()).includes('Enrollment rejected.'), 'reject notice');
    expect(!(await page.$(`article[data-enrollment="${ids.reject}"]`)), 'rejected enrollment leaves the queue');
  });

  await step('pausing and resuming history for a customer updates the screen', async () => {
    await go(`/admin?view=customers&customer=${ids.include}`);
    const rowSel = `article[data-customer="${ids.include}"]`;
    const before = await page.$eval(rowSel, (el) => el.dataset.historyRows);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${rowSel} form[action="${APP}/admin/customers/history"] button`)]);
    expect((await notice()).includes('Automatic history paused for this customer.'), 'pause notice');
    await go(`/admin?view=customers&customer=${ids.include}`);
    expect((await page.$eval(rowSel, (el) => el.textContent)).includes('History paused'), 'row shows paused');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${rowSel} form[action="${APP}/admin/customers/history"] button`)]);
    expect((await notice()).includes('Automatic history resumed for this customer.'), 'resume notice');
    await go(`/admin?view=customers&customer=${ids.include}`);
    const after = await page.$eval(rowSel, (el) => el.dataset.historyRows);
    expect(before === after, 'pausing does not delete or add fictional rows');
  });

  await step('approvals page fits a phone-width screen without sideways scrolling', async () => {
    await page.setViewport({ width: 390, height: 844 });
    await go('/admin?view=approvals');
    const sw = await sidewaysScroll(page);
    const docWidth = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(docWidth <= 1, `document is ${docWidth}px wider than the screen (scrollWidth, counts clipped content too)`);
    expect(sw.scrolled <= 1, `user can scroll sideways by ${sw.scrolled}px`);
    expect(sw.cutOff === 0, `${sw.cutOff} element(s) cut off outside a scroll container`);
    await page.screenshot({ path: path.join(out, 'admin-phone.png'), fullPage: true });
    await page.setViewport({ width: 1280, height: 900 });
  });

  // ---- admin credits and bulk review ----
  async function fillCredit({ recipientText, method, amount, sender, source, last4 }) {
    await go('/admin?view=bulk');
    const value = await page.$$eval('select[name=recipient] option', (opts, t) => {
      const hit = opts.find((o) => o.textContent.includes(t));
      return hit ? hit.value : '';
    }, recipientText);
    expect(value, `recipient option containing "${recipientText}"`);
    await page.select('select[name=recipient]', value);
    await page.select('select[name=paymentMethod]', method);
    await page.type('input[name=amount]', amount);
    await page.type('input[name=senderName]', sender);
    if (source) await page.type('input[name=sourceName]', source);
    if (last4) await page.type('input[name=sourceLast4]', last4);
    await page.click('form[data-credit-form] input[name=confirm]');
    return value;
  }

  await step('admin credit goes to the approval queue and posts only after approval', async () => {
    await fillCredit({ recipientText: 'Ivy Include', method: 'ACH', amount: '250.00', sender: 'Flow Sender ACH', source: 'Example Credit Union', last4: '4321' });
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-credit-form] button')]);
    expect((await notice()).startsWith('Payment submitted for approval'), 'credit submitted notice');
    await go('/admin?view=approvals');
    const queued = await page.$$eval('article[data-group]', (els) => els.map((el) => el.textContent));
    expect(queued.some((t) => t.includes('Flow Sender ACH')), 'credit is in the approval queue');
    await page.screenshot({ path: path.join(out, 'admin-credit-queued.png'), fullPage: true });
  });

  await step('bulk approval posts the selected credits together', async () => {
    await fillCredit({ recipientText: 'Ivy Include', method: 'WIRE', amount: '75.00', sender: 'Flow Sender Wire' });
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-credit-form] button')]);
    expect((await notice()).startsWith('Payment submitted for approval'), 'second credit submitted');
    await go('/admin?view=approvals');
    const boxes = await page.$$('article[data-group] input[name="groups[]"]');
    const selected = [];
    for (const box of boxes) {
      const text = await box.evaluate((el) => el.closest('article').textContent);
      if (text.includes('Flow Sender ACH') || text.includes('Flow Sender Wire')) {
        await box.click();
        selected.push(text);
      }
    }
    expect(selected.length === 2, `two Flow Sender groups selected, got ${selected.length}`);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#bulk-review button[value=approve]')]);
    expect((await notice()).includes('2 payment group(s) approved.'), `bulk approve notice, got "${await notice()}"`);
    await go('/admin?view=approvals');
    const after = await page.$$eval('article[data-group]', (els) => els.map((el) => el.textContent));
    expect(!after.some((t) => t.includes('Flow Sender')), 'approved credits left the queue');
  });

  await step('bulk credit to all customers can be declined without posting anything', async () => {
    await fillCredit({ recipientText: 'All approved customers', method: 'ACH', amount: '10.00', sender: 'Flow Sender Bulk' });
    await page.select('select[name=recipient]', 'ALL_CUSTOMERS');
    await page.click('form[data-credit-form] input[name=bulkConfirm]');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-credit-form] button')]);
    expect((await notice()).startsWith('Payment submitted for approval'), 'bulk credit submitted');
    await go('/admin?view=approvals');
    const boxes = await page.$$('article[data-group] input[name="groups[]"]');
    let picked = 0;
    for (const box of boxes) {
      const text = await box.evaluate((el) => el.closest('article').textContent);
      if (text.includes('Flow Sender Bulk')) { await box.click(); picked++; }
    }
    expect(picked === 1, `one bulk group selected, got ${picked}`);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#bulk-review button[value=reject]')]);
    expect((await notice()).includes('1 payment group(s) declined.'), `bulk decline notice, got "${await notice()}"`);
  });

  // ---- customers ----
  const includeCtx = await newCustomerPage();
  page = includeCtx;
  await step('customer with history signs in and sees the account summary without migration-added labels', async () => {
    await signIn(EMAIL_INCLUDE, CUSTOMER_PASSWORD);
    await enrolAuthenticator();
    includeSecret = lastTotp.secret;
    expect(page.url().endsWith('/dashboard'), `expected dashboard, got ${page.url()}`);
    expect(!(await page.$('[data-fictional-banner]')), 'the replacement banner must not appear');
    expect(!(await hasBadge('Simulated')), 'the migration-added Simulated badge must not appear (original ledger rows have none)');
    await page.screenshot({ path: path.join(out, 'customer-dashboard.png'), fullPage: true });
  });

  await step('approved admin credit appears in the customer transactions; declined one is labelled Declined', async () => {
    await go('/transactions');
    await expectText('Flow Sender ACH');
    // The ledger is list-based, as in the original TransactionList (no table rows). Find the row for each
    // description: the nearest ancestor of its text that also carries a status label.
    const rowText = (needle) => page.evaluate((needle) => {
      const labels = ['Posted', 'Pending', 'Processing', 'Declined', 'Failed'];
      // Deepest elements containing the text: the counterparty and date share a <p> with the status <span>, so that <p> is not a leaf.
      const leaves = [...document.querySelectorAll('body *')].filter((e) => (e.textContent || '').includes(needle) && ![...e.children].some((c) => (c.textContent || '').includes(needle)));
      for (const leaf of leaves) {
        for (let el = leaf; el && el !== document.body; el = el.parentElement) {
          const t = el.textContent || '';
          if (t.includes(needle) && labels.some((l) => t.includes(l))) return t;
        }
      }
      return undefined;
    }, needle);
    // Declined (rejected) items stay visible, labelled Declined; they must not be labelled as posted or pending.
    const declined = await rowText('Flow Sender Bulk');
    expect(declined && declined.includes('Declined'), `declined bulk credit should be labelled Declined, row="${declined}"`);
    const approved = await rowText('Flow Sender ACH');
    expect(approved && !approved.includes('Declined') && !approved.includes('Pending'), `approved credit should not be pending or declined, row="${approved}"`);
  });

  // ---- transfers and bill pay (customer), approvals in both modes (admin) ----
  let billNormal = '';
  let billScheduled = '';
  await step('dashboard submission banner: removed after 5 seconds, toast parameter removed from the URL without a reload, refresh does not show it', async () => {
    await go('/dashboard?toast=deposit&keep=1#activity');
    await page.waitForSelector('[data-toast-banner]', { timeout: 10000 });
    await page.evaluate(() => { window.__noReloadMarker = 'kept'; });
    const url = await page.evaluate(() => location.pathname + location.search + location.hash);
    expect(url.endsWith('/dashboard?keep=1#activity'), `toast removed, other parameter and hash kept; url=${url}`);
    const marker = await page.evaluate(() => window.__noReloadMarker);
    expect(marker === 'kept', 'the address bar was changed without a page reload');
    await page.waitForFunction(() => !document.querySelector('[data-toast-banner]'), { timeout: 10000 });
    await page.reload({ waitUntil: 'load' });
    const again = await page.$('[data-toast-banner]');
    expect(again === null, 'a refresh after the banner was dismissed must not show it again');
  });

  await step('deposit form has no balance-processing note', async () => {
    await go('/transfer?tab=deposit');
    await expectText('Submit deposit request');
    const txt = await bodyText();
    expect(!txt.includes('Your balance updates when the deposit has been processed.'), 'the deposit note must be removed');
  });

  await step('customer transfers money between own accounts; overdraft is refused', async () => {
    // The original is two-step: Review transfer shows the summary, Submit transfer posts it.
    await go('/transfer?tab=transfer');
    const ids = await page.$$eval('select[name=fromId] option', (opts) => opts.map((o) => o.value).filter(Boolean));
    expect(ids.length >= 2, `two accounts expected, got ${ids.length}`);
    await page.select('select[name=fromId]', ids[0]);
    await page.select('select[name=toId]', ids[1]);
    await page.type('input[name=amount]', '10.00');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-transfer-form] button[type=submit]')]);
    expect(await page.$('button[name=step][value=submit]'), 'review step shows Submit transfer');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('button[name=step][value=submit]')]);
    // The original redirects to the dashboard with the transfer toast; nothing posts until an administrator approves it.
    // Subfolder layout: the pathname carries the base path, so compare its end.
    expect(new URL(page.url()).pathname.endsWith('/dashboard'), `transfer returns to the dashboard, got ${page.url()}`);
    expect((await page.$eval('body', (b) => b.textContent)).includes('Your internal transfer request is pending. Balances will update when it is complete.'), 'pending transfer toast shown');
    await go('/transactions');
    expect(await page.$eval('body', (b) => b.textContent.includes('Transfer to')), 'transfer leg shown in transactions');
    await go('/transfer?tab=transfer');
    const ids2 = await page.$$eval('select[name=fromId] option', (opts) => opts.map((o) => o.value).filter(Boolean));
    await page.select('select[name=fromId]', ids2[0]);
    await page.select('select[name=toId]', ids2[1]);
    await page.type('input[name=amount]', '99999999.00');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-transfer-form] button[type=submit]')]);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('button[name=step][value=submit]')]);
    // The original's Alert puts a title ('Transfer error') before the message, so match the message anywhere in the alert.
    expect((await notice()).includes('Insufficient funds'), `overdraft refused with a notice, got "${await notice()}"`);
  });

  // Bill pay is the original's two-step flow: "Review payment" shows the review box, "Submit payment" writes.
  // Payment rows are div-based (no table); a row is found by its confirmation number.
  async function clickButtonText(text) {
    await page.evaluate((t) => {
      const b = [...document.querySelectorAll('button')].find((x) => x.textContent.trim() === t);
      if (!b) throw new Error('no button ' + t);
      b.click();
    }, text);
  }
  async function billRowText(conf) {
    return page.evaluate((c) => {
      const row = [...document.querySelectorAll('div.flex-wrap')].find((d) => d.textContent.includes('Confirmation ' + c));
      return row ? row.textContent : '';
    }, conf);
  }
  await step('customer saves a biller and submits two bill payments for approval', async () => {
    await go('/bill-pay?add=1');
    await page.type('form[action$="/bill-pay/payees"] input[name=name]', 'Flow Metro Power');
    await page.type('form[action$="/bill-pay/payees"] input[name=accountNumber]', '00-1234-567890');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), clickButtonText('Save company')]);
    expect((await notice()).includes('Biller saved.'), `biller saved, got "${await notice()}"`);
    for (const [amount, key] of [['60.00', 'normal'], ['5.00', 'scheduled']]) {
      await go('/bill-pay');
      const payee = await page.$$eval('select[name=payeeId] option', (opts) => (opts.find((o) => o.textContent.includes('Flow Metro Power')) || {}).value || '');
      expect(payee, 'saved biller offered for payment');
      await page.select('select[name=payeeId]', payee);
      const acct = await page.$$eval('select[name=accountId] option', (opts) => opts.map((o) => o.value).filter(Boolean));
      await page.select('select[name=accountId]', acct[0]);
      await page.type('input[name=amount]', amount);
      await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), clickButtonText('Review payment')]);
      expect((await page.$eval('body', (b) => b.textContent)).includes('Review your bill payment'), 'review box shown before anything is written');
      await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), clickButtonText('Submit payment')]);
      const bodyText = await page.$eval('body', (b) => b.textContent);
      expect(bodyText.includes('Payment submitted'), `bill payment ${amount} submitted`);
      const m = bodyText.match(/Confirmation ([A-Z0-9_]+)\./);
      expect(m, 'confirmation number shown');
      if (key === 'normal') billNormal = m[1]; else billScheduled = m[1];
    }
    await go('/bill-pay');
    const first = await billRowText(billNormal);
    expect(first.includes('Pending'), `listed as Pending before review, row="${first}"`);
  });

  await step('administrator approves the customer transfer; both legs post and balances change', async () => {
    page = adminPage;
    await go('/admin?view=approvals');
    const card = await page.evaluateHandle(() => [...document.querySelectorAll('article[data-group]')].find((a) => a.textContent.includes('Transfer from') || a.textContent.includes('Transfer to')) || null);
    expect(card.asElement(), 'pending transfer is in the approval queue (the group shows its first leg: Transfer from or Transfer to)');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), (await card.asElement().$('button[value=approve]')).click()]);
    expect((await notice()).includes('Approved and posted. Balances updated.'), 'transfer approval notice');
    page = includeCtx;
    await go('/transactions');
    expect(await page.$eval('body', (b) => b.textContent.includes('Transfer to')), 'posted transfer leg still shown in transactions');
  });

  await step('Normal mode: approving a bill payment posts it at once', async () => {
    page = adminPage;
    await go('/admin?view=approvals');
    expect((await page.$eval('[data-admin-mode]', (el) => el.dataset.adminMode)) === 'NORMAL', 'admin starts in Normal mode');
    const card = await page.evaluateHandle(() => [...document.querySelectorAll('article[data-group]')].find((a) => a.textContent.includes('Flow Metro Power') && a.textContent.includes('-$60.00')) || null);
    expect(card.asElement(), 'bill payment is in the queue');
    await card.asElement().$eval('details', (d) => { d.open = true; });
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), (await card.asElement().$('button[value=approve]')).click()]);
    expect((await notice()).includes('Approved and posted. Balances updated.'), `normal approval notice, got "${await notice()}"`);
    page = includeCtx;
    await go('/bill-pay');
    const row = await billRowText(billNormal);
    expect(row.includes('Posted') && !row.includes('Pending'), `posted, row="${row}"`);
    expect(!row.includes('Processing'), 'Normal mode does not schedule');
  });

  await step('Real-life mode: approval schedules the bill, balances wait, admin credit still posts at once', async () => {
    page = adminPage;
    await go('/admin?view=approvals');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(sel('form[action="/admin/mode"] button[value="REAL_LIFE"]'))]);
    await go('/admin?view=approvals');
    expect((await page.$eval('[data-admin-mode]', (el) => el.dataset.adminMode)) === 'REAL_LIFE', 'switched to Real-life mode');
    const card = await page.evaluateHandle(() => [...document.querySelectorAll('article[data-group]')].find((a) => a.textContent.includes('Flow Metro Power') && a.textContent.includes('-$5.00')) || null);
    const el = card.asElement();
    expect(el, 'scheduled bill is in the queue');
    await el.$eval('details', (d) => { d.open = true; });
    const minDay = await (await el.$('input[name=posting_date]')).evaluate((i) => i.min);
    await (await el.$('input[name=posting_date]')).evaluate((i, v) => { i.value = v; }, minDay);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), (await el.$('button[value=approve]')).click()]);
    expect((await notice()).includes('Scheduled. Balances change only when the posting time arrives.'), `schedule notice, got "${await notice()}"`);

    // Direct admin credit in Real-life mode: submitted, then approved, and it posts at once.
    await go('/admin?view=bulk');
    const recipient = await page.$$eval('select[name=recipient] option', (opts) => (opts.find((o) => o.textContent.includes('Ivy Include')) || {}).value || '');
    await page.select('select[name=recipient]', recipient);
    await page.type('input[name=amount]', '20.00');
    await page.type('input[name=senderName]', 'Flow Real-life Credit');
    await page.click('form[data-credit-form] input[name=confirm]');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-credit-form] button')]);
    await go('/admin?view=approvals');
    const credit = await page.evaluateHandle(() => [...document.querySelectorAll('article[data-group]')].find((a) => a.textContent.includes('Flow Real-life Credit')) || null);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), (await credit.asElement().$('button[value=approve]')).click()]);
    expect((await notice()).includes('Approved and posted. Balances updated.'), `direct credit posts in Real-life mode, got "${await notice()}"`);
  });

  await step('the approved schedule is still waiting after switching back to Normal mode', async () => {
    page = adminPage;
    await go('/admin?view=approvals');
    // The navigation must be listened for before the click starts, or a fast navigation finishes unseen.
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(sel('form[action="/admin/mode"] button[value="NORMAL"]'))]);
    await go('/admin?view=approvals');
    expect((await page.$eval('[data-admin-mode]', (el) => el.dataset.adminMode)) === 'NORMAL', 'back in Normal mode');
    page = includeCtx;
    await go('/bill-pay');
    const row = await billRowText(billScheduled);
    expect(row.includes('Processing'), `scheduled payment still processing, row="${row}"`);
    await page.screenshot({ path: path.join(out, 'customer-bill-pay.png'), fullPage: true });
  });

  // ---- cards, and a receipt (include customer) ----
  await step('customer freezes and unfreezes a card, and sets a daily limit', async () => {
    // As the original: the lock and limit controls are the card's own forms; the status is the badge and the pill.
    await go('/cards');
    const toggle = 'form[action$="/toggle"]';
    const limit = 'form[action$="/limit"]';
    expect(await page.$(toggle), 'customer has a card with a lock control');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${toggle} button`)]);
    expect((await page.$eval(`${toggle} button`, (el) => el.textContent.trim())) === 'Unlock card', 'after locking, the button offers Unlock card');
    expect(await hasBadge('Locked'), 'shown as Locked');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${toggle} button`)]);
    expect((await page.$eval(`${toggle} button`, (el) => el.textContent.trim())) === 'Lock card', 'after unlocking, the button offers Lock card');
    expect(await hasBadge('Active'), 'shown as Active');

    await page.$eval(`${limit} input[name=dailyLimit]`, (el) => { el.value = '0'; });
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${limit} button`)]);
    expect((await notice()).includes('Enter a valid daily limit.'), `zero limit refused, got "${await notice()}"`);

    await page.$eval(`${limit} input[name=dailyLimit]`, (el) => { el.value = '1234.50'; });
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${limit} button`)]);
    expect((await notice()).includes('Your daily limit has been updated.'), `limit notice, got "${await notice()}"`);
    expect(/1,?234\.50/.test(await page.$eval('body', (el) => el.textContent)), 'new daily limit shown');
    await page.screenshot({ path: path.join(out, 'customer-cards.png'), fullPage: true });
  });
  await step('customer opens a receipt from transactions', async () => {
    await go('/transactions');
    const link = await page.$('a[data-receipt]');
    expect(link, 'a transaction has a receipt link');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), link.click()]);
    expect(await page.$('[data-receipt-page]'), 'receipt page shown');
    expect(await page.$('[data-receipt-amount]'), 'receipt shows amount');
    expect((await page.$eval('[data-receipt-reference]', (el) => el.textContent.trim())).length > 0, 'receipt shows a reference');
    await page.screenshot({ path: path.join(out, 'customer-receipt.png'), fullPage: true });
  });

  await step('September 2026 statement shows the original monthly totals', async () => {
    // Fully inside the generated history, so later continuation (which depends on the clock) cannot change it.
    // The original groups posted activity across all accounts by calendar month: one row per month, no banner.
    await go('/statements');
    expect(!(await page.$('[data-simulated-statement]')), 'the migration-added simulated banner must not appear');
    const link = await page.$('a[href$="/2026-09"]');
    expect(link, 'a September 2026 statement is listed');
    const href = await link.evaluate((a) => a.getAttribute('href'));
    const start = Date.parse('2026-09-01T00:00:00Z');
    const end = Date.parse('2026-10-01T00:00:00Z');
    const sept = ['CHECKING', 'SAVINGS'].flatMap((account) =>
      originalEvents.filter((e) => e.account === account && Date.parse(e.date) >= start && Date.parse(e.date) < end));
    const credits = sept.filter((e) => e.amount > 0).reduce((t, e) => t + e.amount, 0);
    const debits = sept.filter((e) => e.amount < 0).reduce((t, e) => t + e.amount, 0);
    // Link on the page already carries the application folder: resolve it, do not add the folder again.
    await page.goto(new URL(href, BASE).href, { waitUntil: 'load' });
    expect((await bodyText()).includes('September 2026'), 'statement is labelled September 2026');
    const [creditText, debitText, netText] = await page.$$eval('.grid-cols-3 p.tabular-nums', (els) => els.map((el) => el.textContent.trim()));
    expect(cents(creditText) === credits, `total credits ${creditText} must equal the original ${credits}`);
    expect(cents(debitText) === debits, `total debits ${debitText} must equal the original ${debits}`);
    expect(cents(netText) === credits + debits, `net change ${netText} must equal credits plus debits`);
    const count = await page.$$eval('table', (tables) => {
      const ledger = tables.find((t) => (t.querySelector('thead')?.textContent ?? '').includes('Description'));
      return ledger ? ledger.querySelectorAll('tbody tr').length : -1;
    });
    expect(count === sept.length, `September must list ${sept.length} transactions, found ${count}`);
    expect(!(await hasBadge('Simulated')), 'the migration-added Simulated badge must not appear on statements');
    await page.screenshot({ path: path.join(out, 'statement-2026-09.png'), fullPage: true });
  });

  await step('customer dashboard fits a phone-width screen', async () => {
    await page.setViewport({ width: 390, height: 844 });
    await go('/dashboard');
    const sw = await sidewaysScroll(page);
    const docWidth = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(docWidth <= 1, `dashboard: document is ${docWidth}px wider than the screen`);
    expect(sw.scrolled <= 1, `dashboard: user can scroll sideways by ${sw.scrolled}px`);
    expect(sw.cutOff === 0, `dashboard: ${sw.cutOff} element(s) cut off outside a scroll container`);
    await page.setViewport({ width: 1280, height: 900 });
  });

  const noneCtx = await newCustomerPage();
  page = noneCtx;
  await step('customer approved with "No history" sees an empty dashboard', async () => {
    await signIn(EMAIL_NONE, CUSTOMER_PASSWORD);
    await enrolAuthenticator();
    await expectText('Total across 0 accounts');
  });

  await step('customer changes profile, claims a Username / User ID, and changes passcode with a fresh authenticator code', async () => {
    await go('/settings');
    const first = 'input[name=firstName]';
    await page.click('form[data-profile-form] ' + first, { clickCount: 3 });
    await page.type('form[data-profile-form] ' + first, 'Nina');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-profile-form] button')]);
    expect((await notice()).includes('Your profile has been updated.'), `profile notice, got "${await notice()}"`);

    await go('/settings');
    await page.type('form[data-username-form] input[name=username]', 'bad@name');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-username-form] button')]);
    expect((await notice()).includes('cannot contain "@"'), `@ refused, got "${await notice()}"`);

    await go('/settings');
    const handle = `nina${Date.now() % 100000}`;
    await page.type('form[data-username-form] input[name=username]', handle);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-username-form] button')]);
    expect((await notice()).includes(`Your Username / User ID is now ${handle}.`), `username claimed, got "${await notice()}"`);

    // A wrong authenticator code is refused and changes nothing.
    await go('/settings');
    await page.type('form[data-passcode-form] input[name=currentPassword]', CUSTOMER_PASSWORD);
    await page.type('form[data-passcode-form] input[name=newPassword]', 'Fresh-passcode-2');
    await page.type('form[data-passcode-form] input[name=totpCode]', '000000');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-passcode-form] button[type=submit]')]);
    expect((await notice()).includes("didn't match"), `wrong code refused, got "${await notice()}"`);

    // A correct code from a later 30-second window changes the passcode.
    const code = await freshTotp();
    await go('/settings');
    await page.type('form[data-passcode-form] input[name=currentPassword]', CUSTOMER_PASSWORD);
    await page.type('form[data-passcode-form] input[name=newPassword]', 'Fresh-passcode-2');
    await page.type('form[data-passcode-form] input[name=totpCode]', code);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form[data-passcode-form] button[type=submit]')]);
    expect((await notice()).includes('Your passcode has been changed.'), `passcode changed, got "${await notice()}"`);
  });

  // ---- linked accounts, microdeposits, withdrawals, mobile deposit, products, cards, Telegram simulator ----
  // Runs in the include customer's session (still signed in). Nothing here presses a simulator button,
  // because that could change enrollments that later steps depend on.
  page = includeCtx;
  const EXT_NICK = 'Harbor Checking';
  let externalId = null;
  let amounts = [];

  await step('linked accounts shows no Plaid controls and no withdrawal form', async () => {
    await go('/linked-accounts');
    expect(!/plaid/i.test(await bodyText()), 'no Plaid control or text may appear');
    expect(!(await page.$('form[data-withdraw-form]')), 'withdrawals are made from the transfer page, as in the original');
  });

  await step('customer saves an external account and it waits for administrator review', async () => {
    await go('/linked-accounts');
    await page.type('form[data-link-form] input[name=institutionName]', 'Harbor Credit Union');
    await page.type('form[data-link-form] input[name=nickname]', EXT_NICK);
    await page.select('form[data-link-form] select[name=accountType]', 'CHECKING');
    await page.type('form[data-link-form] input[name=accountNumber]', '12345678');
    await page.type('form[data-link-form] input[name=routingNumber]', '021000021');
    await submitAndWait('form[data-link-form] button');
    expect((await notice()).includes('External destination added. Verification will appear here when available.'), `external-added, got "${await notice()}"`);
  });

  await step('administrator starts verification and sees the two amounts to share', async () => {
    page = adminPage;
    await go('/admin?view=approvals');
    externalId = await page.$$eval('article[data-external-admin]', (els, nick) => {
      const hit = els.find((el) => el.textContent.includes(nick));
      return hit ? hit.getAttribute('data-external-admin') : null;
    }, EXT_NICK);
    expect(externalId, 'the saved account is in the administrator queue');
    const sel = `article[data-external-admin="${externalId}"]`;
    await submitAndWait(`${sel} button[value=issue]`);
    expect((await notice()).startsWith('Verification challenge started. Share the displayed amounts'), `challenge, got "${await notice()}"`);
    await go('/admin?view=approvals');
    const shown = await page.$eval(`article[data-external-admin="${externalId}"] [data-microdeposit-amounts]`, (el) => el.textContent);
    amounts = [...shown.matchAll(/\$(\d+\.\d{2})/g)].map((m) => m[1]);
    expect(amounts.length === 2, `two amounts shown, got "${shown}"`);
  });

  await step('customer is refused wrong amounts, then verifies with the shared amounts', async () => {
    page = includeCtx;
    await go('/linked-accounts');
    const sel = `article[data-external="${externalId}"]`;
    const wrong = amounts[0] === '0.01' && amounts[1] === '0.02' ? ['0.03', '0.04'] : ['0.01', '0.02'];
    await page.type(`${sel} input[name=amount1]`, wrong[0]);
    await page.type(`${sel} input[name=amount2]`, wrong[1]);
    await submitAndWait(`${sel} form[data-verify-form] button`);
    expect((await notice()).includes("didn't match"), `wrong amounts refused, got "${await notice()}"`);
    await go('/linked-accounts');
    await page.type(`${sel} input[name=amount1]`, amounts[0]);
    await page.type(`${sel} input[name=amount2]`, amounts[1]);
    await submitAndWait(`${sel} form[data-verify-form] button`);
    expect((await notice()).includes('External account verified.'), `verified, got "${await notice()}"`);
  });

  await step('withdrawal to the verified account waits for approval and posts only after it', async () => {
    await go('/transfer?tab=withdraw');
    await page.select('form select[name=externalAccountId]', await page.$eval('form select[name=externalAccountId] option:not([value=""])', (el) => el.value));
    await page.type('form input[name=amount]', '33.33');
    // Scoped to the withdrawal form: the first form on the page is the header's sign-out form.
    await submitAndWait('form:has(select[name=externalAccountId]) button:not([name])');
    await submitAndWait('form button[name=step][value=submit]');
    // The original Toast has no live-region role, so the check reads the page text.
    expect((await bodyText()).includes('Your external transfer request is pending.'), 'withdraw toast shown on the dashboard');
    page = adminPage;
    await go('/admin?view=approvals');
    const key = await page.$$eval('article[data-group]', (els) => {
      const hit = els.filter((el) => el.textContent.includes('$33.33') && el.textContent.includes('Needs review'));
      return hit.length === 1 ? hit[0].getAttribute('data-group') : null;
    });
    expect(key, 'exactly one pending withdrawal for the administrator');
    await submitAndWait(`article[data-group="${key}"] button[name=action][value=approve]`);
    await go('/admin?view=approvals');
    expect(!(await page.$(`article[data-group="${key}"]`)), 'approved withdrawal leaves the queue');
  });

  await step('mobile deposit shows the original image notice and refuses amounts over $5,000', async () => {
    page = includeCtx;
    await go('/mobile-deposit');
    expect((await bodyText()).includes('Check images stay on this device'), 'original image notice shown');
    expect(!(await page.$('[data-simulated-deposit]')), 'no migration-added simulated banner');
    await page.type('form[data-deposit-form] input[name=amount]', '5000.01');
    await page.type('form[data-deposit-form] input[name=checkNumber]', 'CHK5001');
    await attachCheckImages(page);
    await assertFormValid(page, 'form[data-deposit-form]');
    await page.click('form[data-deposit-form] button[name=step][value=review]'); // client-side review (no request), as the original
    await page.waitForSelector('button[name=step][value=submit]', { visible: true });
    await submitAndWait('button[name=step][value=submit]');
    expect((await notice()).includes('Enter an amount greater than $0 and up to $5,000.'), `cap, got "${await notice()}"`);
  });

  await step('mobile deposit is submitted for approval; nothing is deposited on submit', async () => {
    await go('/mobile-deposit');
    await page.type('form[data-deposit-form] input[name=amount]', '187.45');
    await page.type('form[data-deposit-form] input[name=checkNumber]', 'CHK1042');
    await attachCheckImages(page);
    await assertFormValid(page, 'form[data-deposit-form]');
    await page.click('form[data-deposit-form] button[name=step][value=review]'); // client-side review (no request), as the original
    await page.waitForSelector('button[name=step][value=submit]', { visible: true });
    await submitAndWait('button[name=step][value=submit]');
    expect((await bodyText()).includes('Your mobile deposit request is pending. No check image was retained.'), 'mobile deposit toast shown on the dashboard');
    page = adminPage;
    await go('/admin?view=approvals');
    const key = await page.$$eval('article[data-group]', (els) => {
      const hit = els.filter((el) => el.textContent.includes('$187.45') && el.textContent.includes('Needs review'));
      return hit.length === 1 ? hit[0].getAttribute('data-group') : null;
    });
    expect(key, 'exactly one pending mobile deposit for the administrator');
    await submitAndWait(`article[data-group="${key}"] button[name=action][value=approve]`);
    await go('/admin?view=approvals');
    expect(!(await page.$(`article[data-group="${key}"]`)), 'approved deposit leaves the queue');
  });

  // The existing checking account already has a debit card (one card per account), so the debit card is drawn from
  // a NEW checking account: Business Checking is applied for, approved, and then selected for the card.
  await step('customer applies for a savings product and Business Checking; both wait for review', async () => {
    page = includeCtx;
    await go('/products');
    await submitAndWait('article[data-product="HIGH_YIELD_SAVINGS"] form[data-apply-form] button');
    expect((await notice()).includes('Application submitted. The product will appear on your accounts after it is approved.'), `savings, got "${await notice()}"`);
    await go('/products');
    await submitAndWait('article[data-product="BUSINESS_CHECKING"] form[data-apply-form] button');
    expect((await notice()).includes('Application submitted. The product will appear on your accounts after it is approved.'), `checking, got "${await notice()}"`);
  });

  await step('administrator approves the savings and checking applications', async () => {
    page = adminPage;
    await go('/admin?view=approvals');
    const findApp = (productName) => page.$$eval('article[data-application-admin]', (els, name) => {
      const hit = els.find((el) => el.textContent.includes(name) && el.textContent.includes('Ivy Include'));
      return hit ? hit.getAttribute('data-application-admin') : null;
    }, productName);
    for (const name of ['High-Yield Savings', 'Business Checking']) {
      await go('/admin?view=approvals');
      const id = await findApp(name);
      expect(id, `${name} application is in the queue`);
      await submitAndWait(`article[data-application-admin="${id}"] button[value=approve]`);
      expect((await notice()).startsWith('Application approved'), `${name} approved, got "${await notice()}"`);
    }
  });

  await step('customer applies for a debit card on the new checking account', async () => {
    page = includeCtx;
    await go('/products');
    const options = await page.$$eval('article[data-product="DEBIT_VISA"] select[name=linkedAccountId] option', (os) => os.map((o) => ({ value: o.value, text: o.textContent })));
    const fresh = options.find((o) => /business/i.test(o.text));
    expect(fresh, `the new checking account must be offered for the card, options: ${JSON.stringify(options)}`);
    await page.select('article[data-product="DEBIT_VISA"] select[name=linkedAccountId]', fresh.value);
    await submitAndWait('article[data-product="DEBIT_VISA"] form[data-apply-form] button');
    expect((await notice()).includes('Application submitted. The product will appear on your accounts after it is approved.'), `debit, got "${await notice()}"`);
  });

  await step('administrator approves the debit card; exactly one card is added to Cards', async () => {
    page = includeCtx;
    await go('/cards');
    const before = (await page.$$('form[action$="/toggle"]')).length;
    page = adminPage;
    await go('/admin?view=approvals');
    const debitId = await page.$$eval('article[data-application-admin]', (els) => {
      const hit = els.find((el) => el.textContent.includes('FMB Visa Debit Card') && el.textContent.includes('Ivy Include'));
      return hit ? hit.getAttribute('data-application-admin') : null;
    });
    expect(debitId, 'debit application is in the queue');
    await submitAndWait(`article[data-application-admin="${debitId}"] button[value=approve]`);
    expect((await notice()).startsWith('Application approved'), `debit approved, got "${await notice()}"`);
    page = includeCtx;
    await go('/cards');
    expect((await page.$$('form[action$="/toggle"]')).length === before + 1, 'exactly one new card after approval');
    expect(/visa/i.test(await bodyText()), 'the Visa debit card is listed');
  });

  // ---- Telegram simulator: real button presses through mode selection and confirmation, checked against the ledger ----
  const deposits = {
    normal: { chk: 'CHK2001', amount: '75.20', cents: 7520 },
    realLife: { chk: 'CHK2002', amount: '64.10', cents: 6410 },
    reject: { chk: 'CHK2003', amount: '12.30', cents: 1230 },
  };
  await step('three mobile deposits wait for review; the cron command queues their simulated notifications', async () => {
    page = includeCtx;
    for (const d of Object.values(deposits)) {
      await submitMobileDeposit(d.amount, d.chk);
      expect((await bodyText()).includes('Your mobile deposit request is pending'), `deposit ${d.chk}: pending notice not shown`);
    }
    const workerOut = runWorker();
    for (const d of Object.values(deposits)) {
      const found = ledger(['pending', EMAIL_INCLUDE, String(d.cents)]);
      d.reference = found.reference;
      d.notificationId = found.notificationId;
      const row = ledger(['notification', d.notificationId]);
      expect(row.row !== null, `no outbox row for ${d.chk} (${d.notificationId}); worker said: ${workerOut.trim().slice(0, 300)}; outbox rows: ${row.notifications}`);
    }
  });

  // Notifications-only Telegram: the notification carries no approval buttons. Approval happens in the administrator
  // queue, so the three deposits are approved and declined there, and the ledger is checked after each action.
  const noApprovalButtons = async (d) => {
    await go(`/dev/telegram?item=${d.notificationId}`);
    const labels = await page.$$eval('[data-sim-message] button', (els) => els.map((el) => el.textContent.trim()));
    expect(!labels.some((t) => /Approve|Reject/.test(t)), `notification must carry no approval buttons (notifications-only), got ${JSON.stringify(labels)}`);
  };

  await step('notifications-only: the Telegram notification for a pending deposit carries no Approve or Reject buttons', async () => {
    page = adminPage;
    await noApprovalButtons(deposits.normal);
  });

  await step('approval queue: Normal mode, approve posts the deposit and the balance rises by exactly that amount', async () => {
    const d = deposits.normal;
    const before = ledger(['state', EMAIL_INCLUDE, d.reference]);
    expect(before.legs.length === 0 || before.legs.every((l) => l.status === 'PENDING_APPROVAL'), 'deposit is still pending before approval');
    page = adminPage;
    await go('/admin?view=approvals');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-group="ref:${d.reference}"] button[value=approve]`)]);
    expect((await notice()).includes('Approved and posted. Balances updated.'), `notice was "${await notice()}"`);
    const after = ledger(['state', EMAIL_INCLUDE, d.reference]);
    expect(after.total - before.total === d.cents, `balance must rise by ${d.cents}, rose by ${after.total - before.total}`);
    expect(after.legs.length === 1 && after.legs[0].amount === d.cents && after.legs[0].status === 'COMPLETED' && after.legs[0].posted === 1, `posted leg expected, got ${JSON.stringify(after.legs)}`);

    // The approved group has left the queue, so it cannot be approved a second time.
    await go('/admin?view=approvals');
    expect(!(await page.$(`article[data-group="ref:${d.reference}"]`)), 'approved group leaves the queue');
    const again = ledger(['state', EMAIL_INCLUDE, d.reference]);
    expect(again.total === after.total && again.legs.length === 1, 'nothing changes on a repeated visit');
  });

  await step('approval queue: Real-life mode, a chosen date schedules the deposit; the balance waits for posting', async () => {
    const d = deposits.realLife;
    const before = ledger(['state', EMAIL_INCLUDE, d.reference]);
    page = adminPage;
    await go('/admin?view=approvals');
    // Session-only mode switch (its own form), then the group's date and approval.
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('button[name=mode][value=REAL_LIFE]')]);
    await go('/admin?view=approvals');
    const article = `article[data-group="ref:${d.reference}"]`;
    const minDate = await page.$eval(`${article} input[name=posting_date]`, (el) => el.min);
    await page.$eval(`${article} input[name=posting_date]`, (el, v) => { el.value = v; }, minDate);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`${article} button[value=approve]`)]);
    expect((await notice()).includes('Scheduled. Balances change only when the posting time arrives.'), `reply was "${await notice()}"`);
    const after = ledger(['state', EMAIL_INCLUDE, d.reference]);
    expect(after.total === before.total, `balance must not move before posting, moved by ${after.total - before.total}`);
    expect(after.legs.length === 1 && after.legs[0].status === 'PROCESSING' && after.legs[0].scheduled === 1 && after.legs[0].posted === 0, `scheduled leg expected, got ${JSON.stringify(after.legs)}`);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('button[name=mode][value=NORMAL]')]);
  });

  await step('approval queue: declining, confirmed by the queue, leaves the deposit declined and nothing moves', async () => {
    const d = deposits.reject;
    const before = ledger(['state', EMAIL_INCLUDE, d.reference]);
    page = adminPage;
    await go('/admin?view=approvals');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`article[data-group="ref:${d.reference}"] button[value=reject]`)]);
    expect((await notice()).includes('Payment declined.'), `notice was "${await notice()}"`);
    const after = ledger(['state', EMAIL_INCLUDE, d.reference]);
    expect(after.total === before.total, 'a declined deposit must not move any balance');
    expect(after.legs.length === 1 && after.legs[0].status === 'REJECTED', `rejected leg expected, got ${JSON.stringify(after.legs)}`);
  });

  await step('a customer cannot press a simulator button (the press route refuses non-administrators)', async () => {
    page = includeCtx;
    const status = await page.evaluate(async (base) => {
      const body = new FormData();
      body.append('callback', 'A'.repeat(43));
      const res = await fetch(base + '/dev/telegram/press', { method: 'POST', body, redirect: 'manual' });
      return res.status;
    }, BASE);
    expect(status !== 200, `press must be refused to a customer, got ${status}`);
  });

  await step('customer cannot open the administrator queue or the Telegram simulator', async () => {
    page = includeCtx;
    const queue = await page.goto(BASE + '/admin?view=approvals', { waitUntil: 'load' });
    expect(!(await page.$('article[data-group], article[data-enrollment]')), 'administrator content must not show to a customer');
    expect(queue.status() !== 200 || !(await page.$('[data-group], [data-enrollment]')), 'queue refused');
    const sim = await page.goto(BASE + '/dev/telegram', { waitUntil: 'load' });
    expect(sim.status() !== 200, `simulator refused to a customer, got ${sim.status()}`);
    expect(!(await page.$('[data-simulator-banner]')), 'simulator banner must not show to a customer');
  });

  await step('the live Telegram webhook is closed while delivery is simulated', async () => {
    const r = await fetch(BASE + '/telegram/webhook', { method: 'POST', headers: { 'content-type': 'application/json' }, body: '{"update_id":1}', redirect: 'manual' });
    expect(r.status === 404, `webhook must be closed in mock mode, got ${r.status}`);
  });

  await step('administrator sees the simulator labelled simulated, with notifications from the cron command', async () => {
    page = adminPage;
    await go('/admin/telegram');
    expect(await page.$('[data-telegram-mode="mock"]'), 'mode shown as mock (simulated)');
    expect(await page.$('[data-outbox-status="MOCK_SENT"]'), 'at least one notification recorded as simulated');
    await go('/dev/telegram');
    expect(await page.$('[data-simulator-banner]'), 'simulator banner');
    expect((await page.$$('[data-sim-row]')).length >= 1, 'simulator lists notifications');
  });

  await step('signing out removes the session cookie and the folder asks for sign-in again', async () => {
    page = adminPage;
    const cookie = (await page.cookies()).find((c) => c.name === 'fmb_bank_session');
    expect(cookie, 'session cookie is named fmb_bank_session');
    expect(cookie.path === (APP || '') + '/', `session cookie path must be the folder, got ${cookie.path}`);
    expect(!(await page.cookies()).some((c) => c.name === 'fmb_session'), 'no cookie uses the old generic name');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`form[action="${APP}/logout"] button`)]);
    expect(page.url().endsWith(APP + '/login'), `after sign-out expected sign-in, got ${page.url()}`);
    const after = await page.goto(BASE + '/admin?view=approvals', { waitUntil: 'load' });
    expect(page.url().endsWith(APP + '/login'), `protected page must need sign-in, got ${page.url()}`);
    expect(after.status() === 200, 'sign-in page loads');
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
  // ---- idle session watchdog (src/components/IdleSession.tsx) ----
  // The in-page timers read Date.now(), which here is the real clock plus an offset kept in localStorage,
  // so every tab in the context sees the same simulated idle time. The server's own idle rule (10 real minutes)
  // is covered by php/tests/Integration/AuthTest.php; this block covers what the browser does.
  const MIN = 60000;
  const idleCtx = await browser.createBrowserContext();
  const newIdlePage = async () => {
    const p = await idleCtx.newPage();
    await p.setViewport({ width: 1280, height: 900 });
    trackNavigation(p);
    await p.evaluateOnNewDocument(() => {
      const real = Date.now.bind(Date);
      Date.now = () => real() + Number(window.localStorage.getItem('__fmb_clock') || 0);
    });
    return p;
  };
  const setSimulatedOffset = (p, ms) => p.evaluate((v) => window.localStorage.setItem('__fmb_clock', String(v)), ms);
  const advanceClock = (p, ms) => p.evaluate((ms) => {
    window.localStorage.setItem('__fmb_clock', String(Number(window.localStorage.getItem('__fmb_clock') || 0) + ms));
  }, ms);
  const warningShown = (p) => p.$eval('[data-idle-root]', (el) => !el.hidden);
  // Background tabs throttle timers and requestAnimationFrame, so the tab being checked is brought to the front first.
  const waitWarning = async (p, shown) => { await p.bringToFront(); return p.waitForFunction((want) => {
    const r = document.querySelector('[data-idle-root]');
    return !!r && !r.hidden === want;
  }, { timeout: 20000 }, shown); };
  /** Sign in as the enrolled customer, through the real verify page: chooser, then the authenticator code. */
  async function signInWithAuthenticator(p, identifier, secret, password = CUSTOMER_PASSWORD) {
    page = p;
    await p.bringToFront();
    await signIn(identifier, password);
    await failIfStillOnLogin();
    await page.waitForSelector('[data-testid=mfa-method-authenticator]', { timeout: 15000 });
    await page.click('[data-testid=mfa-method-authenticator]');
    await page.waitForSelector('#mfa-code', { visible: true, timeout: 10000 });
    lastTotp.secret = secret;
    await page.type('#mfa-code', await freshTotp());
    await page.click(sel('form[action="/mfa/verify"] button[type="submit"]'));
    // Wait for the outcome itself (dashboard, or the page's own notice), so a rejected code is reported as such.
    await page.waitForFunction(() => /\/dashboard$/.test(location.pathname) || !!document.querySelector('[role=alert]'), { timeout: 25000, polling: 250 }).catch(() => {});
    if (!page.url().endsWith('/dashboard')) {
      const notice = await page.$eval('[role=alert], [role=status]', (el) => el.textContent.replace(/\s+/g, ' ').trim()).catch(() => '(no notice)');
      throw new Error(`verifying the authenticator code did not reach the dashboard: at ${page.url().replace(BASE, '') || '/'}, notice "${notice}"`);
    }
  }
  const pause = (ms) => new Promise((r) => setTimeout(r, ms));
  let idleA = null;
  let idleB = null;

  await step('idle: enrolled customer signs in through the authenticator and the warning is hidden', async () => {
    expect(includeSecret, 'the include flow must have enrolled an authenticator');
    idleA = await newIdlePage();
    await signInWithAuthenticator(idleA, EMAIL_INCLUDE, includeSecret);
    expect(!(await warningShown(idleA)), 'no warning right after signing in');
  });

  await step('idle: warning appears after 9 minutes without activity, with a countdown', async () => {
    await advanceClock(idleA, 9 * MIN + 30000);
    await waitWarning(idleA, true);
    const remaining = await idleA.$eval('[data-idle-remaining]', (el) => el.textContent.trim());
    expect(/^(\d+ seconds?|0:\d\d|1:00)$/.test(remaining), `countdown should be under a minute, got "${remaining}"`);
    const title = await idleA.$eval('#idle-session-title', (el) => el.textContent.trim());
    expect(title === 'Are you still there?', `dialog title, got "${title}"`);
  });

  await step('idle: "Stay signed in" closes the warning, the server accepts the touch, and the session continues', async () => {
    const [touch] = await Promise.all([
      idleA.waitForResponse((r) => r.url().includes('/session/touch') && r.request().method() === 'POST', { timeout: 15000 }),
      idleA.click('[data-idle-stay]'),
    ]);
    expect(touch.status() === 200, `touch should be accepted, got ${touch.status()}`);
    await waitWarning(idleA, false);
    await pause(1500);
    page = idleA;
    await go('/dashboard');
    expect(page.url().endsWith('/dashboard'), `session should continue, got ${page.url()}`);
    expect(!(await warningShown(idleA)), 'warning must stay closed after staying signed in');
  });

  await step('idle: activity in a second tab keeps the first tab from warning', async () => {
    await advanceClock(idleA, 9 * MIN + 30000);
    await waitWarning(idleA, true);
    idleB = await newIdlePage();
    await idleB.goto(BASE + '/dashboard', { waitUntil: 'load' });
    await waitWarning(idleA, false);
    expect(!(await warningShown(idleA)), 'the other tab activity should clear the warning here');
    expect(idleA.url().endsWith('/dashboard'), `first tab should stay on the dashboard, got ${idleA.url()}`);
  });

  await step('idle: after 10 minutes without activity both tabs go to sign-in with the idle notice', async () => {
    await advanceClock(idleA, 10 * MIN + 30000);
    for (const p of [idleA, idleB]) {
      await p.bringToFront();
      await p.waitForFunction(() => location.pathname.endsWith('/login') && location.search.includes('notice=idle'), { timeout: 20000 });
    }
    const said = await idleA.$eval('body', (el) => el.textContent);
    expect(said.includes('Signed out for security'), 'the sign-in page should show the idle notice');
  });

  await step('idle: the server session is gone after expiry (the old session no longer reaches the dashboard)', async () => {
    page = idleA;
    await go('/dashboard');
    expect(page.url().includes('/login'), `old session must not reach the dashboard, got ${page.url()}`);
  });

  await step('idle: signing in again after expiry works, with the idle clock reset and no warning', async () => {
    await setSimulatedOffset(idleA, 0);
    await signInWithAuthenticator(idleA, EMAIL_INCLUDE, includeSecret);
    expect(!(await warningShown(idleA)), 'no warning after signing in again');
    await pause(1500);
    expect(idleA.url().endsWith('/dashboard'), `should stay on the dashboard, got ${idleA.url()}`);
  });
  await step('idle: a stale activity stamp does not sign the member out on load (the server session decides)', async () => {
    page = idleA;
    await go('/dashboard');
    await page.evaluate(() => {
      window.localStorage.setItem('fmb_last_activity_v1', String(Date.now() - 11 * 60000));
    });
    await go('/dashboard');
    await pause(2500);
    expect(idleA.url().endsWith('/dashboard'), `a stale stamp must not expire the session on load, got ${idleA.url()}`);
    expect(!(await warningShown(idleA)), 'no warning from a stale stamp when the server session is still valid');
  });

  // ---- administrator management and own MFA (runs last; signs people in again, so no earlier session is relied on) ----
  // Each code is taken from a 30-second step later than any previous code for the same secret (freshTotp is monotonic),
  // so a replayed code is never submitted. Step-up limits: the main administrator makes five step-ups in total (within
  // the five-per-window limit); the promoted administrator makes its own own-MFA changes within theirs.
  const codeFor = (secretBuf) => { lastTotp.secret = secretBuf; return freshTotp(); };
  const logoutHere = async () => {
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click(`form[action="${APP}/logout"] button`)]);
  };
  const adminPw = ADMIN.password;
  // ---- outgoing-funds holds and bulk activity deletion: desktop and phone, in the administrator console ----
  // Runs before the administration checks. The administrator's step-up limit (5 per 15 minutes) is counted per
  // administrator, and the administration checks below use four of those. The wait below starts from this section's
  // first step-up, so the administration checks begin in a fresh window.
  const holdAdminP = await newCustomerPage();
  const holdCustomerP = await newCustomerPage();
  const HOLD_REASON = 'Identity review (browser check)';
  const HOLD_REMARK = 'Identity confirmed (browser check)';
  const holdUrl = `/admin?view=customers&customer=${ids.include}`;
  const FORM_HOLD = 'form[action$="/admin/holds/place"]';
  const FORM_RELEASE = 'form[action$="/admin/holds/release"]';
  const FORM_ACT = 'form[action$="/admin/activity/delete"]';
  let firstStepUpAt = 0;
  const stepUpStamp = () => { if (!firstStepUpAt) firstStepUpAt = Date.now(); };
  /** Fails when the current page cannot be used on a phone without sideways scrolling or cut-off content. */
  const phoneFits = async (label) => {
    const sw = await sidewaysScroll(page);
    const docWidth = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(docWidth <= 1, `${label}: document is ${docWidth}px wider than the screen`);
    expect(sw.scrolled <= 1, `${label}: user can scroll sideways by ${sw.scrolled}px`);
    expect(sw.cutOff === 0, `${label}: ${sw.cutOff} element(s) cut off outside a scroll container`);
  };
  const rowCount = () => page.$$eval(`${FORM_ACT} [data-activity-check]`, (els) => els.length);
  const countText = () => page.$eval(`${FORM_ACT} [data-activity-count]`, (el) => el.textContent.trim());

  await step('holds and activity checks: the administrator and the customer sign in for these checks', async () => {
    await signInWithAuthenticator(holdAdminP, ADMIN.email, adminSecret, adminPw);
    await signInWithAuthenticator(holdCustomerP, EMAIL_INCLUDE, includeSecret);
  });

  let heldAccount = null;
  await step('administrator places an outgoing-funds hold on one account (desktop); the held state and the reason show', async () => {
    page = holdAdminP;
    await page.setViewport({ width: 1280, height: 900 });
    await go(holdUrl);
    await expectText('Outgoing-funds hold');
    heldAccount = await page.$eval(`${FORM_HOLD} select[name=accountId]`, (el) => el.value);
    expect(/^\d+$/.test(heldAccount), `an account is selectable, got ${heldAccount}`);
    await page.type(`${FORM_HOLD} textarea[name=holdReason]`, HOLD_REASON);
    await page.type(`${FORM_HOLD} input[name=password]`, adminPw);
    await page.type(`${FORM_HOLD} input[name=totpCode]`, await codeFor(adminSecret));
    await page.click(`${FORM_HOLD} input[name=confirm]`);
    stepUpStamp();
    await submitAndWait(`${FORM_HOLD} button`);
    const n = await notice();
    expect(n.includes('Hold placed'), `notice: ${n}`);
    const t = await bodyText();
    expect(t.includes('Outgoing payments on hold'), 'the held account is labelled');
    expect(t.includes(`Customer-visible reason: ${HOLD_REASON}`), 'the administrator sees the customer-visible reason');
    await page.screenshot({ path: path.join(out, 'hold-placed-desktop.png'), fullPage: true });
  });

  await step('the customer sees the hold on that account, its reason, and that credits are still accepted (desktop)', async () => {
    page = holdCustomerP;
    await page.setViewport({ width: 1280, height: 900 });
    await page.goto(BASE + '/dashboard', { waitUntil: 'load' });
    const t = await bodyText();
    expect(t.includes('Outgoing payments are on hold on'), 'the hold banner shows');
    expect(t.includes(HOLD_REASON), 'the customer sees the reason');
    expect(t.includes('Deposits and credits are still accepted'), 'the credits sentence shows');
    await page.screenshot({ path: path.join(out, 'hold-banner-desktop.png'), fullPage: true });
  });

  await step('phone width: the customer hold banner and the administrator hold section fit without sideways scrolling', async () => {
    page = holdCustomerP;
    await page.setViewport({ width: 390, height: 844 });
    await page.goto(BASE + '/dashboard', { waitUntil: 'load' });
    expect((await bodyText()).includes('Outgoing payments are on hold on'), 'the banner shows on a phone');
    await phoneFits('customer dashboard');
    await page.screenshot({ path: path.join(out, 'hold-banner-phone.png'), fullPage: true });
    page = holdAdminP;
    await page.setViewport({ width: 390, height: 844 });
    await go(holdUrl);
    await expectText('Outgoing-funds hold');
    await phoneFits('administrator hold section');
    await page.screenshot({ path: path.join(out, 'hold-admin-phone.png'), fullPage: true });
  });

  await step('phone width: the administrator releases the hold; a remark is required; the banner clears for the customer', async () => {
    page = holdAdminP;
    await go(holdUrl);
    expect(await page.$eval(`${FORM_RELEASE} textarea[name=holdRemark]`, (el) => el.required), 'the release remark is required');
    await page.type(`${FORM_RELEASE} textarea[name=holdRemark]`, HOLD_REMARK);
    await page.type(`${FORM_RELEASE} input[name=password]`, adminPw);
    await page.type(`${FORM_RELEASE} input[name=totpCode]`, await codeFor(adminSecret));
    // Overdue scheduled debits (if any) must be acknowledged before release; the checkbox is rendered only then.
    if (await page.$(`${FORM_RELEASE} input[name=overdueAck]`)) await page.click(`${FORM_RELEASE} input[name=overdueAck]`);
    await page.click(`${FORM_RELEASE} input[name=confirm]`);
    stepUpStamp();
    await submitAndWait(`${FORM_RELEASE} button`);
    const n = await notice();
    expect(n.includes('Hold released'), `notice: ${n}`);
    page = holdCustomerP;
    await page.goto(BASE + '/dashboard', { waitUntil: 'load' });
    expect(!(await bodyText()).includes('Outgoing payments are on hold on'), 'the banner must clear after release');
  });

  await step('bulk delete (desktop): the submit is disabled with nothing selected, the count follows the boxes, and the chosen entries are removed', async () => {
    page = holdAdminP;
    await page.setViewport({ width: 1280, height: 900 });
    await go(`${holdUrl}&account=${heldAccount}`);
    await page.waitForSelector(`${FORM_ACT} [data-activity-check]`);
    const total = await rowCount();
    expect(total >= 2, `need at least two entries on the account, got ${total}`);
    expect(await page.$eval(`${FORM_ACT} [data-activity-submit]`, (el) => el.disabled), 'the submit is disabled with nothing selected');
    expect((await countText()) === '0 selected', `count with nothing selected: ${await countText()}`);
    await page.click(`${FORM_ACT} [data-activity-select-all]`);
    expect((await countText()) === `${Math.min(total, 75)} selected`, `select all shows: ${await countText()}`);
    await page.click(`${FORM_ACT} [data-activity-clear]`);
    expect((await countText()) === '0 selected', `after clear: ${await countText()}`);
    const boxes = await page.$$(`${FORM_ACT} [data-activity-check]`);
    await boxes[0].click();
    await boxes[1].click();
    expect((await countText()) === '2 selected', `count with two chosen: ${await countText()}`);
    // The page shows at most 75 rows, so a row count cannot show the deletion. Check the two chosen IDs instead.
    const chosen = await page.$$eval(`${FORM_ACT} [data-activity-check]:checked`, (els) => els.map((e) => e.value));
    expect(chosen.length === 2, `two chosen IDs: ${chosen.join(',')}`);
    await page.click(`${FORM_ACT} input[name=confirm]`);
    await submitAndWait(`${FORM_ACT} [data-activity-submit]`);
    const n = await notice();
    expect(n.includes('were removed'), `notice: ${n}`);
    const still = await page.$$eval(`${FORM_ACT} [data-activity-check]`, (els, ids) => els.map((e) => e.value).filter((v) => ids.includes(v)), chosen);
    expect(still.length === 0, `chosen IDs still listed: ${still.join(',')}`);
  });

  await step('bulk delete (desktop): a selection that includes an entry no longer on the account is refused as a whole', async () => {
    page = holdAdminP;
    await go(`${holdUrl}&account=${heldAccount}`);
    const before = await rowCount();
    await page.evaluate((f) => {
      const form = document.querySelector(f);
      const hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = 'transactionIds[]';
      hidden.value = '999999999';
      form.appendChild(hidden);
    }, FORM_ACT);
    const boxes = await page.$$(`${FORM_ACT} [data-activity-check]`);
    await boxes[0].click();
    await page.click(`${FORM_ACT} input[name=confirm]`);
    await submitAndWait(`${FORM_ACT} [data-activity-submit]`);
    const n = await notice();
    expect(n.includes('Nothing was deleted'), `notice: ${n}`);
    expect((await rowCount()) === before, `entries before ${before}, after ${await rowCount()}: a refused selection must remove nothing`);
  });

  await step('bulk delete (phone): the activity list fits the screen, and two entries can be selected and removed', async () => {
    page = holdAdminP;
    await page.setViewport({ width: 390, height: 844 });
    await go(`${holdUrl}&account=${heldAccount}`);
    await page.waitForSelector(`${FORM_ACT} [data-activity-check]`);
    await phoneFits('activity list');
    const total = await rowCount();
    expect(total >= 2, `need at least two entries on the account, got ${total}`);
    const boxes = await page.$$(`${FORM_ACT} [data-activity-check]`);
    await boxes[0].click();
    await boxes[1].click();
    expect((await countText()) === '2 selected', `count on a phone: ${await countText()}`);
    const chosenPhone = await page.$$eval(`${FORM_ACT} [data-activity-check]:checked`, (els) => els.map((e) => e.value));
    expect(chosenPhone.length === 2, `two chosen IDs on a phone: ${chosenPhone.join(',')}`);
    await page.click(`${FORM_ACT} input[name=confirm]`);
    await submitAndWait(`${FORM_ACT} [data-activity-submit]`);
    expect((await notice()).includes('were removed'), 'removal notice on a phone');
    const stillPhone = await page.$$eval(`${FORM_ACT} [data-activity-check]`, (els, ids) => els.map((e) => e.value).filter((v) => ids.includes(v)), chosenPhone);
    expect(stillPhone.length === 0, `chosen IDs still listed on a phone: ${stillPhone.join(',')}`);
    await page.screenshot({ path: path.join(out, 'bulk-delete-phone.png'), fullPage: true });
    await page.setViewport({ width: 1280, height: 900 });
  });

  // Sign-in budget: the administration checks below make nine password sign-ins. They start only once the window that
  // holds the earlier attempts has ended (15 minutes after the latest one, plus a margin), so they never exceed the limit.
  const windowLeft = Math.max(lastPasswordAt, firstStepUpAt) + 15 * 60 * 1000 + 30 * 1000 - Date.now();
  if (windowLeft > 0) {
    console.log(`waiting ${Math.ceil(windowLeft / 1000)}s for the sign-in window to end before the administration checks`);
    await new Promise((r) => setTimeout(r, windowLeft));
  }
  const adminRow = (id, action) => `[data-admin-row="${id}"] form[action$="${action}"]`;
  const youId = () => page.$$eval('[data-admin-row]', (rows) => {
    const r = rows.find((x) => x.textContent.includes('· you'));
    return r ? r.getAttribute('data-admin-row') : null;
  });
  const ownSection = () => page.$eval('[data-testid=admin-own-mfa]', (el) => el.textContent.replace(/\s+/g, ' '));
  let reenabledSecret = null;
  const signInStrict = async (identifier, password) => {
    await signIn(identifier, password);
    await failIfStillOnLogin();
  };

  const adminP = await newCustomerPage();
  const customerP = await newCustomerPage();
  let promoted = null;
  let optOutP = null;
  let reenabledP = null;

  await step('customer refusal: a customer is refused the administrators section', async () => {
    await signInWithAuthenticator(customerP, EMAIL_INCLUDE, includeSecret);
    page = customerP;
    const r = await page.goto(BASE + '/admin?view=administrators', { waitUntil: 'load' });
    expect(r.status() === 403, `customer should get 403, got ${r.status()}`);
    expect(!(await bodyText()).includes('Usable administrators'), 'the section must not render for a customer');
  });

  await step('administrators section lists the signed-in administrator and the eligible customer', async () => {
    await signInWithAuthenticator(adminP, ADMIN.email, adminSecret, adminPw);
    page = adminP;
    await go('/admin?view=administrators');
    await expectText('Administrators');
    const usable = await page.$eval('[data-testid=admin-usable-count]', (el) => el.textContent.trim());
    expect(/Usable administrators: [1-9]/.test(usable), `usable count text: ${usable}`);
    const row = await page.$eval(`[data-customer-row="${ids.include}"]`, (el) => el.textContent.replace(/\s+/g, ' '));
    expect(row.includes('Eligible'), `customer should be eligible, row says: ${row}`);
    await page.screenshot({ path: path.join(out, 'admin-administrators.png'), fullPage: true });
  });

  await step('promotion with a wrong password is refused, changes nothing, and the customer stays signed in', async () => {
    page = adminP;
    await go('/admin?view=administrators');
    const f = `[data-customer-row="${ids.include}"] form[action$="/admin/administrators/grant"]`;
    await page.type(`${f} input[name=password]`, 'not-the-password-1');
    await page.type(`${f} input[name=totpCode]`, '000000');
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    const n = await notice();
    expect(n.includes('Your password was not accepted'), `notice: ${n}`);
    expect(!(await page.$(`[data-admin-row="${ids.include}"]`)), 'the customer must not be an administrator');
    page = customerP;
    await go('/dashboard');
    expect(page.url().endsWith('/dashboard'), `customer should still be signed in, got ${page.url()}`);
  });

  await step('promotion with the password and a fresh code makes the customer an administrator; their session ends', async () => {
    page = adminP;
    await go('/admin?view=administrators');
    const f = `[data-customer-row="${ids.include}"] form[action$="/admin/administrators/grant"]`;
    await page.type(`${f} input[name=password]`, adminPw);
    await page.type(`${f} input[name=totpCode]`, await codeFor(adminSecret));
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    const n = await notice();
    expect(n.includes('Administrator access granted'), `notice: ${n}`);
    expect(await page.$(`[data-admin-row="${ids.include}"]`), 'the new administrator is listed');
    page = customerP;
    await go('/dashboard');
    expect(page.url().includes('/login'), `the promoted person's old session must end, got ${page.url()}`);
  });

  await step('the new administrator signs in with password and code and reaches the section', async () => {
    promoted = await newCustomerPage();
    await signInWithAuthenticator(promoted, EMAIL_INCLUDE, includeSecret);
    page = promoted;
    await go('/admin?view=administrators');
    await expectText('Administrators');
    expect(await page.$('[data-testid=admin-own-mfa]'), 'own sign-in protection section is shown');
  });

  await step('revocation removes administrator access, and that administrator\'s session ends', async () => {
    page = adminP;
    await go('/admin?view=administrators');
    const f = adminRow(ids.include, '/admin/administrators/revoke');
    await page.type(`${f} input[name=password]`, adminPw);
    await page.type(`${f} input[name=totpCode]`, await codeFor(adminSecret));
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    const n = await notice();
    expect(n.includes('Administrator access removed'), `notice: ${n}`);
    page = promoted;
    await go('/admin?view=administrators');
    expect(page.url().includes('/login'), `the revoked administrator's session must end, got ${page.url()}`);
  });

  await step('promotion again, after revocation, restores the administrator', async () => {
    page = adminP;
    await go('/admin?view=administrators');
    const f = `[data-customer-row="${ids.include}"] form[action$="/admin/administrators/grant"]`;
    await page.type(`${f} input[name=password]`, adminPw);
    await page.type(`${f} input[name=totpCode]`, await codeFor(adminSecret));
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    expect((await notice()).includes('Administrator access granted'), 'promotion again should be granted');
    promoted = await newCustomerPage();
    await signInWithAuthenticator(promoted, EMAIL_INCLUDE, includeSecret);
    page = promoted;
    await go('/admin?view=administrators');
    expect(page.url().includes('/admin'), `administrator area expected, got ${page.url()}`);
  });

  await step('turning MFA off: a wrong password is refused and the protection stays on', async () => {
    page = promoted;
    await go('/admin?view=administrators');
    const f = 'form[action$="/admin/account/mfa/disable"]';
    await page.type(`${f} input[name=password]`, 'not-the-password-1');
    await page.type(`${f} input[name=totpCode]`, '000000');
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    expect((await notice()).includes('Your password was not accepted'), 'a wrong password must be refused');
    expect((await ownSection()).includes('Authenticator protection is on'), 'protection must still be on');
  });

  await step('turning MFA off with the password and a fresh code signs the administrator out', async () => {
    page = promoted;
    await go('/admin?view=administrators');
    const f = 'form[action$="/admin/account/mfa/disable"]';
    await page.type(`${f} input[name=password]`, CUSTOMER_PASSWORD);
    await page.type(`${f} input[name=totpCode]`, await codeFor(includeSecret));
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    expect(page.url().includes('/login'), `expected sign-in after disabling, got ${page.url()}`);
    await go('/dashboard');
    expect(page.url().includes('/login'), `the old session must not reach the dashboard, got ${page.url()}`);
  });

  await step('after turning MFA off, sign-in is password-only and reaches the administrator area', async () => {
    optOutP = await newCustomerPage();
    page = optOutP;
    await signInStrict(EMAIL_INCLUDE, CUSTOMER_PASSWORD);
    expect(page.url().includes('/admin') && !page.url().includes('/mfa'), `password-only sign-in expected, got ${page.url()}`);
    await go('/admin?view=administrators');
    expect((await ownSection()).includes('by your choice'), 'the opt-out must show in the section');
  });

  await step('starting to turn MFA back on shows the enrollment; abandoning it leaves the password-only preference', async () => {
    page = optOutP;
    await go('/admin?view=administrators');
    const f = 'form[action$="/admin/account/mfa/enable/start"]';
    await page.type(`${f} input[name=password]`, CUSTOMER_PASSWORD);
    await submitAndWait(`${f} button`);
    expect((await notice()).includes('Scan the code below'), 'enrollment should start');
    expect(await page.$('img[alt="Authenticator setup QR code"]'), 'the QR code is shown');
    // Abandon: leave without entering a code, sign out, and sign in again with the password only.
    await go('/dashboard');
    await logoutHere();
    await signInStrict(EMAIL_INCLUDE, CUSTOMER_PASSWORD);
    expect(page.url().includes('/admin') && !page.url().includes('/mfa'), `still password-only after abandoning, got ${page.url()}`);
    await go('/admin?view=administrators');
    const t = await ownSection();
    expect(t.includes('by your choice'), 'the opt-out is unchanged after abandoning');
    expect(!t.includes('Authenticator protection is on'), 'abandoning must not turn MFA on');
  });

  await step('a verified code from the enrollment turns MFA back on', async () => {
    page = optOutP;
    await go('/admin?view=administrators');
    const f = 'form[action$="/admin/account/mfa/enable/verify"]';
    expect(await page.$(f), 'the verification form is open (the pending enrollment is still there)');
    const secretText = await page.$eval('[data-testid=admin-own-mfa] p.font-mono', (el) => el.textContent.replace(/\s+/g, ''));
    reenabledSecret = base32Decode(secretText);
    await page.type(`${f} input[name=totpCode]`, await codeFor(reenabledSecret));
    await submitAndWait(`${f} button`);
    // Regression: a successful re-enable ends every session, including this browser's, and sends the administrator to sign-in.
    expect(new URL(page.url()).pathname.endsWith('/login'), `the verified re-enable must go to sign-in, got ${page.url()}`);
    const n = await notice();
    expect(n.includes('back on'), `notice: ${n}`);
  });

  await step('after the verified re-enable, the old administrator page no longer opens (session ended)', async () => {
    await go('/admin?view=administrators');
    expect(new URL(page.url()).pathname.endsWith('/login'), `the old session must not reach the administrators section, got ${page.url()}`);
    expect(!(await page.$('[data-testid=admin-own-mfa]')), 'the own-account section must not render');
  });

  await step('after the verified re-enable, sign-in asks for an authenticator code again', async () => {
    reenabledP = await newCustomerPage();
    page = reenabledP;
    await signInStrict(EMAIL_INCLUDE, CUSTOMER_PASSWORD);
    expect(page.url().includes('/mfa/verify') || page.url().includes('/mfa'), `a code must be required, got ${page.url()}`);
    await page.waitForSelector('[data-testid=mfa-method-authenticator]', { timeout: 15000 });
    await page.click('[data-testid=mfa-method-authenticator]');
    await page.waitForSelector('#mfa-code', { visible: true, timeout: 10000 });
    await page.type('#mfa-code', await codeFor(reenabledSecret));
    await page.click(sel('form[action="/mfa/verify"] button[type=submit]'));
    await page.waitForFunction(() => /\/dashboard$/.test(location.pathname) || !!document.querySelector('[role=alert]'), { timeout: 25000, polling: 250 }).catch(() => {});
    expect(page.url().endsWith('/dashboard'), `the verified code should sign in, got ${page.url()}`);
  });

  await step('phone-width screen: the administrators section fits without sideways scrolling', async () => {
    page = reenabledP;
    await page.setViewport({ width: 390, height: 844 });
    await go('/admin?view=administrators');
    const sw = await sidewaysScroll(page);
    const docWidth = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(docWidth <= 1, `document is ${docWidth}px wider than the screen`);
    expect(sw.scrolled <= 1, `user can scroll sideways by ${sw.scrolled}px`);
    expect(sw.cutOff === 0, `${sw.cutOff} element(s) cut off outside a scroll container`);
    await page.screenshot({ path: path.join(out, 'admin-administrators-phone.png'), fullPage: true });
    await page.setViewport({ width: 1280, height: 900 });
  });

  await step('the main administrator turns MFA off for their own account, then signs in with the password only', async () => {
    page = adminP;
    await go('/admin?view=administrators');
    const f = 'form[action$="/admin/account/mfa/disable"]';
    await page.type(`${f} input[name=password]`, adminPw);
    await page.type(`${f} input[name=totpCode]`, await codeFor(adminSecret));
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    expect(page.url().includes('/login'), `expected sign-out after disabling, got ${page.url()}`);
    const again = await newCustomerPage();
    page = again;
    await signInStrict(ADMIN.email, adminPw);
    expect(page.url().includes('/admin') && !page.url().includes('/mfa'), `password-only sign-in expected, got ${page.url()}`);
    await go('/admin?view=administrators');
    expect((await ownSection()).includes('by your choice'), 'the opt-out must show');
    optOutP = again;
  });

  await step('self-revocation: the opted-out administrator removes their own access with the password only', async () => {
    page = optOutP;
    await go('/admin?view=administrators');
    const id = await youId();
    expect(id, 'the signed-in administrator is marked "you"');
    const f = adminRow(id, '/admin/administrators/revoke');
    await page.type(`${f} input[name=password]`, adminPw);
    await page.type(`${f} input[name=totpCode]`, '000000');
    await page.click(`${f} input[name=confirm]`);
    await submitAndWait(`${f} button`);
    expect(page.url().includes('/login'), `self-revocation should end the session, got ${page.url()}`);
  });

  await step('demotion cleared the opt-out: the former administrator must now set up MFA as a customer', async () => {
    const back = await newCustomerPage();
    page = back;
    await signInStrict(ADMIN.email, adminPw);
    expect(page.url().includes('/mfa/setup'), `customer MFA setup expected, got ${page.url()}`);
    await page.screenshot({ path: path.join(out, 'demoted-admin-mfa-setup.png'), fullPage: true });
  });

} finally {
  fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(results, null, 2));
  await browser.close();
}
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
