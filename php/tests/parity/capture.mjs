/**
 * Visual parity check: the original Next.js app against the PHP app, page by page, at matching
 * viewports. Full-page screenshots are compared pixel by pixel. Results go to stdout as GitHub
 * annotations and to parity-out/results.json. CI-only; nothing here ships with the release.
 *
 * Public pages (PARITY_PAGES) are captured signed out. Signed-in pages (PARITY_AUTH_PAGES) are captured
 * from one session per app: the fixture customer signs in, enrols the authenticator from the setup key
 * shown on the page (as the browser flows do), and the same session captures every signed-in page at
 * both viewports. Each app has its own browser context, so cookies never cross between the two apps.
 *
 * Env:
 *   ORIGINAL_URL, PHP_URL          base URLs, no trailing slash
 *   PARITY_PAGES                   public paths, e.g. /login,/signup
 *   PARITY_AUTH_PAGES              signed-in paths, e.g. /dashboard
 *   PARITY_EMAIL, PARITY_PASSWORD  fixture customer (required when PARITY_AUTH_PAGES is set)
 *   CHROME_PATH                    Chrome executable
 *   PARITY_OUT                     output folder (default parity-out)
 *   PARITY_FAIL_ABOVE              fail a page/viewport whose differing pixels exceed this percentage
 *                                  (default 0.05). The check is enforced: a failure fails the job.
 */
import puppeteer from 'puppeteer-core';
import { PNG } from 'pngjs';
import pixelmatch from 'pixelmatch';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

const ORIGINAL = required('ORIGINAL_URL');
const PHP = required('PHP_URL');
const PUBLIC_PAGES = listEnv('PARITY_PAGES', '/login,/signup');
const AUTH_PAGES = listEnv('PARITY_AUTH_PAGES', '');
const OUT = process.env.PARITY_OUT ?? 'parity-out';
const FAIL_ABOVE = Number(process.env.PARITY_FAIL_ABOVE ?? '0.05');
const VIEWPORTS = {
  desktop: { width: 1440, height: 900, deviceScaleFactor: 1, isMobile: false },
  mobile: { width: 390, height: 844, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
};
const LOGIN = AUTH_PAGES.length ? { email: required('PARITY_EMAIL'), password: required('PARITY_PASSWORD') } : null;

function required(name) {
  const value = process.env[name];
  if (!value) throw new Error(`${name} is required`);
  return value.replace(/\/$/, '');
}
function listEnv(name, fallback) {
  return (process.env[name] ?? fallback).split(',').map((p) => p.trim()).filter(Boolean);
}

// Same freeze for both apps so only real layout differences remain.
const FREEZE_CSS = `*,*::before,*::after{transition:none!important;animation:none!important;caret-color:transparent!important}`;

// ---- TOTP (RFC 6238, SHA-1, 30 s), same as the browser flows ----------------------------------------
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
if (totpAt(Buffer.from('12345678901234567890'), 59) !== '287082') throw new Error('TOTP self-test failed');

// ---- sessions ---------------------------------------------------------------------------------------
// Both apps are driven through the same steps. Field names differ (the original's login field is
// "username", PHP's is "identifier"; the original's authenticator field is "totpCode", PHP's is "code"),
// and the original's forms have no action attribute (Next.js server actions navigate client-side), so
// the helpers find the field, submit the form that contains it, and wait for the URL to change.
async function fill(page, selector, value) {
  const el = await page.waitForSelector(selector, { timeout: 30000 });
  await el.type(value);
}
async function submitFormOf(page, selector) {
  const field = await page.waitForSelector(selector, { timeout: 30000 });
  // Prefer a typed submit; PHP forms may use a plain <button> that submits by default.
  const button = await field.evaluateHandle((el) => {
    if (!el.form) return null;
    return el.form.querySelector('button[type="submit"]') ?? el.form.querySelector('button:not([type="button"]):not([type="reset"])');
  });
  const handle = button.asElement();
  if (!handle) throw new Error(`no submit control found for ${selector} on ${new URL(page.url()).pathname}`);
  await handle.click();
}
async function waitForPath(page, pattern) {
  await page.waitForFunction((src) => new RegExp(src).test(location.pathname), { timeout: 45000 }, pattern.source);
}
async function signIn(browser, base, label) {
  const context = await browser.createBrowserContext();
  const page = await context.newPage();
  await page.setBypassCSP(true);
  await page.setViewport(VIEWPORTS.desktop);
  await page.goto(`${base}/login`, { waitUntil: 'networkidle0', timeout: 60000 });
  await fill(page, 'input[name=identifier], input[name=username]', LOGIN.email);
  await fill(page, 'input[name=password]', LOGIN.password);
  await submitFormOf(page, 'input[name=password]');
  await waitForPath(page, /\/mfa\/setup$/);
  await page.waitForSelector('[data-testid=totp-secret]', { timeout: 30000 });
  const secret = await page.$eval('[data-testid=totp-secret]', (el) => el.textContent);
  await fill(page, 'input[name=totpCode], input[name=code]', totpAt(base32Decode(secret), Date.now() / 1000));
  await submitFormOf(page, 'input[name=totpCode], input[name=code]');
  await waitForPath(page, /\/dashboard$/);
  return page;
}

// ---- capture and facts ------------------------------------------------------------------------------
async function capture(page, url, viewport, file) {
  await page.setViewport(VIEWPORTS[viewport]);
  await page.goto(url, { waitUntil: 'networkidle0', timeout: 60000 });
  const expected = new URL(url).pathname;
  const reached = new URL(page.url()).pathname;
  if (reached !== expected) throw new Error(`expected ${expected}, the page loaded ${reached}`);
  await page.addStyleTag({ content: FREEZE_CSS });
  await page.evaluate(() => document.fonts.ready);
  await new Promise((r) => setTimeout(r, 300));
  const buffer = await page.screenshot({ path: file, fullPage: true, type: 'png' });
  return PNG.sync.read(Buffer.from(buffer));
}

// Layout and wording facts read from the rendered page. Used to explain pixel differences.
async function facts(page, url, viewport) {
  await page.setViewport(VIEWPORTS[viewport]);
  await page.goto(url, { waitUntil: 'networkidle0', timeout: 60000 });
  await page.evaluate(() => document.fonts.ready);
  return page.evaluate(() => {
    const vw = window.innerWidth;
    // Text per element (not per text node), so one sentence split by {interpolation} stays whole.
    const BLOCK = new Set(['DIV','P','SECTION','UL','OL','LI','TABLE','THEAD','TBODY','TR','FORM','HEADER','NAV','MAIN','FOOTER','ASIDE','H1','H2','H3','H4','H5','H6','DETAILS','SUMMARY']);
    const lines = [];
    for (const el of document.body.querySelectorAll('*')) {
      if (el.closest('script,style,noscript')) continue;
      const style = getComputedStyle(el);
      if (style.display === 'none' || style.visibility === 'hidden') continue;
      const hasBlockChild = [...el.children].some((c) => BLOCK.has(c.tagName) && c.textContent.trim());
      if (hasBlockChild) continue;
      const t = el.textContent.replace(/\s+/g, ' ').trim();
      if (t && t.length < 400) lines.push(t);
    }
    const overflow = [];
    for (const el of document.body.querySelectorAll('*')) {
      const r = el.getBoundingClientRect();
      if (r.width > 0 && r.right > vw + 0.5) overflow.push(`${el.tagName.toLowerCase()}.${String(el.className).slice(0, 60)} right=${Math.round(r.right)}`);
      if (overflow.length >= 5) break;
    }
    const landmarks = {};
    for (const sel of ['header', 'nav', 'main', 'footer', 'h1', 'h2', 'aside', 'form', 'label', 'input', 'button', 'details', 'summary', 'p']) {
      const els = [...document.querySelectorAll(sel)].slice(0, 3);
      els.forEach((el, i) => {
        const r = el.getBoundingClientRect();
        landmarks[`${sel}[${i}]`] = `x=${Math.round(r.x)} y=${Math.round(r.y)} w=${Math.round(r.width)} h=${Math.round(r.height)}`;
      });
    }
    const inputs = [...document.querySelectorAll('input,button,select,textarea')].slice(0, 12).map((el) => {
      const r = el.getBoundingClientRect();
      return `${el.tagName.toLowerCase()}[${el.type || ''}] id=${el.id || '-'} x=${Math.round(r.x)} y=${Math.round(r.y)} w=${Math.round(r.width)} h=${Math.round(r.height)}`;
    });
    landmarks.controls = inputs.join(' ; ');
    return {
      scrollWidth: document.documentElement.scrollWidth,
      scrollHeight: document.documentElement.scrollHeight,
      lines,
      overflow,
      landmarks,
    };
  });
}

function padTo(png, width, height) {
  if (png.width === width && png.height === height) return png.data;
  const out = Buffer.alloc(width * height * 4, 255);
  for (let y = 0; y < png.height; y++) {
    png.data.copy(out, y * width * 4, y * png.width * 4, (y + 1) * png.width * 4);
  }
  return out;
}

// GitHub annotation messages: one annotation per page and viewport keeps the job under its 50-annotation cap.
function escapeAnnotation(text) {
  return text.replace(/%/g, '%25').replace(/\r/g, '%0D').replace(/\n/g, '%0A');
}
function diffLines(a, b) {
  const setA = new Set(a), setB = new Set(b);
  return {
    onlyOriginal: [...new Set(a)].filter((x) => !setB.has(x)),
    onlyPhp: [...new Set(b)].filter((x) => !setA.has(x)),
  };
}

const browser = await puppeteer.launch({
  executablePath: process.env.CHROME_PATH,
  headless: true,
  args: ['--no-sandbox', '--disable-dev-shm-usage', '--font-render-hinting=none'],
});

fs.mkdirSync(OUT, { recursive: true });
const results = [];
let failed = false;

/** Compare the two captures of one page and viewport, and record the result. */
async function compare(row, pagePath, viewport, a, b, fo, fp) {
  const width = Math.max(a.width, b.width);
  const height = Math.max(a.height, b.height);
  const diff = new PNG({ width, height });
  const mismatch = pixelmatch(padTo(a, width, height), padTo(b, width, height), diff.data, width, height, { threshold: 0.1 });
  fs.writeFileSync(path.join(OUT, `${row.slug}.diff.png`), PNG.sync.write(diff));
  const pct = (mismatch / (width * height)) * 100;
  Object.assign(row, {
    originalSize: `${a.width}x${a.height}`,
    phpSize: `${b.width}x${b.height}`,
    differentPixels: mismatch,
    differentPercent: Number(pct.toFixed(3)),
    thresholdPercent: FAIL_ABOVE,
    passed: pct <= FAIL_ABOVE,
  });
  const words = diffLines(fo.lines, fp.lines);
  row.facts = {
    original: { scrollWidth: fo.scrollWidth, scrollHeight: fo.scrollHeight, landmarks: fo.landmarks, overflow: fo.overflow },
    php: { scrollWidth: fp.scrollWidth, scrollHeight: fp.scrollHeight, landmarks: fp.landmarks, overflow: fp.overflow },
    textOnlyOriginal: words.onlyOriginal,
    textOnlyPhp: words.onlyPhp,
  };
  const sizeNote = a.width !== b.width || a.height !== b.height ? ` size differs (original ${a.width}x${a.height}, php ${b.width}x${b.height})` : '';
  const report = [`${pct.toFixed(3)}% of pixels differ (threshold ${FAIL_ABOVE}%).${sizeNote}`,
    `document: original ${fo.scrollWidth}x${fo.scrollHeight}, php ${fp.scrollWidth}x${fp.scrollHeight}`];
  for (const key of Object.keys(fo.landmarks)) {
    if (key === 'controls' || key.startsWith('input[')) continue;
    if (fo.landmarks[key] !== fp.landmarks[key]) report.push(`box ${key}: original ${fo.landmarks[key]} | php ${fp.landmarks[key] ?? 'missing'}`);
  }
  if (pct > 0 && fo.landmarks.controls !== fp.landmarks.controls) {
    report.push(`controls original: ${fo.landmarks.controls}`);
    report.push(`controls php: ${fp.landmarks.controls}`);
  }
  if (fo.overflow.length) report.push(`overflow original: ${fo.overflow.join(' | ')}`);
  if (fp.overflow.length) report.push(`overflow php: ${fp.overflow.join(' | ')}`);
  report.push(`text only in original: ${words.onlyOriginal.slice(0, 40).join(' | ') || 'none'}`);
  report.push(`text only in php: ${words.onlyPhp.slice(0, 40).join(' | ') || 'none'}`);
  const level = pct > FAIL_ABOVE ? 'error' : 'notice';
  if (pct > FAIL_ABOVE) failed = true;
  console.log(`::${level} title=parity ${pagePath} ${viewport}::${escapeAnnotation(report.join('\n'))}`);
}

function slugFor(pagePath, viewport) {
  return `${pagePath.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'home'}-${viewport}`;
}

try {
  // Signed-out pages: each capture uses a fresh page in the shared browser.
  for (const pagePath of PUBLIC_PAGES) {
    for (const viewport of Object.keys(VIEWPORTS)) {
      const slug = slugFor(pagePath, viewport);
      const row = { page: pagePath, viewport, slug, auth: false };
      results.push(row);
      try {
        const pa = await browser.newPage(); await pa.setBypassCSP(true);
        const pb = await browser.newPage(); await pb.setBypassCSP(true);
        const a = await capture(pa, `${ORIGINAL}${pagePath}`, viewport, path.join(OUT, `${slug}.original.png`));
        const b = await capture(pb, `${PHP}${pagePath}`, viewport, path.join(OUT, `${slug}.php.png`));
        const fo = await facts(pa, `${ORIGINAL}${pagePath}`, viewport);
        const fp = await facts(pb, `${PHP}${pagePath}`, viewport);
        await pa.close(); await pb.close();
        await compare(row, pagePath, viewport, a, b, fo, fp);
      } catch (error) {
        row.error = String(error && error.message ? error.message : error).slice(0, 300);
        row.passed = false;
        failed = true;
        console.log(`::error title=parity ${pagePath} ${viewport}::capture failed: ${row.error}`);
      }
    }
  }

  // Signed-in pages: one session per app, reused for both viewports.
  if (AUTH_PAGES.length) {
    let sessions = null;
    try {
      sessions = { original: await signIn(browser, ORIGINAL, 'original'), php: await signIn(browser, PHP, 'php') };
    } catch (error) {
      failed = true;
      console.log(`::error title=parity sign-in::${escapeAnnotation(String(error && error.message ? error.message : error).slice(0, 400))}`);
    }
    for (const pagePath of sessions ? AUTH_PAGES : []) {
      for (const viewport of Object.keys(VIEWPORTS)) {
        const slug = slugFor(pagePath, viewport);
        const row = { page: pagePath, viewport, slug, auth: true };
        results.push(row);
        try {
          const a = await capture(sessions.original, `${ORIGINAL}${pagePath}`, viewport, path.join(OUT, `${slug}.original.png`));
          const b = await capture(sessions.php, `${PHP}${pagePath}`, viewport, path.join(OUT, `${slug}.php.png`));
          const fo = await facts(sessions.original, `${ORIGINAL}${pagePath}`, viewport);
          const fp = await facts(sessions.php, `${PHP}${pagePath}`, viewport);
          await compare(row, pagePath, viewport, a, b, fo, fp);
        } catch (error) {
          row.error = String(error && error.message ? error.message : error).slice(0, 300);
          row.passed = false;
          failed = true;
          console.log(`::error title=parity ${pagePath} ${viewport}::capture failed: ${row.error}`);
        }
      }
    }
  }
} finally {
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
}

if (failed) process.exitCode = 1;
