/**
 * Parity check: the original Next.js app against the PHP app, route by route, at desktop (1440x900)
 * and mobile (390x844). CI-only; nothing here ships with the release.
 *
 * Every route in pages.json is checked on BOTH apps. A route passes only when all of these hold:
 *   - the final path and query equal the requested route (no redirect to the wrong page)
 *   - document.title equals the original's metadata title
 *   - every required control selector exists, and the active transfer tab is the expected one
 *   - every seeded value the route requires appears on the page
 *   - no forbidden text (generic error screens, the removed replacement banner, ...) appears
 *   - the visible text matches across the two apps (normalized; documented exceptions only)
 *   - the PHP page does not scroll sideways at its viewport width
 *   - the full-page screenshots differ by no more than PARITY_FAIL_ABOVE percent of pixels
 * Any failure fails the job. Signed-out routes use a fresh browser context each; signed-in routes use
 * one context per role per app, signed in through the real login and authenticator steps.
 *
 * Env: ORIGINAL_URL, PHP_URL, PARITY_EMAIL, PARITY_PASSWORD, PARITY_ADMIN_EMAIL, PARITY_ADMIN_PASSWORD,
 *      CHROME_PATH, PARITY_OUT (default parity-out), PARITY_FAIL_ABOVE (default 0.05),
 *      PARITY_ONLY (optional comma list of route paths, for debugging),
 *      PARITY_DUMP (optional comma list of route paths whose full visible text is printed for both apps).
 */
import puppeteer from 'puppeteer-core';
import { PNG } from 'pngjs';
import pixelmatch from 'pixelmatch';
import jsQR from 'jsqr';
import fs from 'node:fs';
import path from 'node:path';
import { decodeWith, svgMatrix, matrixRgba, uriShape, qrStructure, decodeDataUrl } from './qr-tools.mjs';

import crypto from 'node:crypto';

const ORIGINAL = required('ORIGINAL_URL');
const PHP = required('PHP_URL');
const OUT = process.env.PARITY_OUT ?? 'parity-out';
const FAIL_ABOVE = Number(process.env.PARITY_FAIL_ABOVE ?? '0.05');
const SPEC = JSON.parse(fs.readFileSync(new URL('./pages.json', import.meta.url), 'utf8'));
const DUMP = new Set((process.env.PARITY_DUMP ?? '').split(',').filter(Boolean));
const ONLY = process.env.PARITY_ONLY ? new Set(process.env.PARITY_ONLY.split(',')) : null;
const VIEWPORTS = {
  desktop: { width: 1440, height: 900, deviceScaleFactor: 1, isMobile: false },
  mobile: { width: 390, height: 844, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
};
const CREDS = {
  customer: { email: required('PARITY_EMAIL'), password: required('PARITY_PASSWORD') },
  admin: { email: required('PARITY_ADMIN_EMAIL'), password: required('PARITY_ADMIN_PASSWORD') },
};
const APPS = { original: ORIGINAL, php: PHP };
// Approved presentation differences (pages.json approvedDifferences). They are applied to the ORIGINAL page only,
// so the original shows the approved wording and layout; the PHP page is never edited. Each edit names the routes
// it may apply to, and the job output reports how many times it applied, so an edit that matches nothing is visible.
const APPROVED = JSON.parse(fs.readFileSync(new URL('./pages.json', import.meta.url), 'utf8')).approvedDifferences ?? [];
async function applyApprovedEdits(page, routePath, app) {
  if (app !== 'original') return [];
  const edits = APPROVED.filter((d) => new RegExp(d.routes).test(routePath.split('?')[0]));
  if (!edits.length) return [];
  return page.evaluate((list) => {
    const out = [];
    for (const d of list) {
      if (typeof d.replace === 'string') {
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        const nodes = [];
        while (walker.nextNode()) nodes.push(walker.currentNode);
        let n = 0;
        for (const t of nodes) if (t.nodeValue.includes(d.find)) { t.nodeValue = t.nodeValue.split(d.find).join(d.replace); n++; }
        out.push(`${d.id}: ${n} text node(s) relabelled`);
      } else if (typeof d.clone === 'string') {
        // Adds an item the approved PHP page has and the original does not. Scoped to the navigation named in `within`,
        // and limited to the tags in `tags`: exactly the desktop link and the mobile option are copied. Any other count
        // (for example a hidden button with the same text) is a failure, not a silent clone.
        const scope = d.within ? [...document.body.querySelectorAll(d.within)] : [document.body];
        const tags = new Set((d.tags || ['*']).map((t) => t.toUpperCase()));
        const candidates = scope.flatMap((root) => [...root.querySelectorAll('*')]).filter((el) => tags.has('*') || tags.has(el.tagName));
        const els = candidates.filter((el) => el.textContent.replace(/\s+/g, ' ').trim() === d.find);
        const innermost = els.filter((el) => !els.some((o) => o !== el && el.contains(o)));
        if (d.expect !== undefined && innermost.length !== d.expect) {
          throw new Error(`${d.id}: expected ${d.expect} element(s) to clone, found ${innermost.length}`);
        }
        for (const el of innermost) { const copy = el.cloneNode(true); copy.textContent = d.clone; el.after(copy); }
        out.push(`${d.id}: ${innermost.length} element(s) cloned`);
      } else {
        const els = [...document.body.querySelectorAll('*')].filter((el) => el.textContent.replace(/\s+/g, ' ').trim() === d.find);
        const innermost = els.filter((el) => !els.some((o) => o !== el && el.contains(o)));
        for (const el of innermost) el.remove();
        out.push(`${d.id}: ${innermost.length} element(s) removed`);
      }
    }
    return out;
  }, edits);
}
const PHP_BASE_PATH = new URL(PHP).pathname.replace(/\/$/, '');

function required(name) {
  const value = process.env[name];
  if (!value) throw new Error(`${name} is required`);
  return value.replace(/\/$/, '');
}

// Same freeze for both apps so only real layout differences remain.
const FREEZE_CSS = '*,*::before,*::after{transition:none!important;animation:none!important;caret-color:transparent!important}';

// ---- TOTP (RFC 6238, SHA-1, 30 s), as in the browser flows ------------------------------------------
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

/**
 * Reads the setup QR code the page shows: decodes the image itself and checks that it encodes a TOTP provisioning URI
 * whose secret equals the displayed setup key. Returns the URI's parameters (the secret is returned for the code).
 */
// ---- QR decoding ------------------------------------------------------------------------------------------
// Two decoders that share no code: jsQR (JavaScript) and ZXing (C++ compiled to WebAssembly). A render counts as
// decoded only when both return the same text. The check reads the QR as it is displayed in the page.
const QR_SEL = "img[alt='Authenticator setup QR code']";
const QR_SCALES = [4, 3, 2];
let qrFailures = 0;
/** How each authenticated sign-in enrolled: 'qr' (the decoded secret) or 'manual-key-fallback'. Written to the results. */
const ENROLMENTS = [];
/** Every QR read in this run: fingerprint of the SVG (SHA-256, first 16 hex), its grid, and its structure. No secret. */
const QR_LOG = [];


const qrReads = new WeakMap();
let qrSeq = 0;
// Secret-bearing files (SVG, PNG renders, key) go only to PARITY_SECRET_DIR, outside the uploaded results folder.
const SECRET_DIR = process.env.PARITY_SECRET_DIR ?? null;
function writeSecret(name, data) {
  if (!SECRET_DIR) return;
  fs.mkdirSync(SECRET_DIR, { recursive: true });
  fs.writeFileSync(path.join(SECRET_DIR, name), data);
}
const sha16 = (text) => crypto.createHash('sha256').update(text).digest('hex').slice(0, 16);
/** Attaches a module grid to a result without making it part of the JSON output. */
const hiddenGrid = (obj, grid) => Object.defineProperty(obj, '_dark', { value: grid ? grid.dark : null, enumerable: false });
/** Number of QR modules that differ between two grids of the same size (a count only). */
function moduleDiff(a, b) {
  if (!a || !b) return null;
  if (a.length !== b.length) return 'size differs';
  let d = 0;
  for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) d += 1;
  return d;
}

/**
 * Compares the page with fresh GETs of the same URL, three times. Safe for the setup page: while a pending secret is
 * fresh, Auth::pendingSecret returns the stored secret, so a GET cannot generate a new one (only beginSetup does, and
 * only when nothing is pending). Each fresh SVG is decoded here (jsQR and ZXing on its module grid) and written to the
 * secret directory; only hashes and booleans are returned.
 */
async function freshCompare(page, seq, domSrc, domShown) {
  const samples = [];
  for (let i = 1; i <= 3; i++) {
    const html = await page.evaluate(async () => (await fetch(location.href, { cache: 'no-store', credentials: 'same-origin' })).text());
    const img = html.match(/<img src="([^"]+)" alt="Authenticator setup QR code"/);
    const key = html.match(/data-testid="?totp-secret"?[^>]*>([^<]*)</);
    const src = img ? img[1].replace(/&amp;/g, '&') : '';
    const shown = key ? key[1].replace(/\s+/g, '') : '';
    const sample = { i, htmlBytes: html.length, keyPresent: shown !== '', keyMatchesDom: shown !== '' && shown === domShown, imageMatchesDom: src !== '' && src === domSrc, srcSha: sha16(src), srcLength: src.length, keySha: sha16(shown) };
    if (src) {
      const svgText = decodeDataUrl(src);
      writeSecret(`qr-${seq}-fresh${i}.svg`, svgText);
      const grid = svgMatrix(svgText);
      hiddenGrid(sample, grid);
      if (grid) {
        const rgba = matrixRgba(grid);
        const jsqrText = await decodeWith('jsqr', rgba.data, rgba.width, rgba.height);
        const zxingText = await decodeWith('zxing', rgba.data, rgba.width, rgba.height);
        const text = jsqrText ?? zxingText;
        sample.grid = { modules: grid.n, jsqrDecodes: jsqrText !== null, zxingDecodes: zxingText !== null, secretMatchesDisplayed: text !== null && uriShape(text, shown).secretMatchesDisplayed === true };
      } else {
        sample.grid = null;
      }
    }
    samples.push(sample);
  }
  return { samples };
}

/**
 * Records each /mfa/setup document the browser receives (the exact HTML the server sent): the image's source hash,
 * the key's hash, and whether the image decodes in jsQR and ZXing. Installed before sign-in so the first document counts.
 */
const setupDocs = new WeakMap();
function recordSetupDocs(page) {
  const list = [];
  setupDocs.set(page, list);
  page.on('response', (res) => {
    try {
      const url = new URL(res.url());
      if (res.status() !== 200 || !/\/mfa\/setup$/.test(url.pathname) || res.request().resourceType() !== 'document') return;
      list.push((async () => {
        const html = await res.text();
        const img = html.match(/<img src="([^"]+)" alt="Authenticator setup QR code"/);
        const key = html.match(/data-testid="?totp-secret"?[^>]*>([^<]*)</);
        const src = img ? img[1].replace(/&amp;/g, '&') : '';
        const shown = key ? key[1].replace(/\s+/g, '') : '';
        // The page HTML with the image removed: a hash of everything else, including the provisioning URI text.
        const pageNoImg = html.replace(/<img src=\"[^\"]+\" alt=\"Authenticator setup QR code\"/, '');
        const out = { srcSha: sha16(src), srcLength: src.length, keySha: sha16(shown), pageSansImgSha: sha16(pageNoImg), decodes: null };
        const grid = src ? svgMatrix(decodeDataUrl(src)) : null;
        hiddenGrid(out, grid);
        if (grid) {
          const rgba = matrixRgba(grid);
          out.decodes = { jsqr: (await decodeWith('jsqr', rgba.data, rgba.width, rgba.height)) !== null, zxing: (await decodeWith('zxing', rgba.data, rgba.width, rgba.height)) !== null };
        }
        return out;
      })().catch((error) => ({ error: String(error.message ?? error).slice(0, 120) })));
    } catch { /* not a page response */ }
  });
  return list;
}

async function qrParams(page, label = 'QR', opts = {}) {
  const seq = ++qrSeq;
  // One browser evaluation: the displayed key, the image's src and currentSrc, its load state, and a marker that
  // identifies the document. A changed marker means the page was replaced; an unchanged one means it was not.
  const state = await page.evaluate((sel) => {
    const img = document.querySelector(sel);
    const key = document.querySelector('[data-testid=totp-secret]');
    if (!window.__fmbQrDoc) window.__fmbQrDoc = Math.random().toString(36).slice(2, 10);
    return {
      src: img ? img.src : '', currentSrc: img ? img.currentSrc : '', complete: img ? img.complete : false,
      naturalWidth: img ? img.naturalWidth : 0, shown: (key ? key.textContent : '').replace(/\s+/g, ''),
      doc: window.__fmbQrDoc, imgCount: document.querySelectorAll(sel).length, readyState: document.readyState,
      navEntries: performance.getEntriesByType('navigation').length,
    };
  }, QR_SEL);
  const src = state.src;
  const shown = state.shown;
  const readState = {
    seq, doc: state.doc, imgCount: state.imgCount, navEntries: state.navEntries, readyState: state.readyState,
    complete: state.complete, naturalWidth: state.naturalWidth, currentSrcIsSrc: state.currentSrc === state.src,
    srcSha: sha16(src), shownSha: sha16(shown), path: new URL(page.url()).pathname, fresh: null,
    documents: await Promise.all(setupDocs.get(page) ?? []),
  };
  writeSecret(`qr-${seq}-key.json`, JSON.stringify({ label, key: shown }));
  // Diagnostics only: a short hash of the displayed key (never the key), the page path, and the read's index on this page.
  const readOn = { path: readState.path, index: (qrReads.get(page) ?? 0) + 1, shownKey: readState.shownSha, state: readState };
  qrReads.set(page, readOn.index);
  const renders = await page.$eval(QR_SEL, async (img, scales) => {
    if (!img.complete) await new Promise((ok, fail) => { img.onload = ok; img.onerror = fail; });
    // Some engines report no intrinsic size for an SVG; the drawn box is then the element's attribute size.
    const usedAttributeSize = img.naturalWidth === 0;
    const baseW = usedAttributeSize ? img.width : img.naturalWidth;
    const baseH = usedAttributeSize ? img.height : img.naturalHeight;
    const cs = getComputedStyle(img);
    const metrics = {
      complete: img.complete, naturalWidth: img.naturalWidth, naturalHeight: img.naturalHeight, usedAttributeSize,
      attributeWidth: img.getAttribute('width'), renderedWidth: Math.round(img.getBoundingClientRect().width),
      devicePixelRatio: window.devicePixelRatio, display: cs.display, visibility: cs.visibility, opacity: cs.opacity,
    };
    const out = [];
    for (const scale of scales) {
      try {
        const iw = baseW * scale, ih = baseH * scale;
        const pad = Math.round(iw * 0.12);
        const canvas = document.createElement('canvas');
        canvas.width = iw + 2 * pad; canvas.height = ih + 2 * pad;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, pad, pad, iw, ih);
        out.push({ scale, iw, pad, png: canvas.toDataURL('image/png') });
      } catch (error) {
        out.push({ scale, error: String(error.message ?? error) });
      }
    }
    return { metrics, out };
  }, QR_SCALES);

  const decoded = [];
  for (const r of renders.out) {
    if (r.error) { decoded.push({ scale: r.scale, error: r.error }); continue; }
    const png = PNG.sync.read(Buffer.from(r.png.slice(r.png.indexOf(',') + 1), 'base64'));
    const jsqrText = await decodeWith('jsqr', png.data, png.width, png.height);
    const zxingText = await decodeWith('zxing', png.data, png.width, png.height);
    decoded.push({ ...r, png, jsqrText, zxingText, agreed: jsqrText !== null && jsqrText === zxingText });
  }
  const winner = decoded.find((r) => r.agreed);
  const svgText = decodeDataUrl(src);
  const fingerprint = crypto.createHash('sha256').update(svgText).digest('hex').slice(0, 16);
  const grid = svgMatrix(svgText);
  const structure = grid ? qrStructure(grid) : null;
  writeSecret(`qr-${seq}.svg`, svgText);
  for (const r of decoded) if (r.png) writeSecret(`qr-${seq}-${r.scale}x.png`, PNG.sync.write(r.png));
  if (opts.fresh) {
    readState.fresh = await freshCompare(page, seq, src, shown);
    const reference = readState.fresh.samples.find((x) => x.grid?.jsqrDecodes)?._dark ?? null;
    for (const d of readState.documents) d.moduleDiffFromFreshDecodable = moduleDiff(d._dark, reference);
    if (reference) for (const d of readState.documents) d.lengthDiffFromFresh = d.srcLength - (readState.fresh.samples[0]?.srcLength ?? d.srcLength);
  }
  if (winner) {
    const u = new URL(winner.jsqrText);
    if (u.protocol !== 'otpauth:' || u.host !== 'totp') throw new Error('the QR code does not encode a TOTP provisioning URI');
    const secret = u.searchParams.get('secret') ?? '';
    if (!secret || secret !== shown) throw new Error('the QR secret does not match the displayed setup key');
    QR_LOG.push({ label, outcome: 'decoded', scale: winner.scale, fingerprint, grid: grid?.n ?? null, structure, ...readOn });
    return {
      label: decodeURIComponent(u.pathname.replace(/^\//, '')),
      issuer: u.searchParams.get('issuer'),
      algorithm: u.searchParams.get('algorithm'),
      digits: u.searchParams.get('digits'),
      period: u.searchParams.get('period'),
      secret,
      scale: winner.scale,
    };
  }

  // Not decoded: keep what is needed to find the cause. Nothing printed here or in the error carries the secret or URI.
  qrFailures += 1;
  const tag = String(qrFailures);
  fs.mkdirSync(OUT, { recursive: true });
  const matrix = svgMatrix(svgText);
  const diag = {
    label, image: renders.metrics,
    svg: { bytes: svgText.length, moduleGrid: matrix?.n ?? null, darkModules: matrix ? matrix.dark.reduce((a, b) => a + b, 0) : null },
    matrix: null, renders: [],
  };
  if (matrix) {
    const rgba = matrixRgba(matrix);
    const mj = await decodeWith('jsqr', rgba.data, rgba.width, rgba.height);
    const mz = await decodeWith('zxing', rgba.data, rgba.width, rgba.height);
    diag.matrix = { jsqrDecodes: mj !== null, zxingDecodes: mz !== null, decodersAgree: mj !== null && mj === mz, uri: uriShape(mj ?? mz ?? '', shown) };
  }
  diag.fingerprint = fingerprint;
  diag.structure = structure;
  QR_LOG.push({ label, outcome: 'not decoded', fingerprint, grid: grid?.n ?? null, structure, ...readOn });
  for (const r of decoded) {
    if (r.error) { diag.renders.push({ scale: r.scale, error: r.error }); continue; }
    const entry = { scale: r.scale, pixels: [r.png.width, r.png.height], jsqrDecodes: r.jsqrText !== null, zxingDecodes: r.zxingText !== null, decodersAgree: r.agreed };
    if (matrix) {
      // Each module's centre in the render, read as dark or light, compared with the SVG's own module grid.
      const ms = r.iw / matrix.n;
      let mismatches = 0;
      const sample = [];
      for (let y = 0; y < matrix.n; y++) for (let x = 0; x < matrix.n; x++) {
        const px = Math.round(r.pad + (x + 0.5) * ms), py = Math.round(r.pad + (y + 0.5) * ms);
        const i = (py * r.png.width + px) * 4;
        const lum = 0.299 * r.png.data[i] + 0.587 * r.png.data[i + 1] + 0.114 * r.png.data[i + 2];
        if ((lum < 128) !== (matrix.dark[y * matrix.n + x] === 1)) { mismatches += 1; if (sample.length < 8) sample.push([x, y]); }
      }
      Object.assign(entry, { modules: matrix.n * matrix.n, moduleMismatches: mismatches, mismatchSample: sample });
    }
    diag.renders.push(entry);
  }
  fs.writeFileSync(path.join(OUT, `qr-diagnostics-${tag}.json`), JSON.stringify(diag, null, 2));
  const per = diag.renders.map((r) => (r.error ? `${r.scale}x error` : `${r.scale}x ${r.decodersAgree ? 'decodes' : r.jsqrDecodes || r.zxingDecodes ? 'decoders disagree' : 'no decode'}${r.moduleMismatches !== undefined ? `, module mismatches ${r.moduleMismatches}/${r.modules}` : ''}`)).join('; ');
  const m = diag.matrix ? (diag.matrix.decodersAgree ? 'decodes in both engines' : 'does not decode in both engines') : 'not parsed';
  const st = structure ? `format ${structure.formatValid ? 'valid' : 'INVALID'}, copies ${structure.formatCopiesAgree ? 'agree' : 'differ'}, version info ${structure.versionInfoValid === 'not required' ? 'not required' : structure.versionInfoValid ? 'valid' : 'INVALID'}` : 'structure not read';
  throw new Error(`the QR image does not decode (${per}); the SVG's own module grid ${m}; ${st}; svg ${fingerprint}; displayed key ${readOn.shownKey}, read ${readOn.index} on ${readOn.path} (see qr-diagnostics-${tag}.json)`);
}

// ---- sign-in (one context per role per app) ---------------------------------------------------------
async function fill(page, selector, value) {
  const el = await page.waitForSelector(selector, { timeout: 30000 });
  await el.type(value);
}
async function submitFormOf(page, selector) {
  const field = await page.waitForSelector(selector, { timeout: 30000 });
  const button = await field.evaluateHandle((el) => {
    if (!el.form) return null;
    return el.form.querySelector('button[type="submit"]') ?? el.form.querySelector('button:not([type="button"]):not([type="reset"])');
  });
  const handle = button.asElement();
  if (!handle) throw new Error(`no submit control found for ${selector}`);
  await handle.click();
}
async function signIn(browser, base, creds, label) {
  const context = await browser.createBrowserContext();
  const page = await context.newPage();
  // Instrumented from the first document, so a touch sent during sign-in carries an id like any other.
  await instrumentTouches(page);
  recordSetupDocs(page);
  await page.setBypassCSP(true);
  await page.setViewport(VIEWPORTS.desktop);
  await page.goto(`${base}/login`, { waitUntil: 'networkidle0', timeout: 60000 });
  await fill(page, 'input[name=identifier], input[name=username]', creds.email);
  await fill(page, 'input[name=password]', creds.password);
  await submitFormOf(page, 'input[name=password]');
  await page.waitForFunction(() => /\/mfa\/setup$/.test(location.pathname), { timeout: 45000 });
  await page.waitForSelector('[data-testid=totp-secret]', { timeout: 30000 });
  // The code comes from the secret the QR code encodes (qrParams checks it equals the displayed key). Sign-in reaching
  // the dashboard therefore proves that the QR code enrols the same key the account now uses.
  // A QR that fails its own check is reported on the MFA route; sign-in falls back to the displayed key so that one
  // finding does not block every authenticated route.
  let secret;
  let via = 'qr';
  let qrError = null;
  try {
    secret = (await qrParams(page, label)).secret;
  } catch (error) {
    via = 'manual-key-fallback';
    qrError = String(error.message ?? error).slice(0, 300);
    secret = (await page.$eval('[data-testid=totp-secret]', (el) => el.textContent)).replace(/\s+/g, '');
  }
  await fill(page, 'input[name=totpCode], input[name=code]', totpAt(base32Decode(secret), Date.now() / 1000));
  await submitFormOf(page, 'input[name=totpCode], input[name=code]');
  await page.waitForFunction(() => !/\/(login|mfa\/)/.test(location.pathname), { timeout: 45000 });
  const at = new URL(page.url()).pathname;
  if (/\/(login|mfa\/)/.test(at)) throw new Error(`${label}: sign-in did not complete (at ${at})`);
  return { context, page, enrolment: { via, qrError, signedIn: true } };
}

/** Password step only: leaves the browser on the MFA page the state needs (setup or verify). */
async function signInToMfa(browser, base, creds, label, expectedPath) {
  const context = await browser.createBrowserContext();
  const page = await context.newPage();
  // Instrumented from the first document, so a touch sent during sign-in carries an id like any other.
  await instrumentTouches(page);
  recordSetupDocs(page);
  await page.setBypassCSP(true);
  await page.setViewport(VIEWPORTS.desktop);
  await page.goto(`${base}/login`, { waitUntil: 'networkidle0', timeout: 60000 });
  await fill(page, 'input[name=identifier], input[name=username]', creds.email);
  await fill(page, 'input[name=password]', creds.password);
  await submitFormOf(page, 'input[name=password]');
  await page.waitForFunction((want) => new RegExp(`${want}$`).test(location.pathname), { timeout: 45000 }, expectedPath);
  return { context, page };
}

// ---- helpers ----------------------------------------------------------------------------------------
/** Finds the path of the first link matching route.discover on the app's own page (signed in as the route needs). */
async function discover(spec, sessions) {
  const resolved = {};
  const d = spec.discover;
  for (const app of Object.keys(APPS)) {
    const page = sessions[spec.auth]?.[app];
    if (!page) continue;
    try {
      await page.setViewport(VIEWPORTS.desktop);
      await page.goto(`${APPS[app]}${d.from}`, { waitUntil: 'domcontentloaded', timeout: NAV_TIMEOUT_MS });
      // The link is in the DOM once parsed; background requests must not decide whether it can be read.
      await page.waitForNetworkIdle({ idleTime: 500, timeout: NET_IDLE_TIMEOUT_MS }).catch(() => {});
      const href = await page.evaluate((sel, index) => {
        const el = document.querySelectorAll(sel)[index];
        return el ? el.getAttribute('href') : null;
      }, d.selector, d.index ?? 0);
      if (href) {
        const u = new URL(href, `${APPS[app]}${d.from}`);
        let p = u.pathname;
        if (app === 'php' && PHP_BASE_PATH && p.startsWith(PHP_BASE_PATH)) p = p.slice(PHP_BASE_PATH.length) || '/';
        resolved[app] = p + u.search;
      }
    } catch (error) {
      console.log(`::warning title=parity discover ${spec.path} ${app}::${escapeAnnotation(String(error.message ?? error).slice(0, 200))}`);
    }
  }
  return { ...spec, resolved };
}
/** The route as one app should request it: a discovered path replaces the static one. */
function effectiveRoute(route, app) {
  if (!route.discover) return route;
  const path = route.resolved?.[app];
  return path ? { ...route, path, phpPath: undefined } : null;
}
function targetFor(route, app) {
  const [pathOnly, query] = route.path.split('?');
  const p = route.phpPath ? route.phpPath.split('?')[0] : pathOnly;
  const q = route.phpPath && route.phpPath.includes('?') ? route.phpPath.split('?')[1] : query;
  return `${APPS[app]}${p}${q ? '?' + q : ''}`;
}
function expectedLocation(route, app) {
  const [pathOnly, query] = route.path.split('?');
  const p = route.phpPath ? route.phpPath.split('?')[0] : pathOnly;
  const q = route.phpPath && route.phpPath.includes('?') ? route.phpPath.split('?')[1] : query;
  return { path: p, search: q ? '?' + q : '' };
}
function reachedLocation(url, app) {
  const u = new URL(url);
  const basePath = app === 'php' ? PHP_BASE_PATH : '';
  let p = u.pathname;
  if (basePath && p.startsWith(basePath)) p = p.slice(basePath.length) || '/';
  return { path: p, search: u.search };
}
const normalize = (text) => text.toLowerCase().replace(/[^a-z0-9$%]+/g, '');

/**
 * Opens a route and returns the notes about its network state. A route is ready when its document has loaded (the
 * 'load' event), its required controls are present (checked by inspect), and the screenshot is taken then. Requests
 * still open after that are recorded as notes, not failures: a server that never answers shows up as a missing
 * control or text, and a request the page does not need (session touch, favicon, prefetch) must not decide readiness.
 */
/**
 * Readiness before a screenshot: fonts loaded, every visible image loaded, no region still loading, the route's
 * required text shown, and its controls visible and enabled. Polled for READY_WAIT_MS; whatever is still unmet is
 * returned and reported as a capture error. This is not a network-silence rule.
 */
const READY_WAIT_MS = 10000;
async function readiness(page, route) {
  await page.evaluate(() => document.fonts.ready);
  const deadline = Date.now() + READY_WAIT_MS;
  let problems;
  do {
    problems = await page.evaluate((spec) => {
      const out = [];
      if (document.fonts.status !== 'loaded') out.push(`fonts are ${document.fonts.status}`);
      const shownImages = [...document.images].filter((i) => i.getBoundingClientRect().width > 0);
      const unloaded = shownImages.filter((i) => !i.complete || (i.naturalWidth === 0 && !i.src.startsWith('data:image/svg')));
      if (unloaded.length) out.push(`${unloaded.length} image(s) not loaded (${unloaded.slice(0, 3).map((i) => i.getAttribute('alt') || i.src.slice(-40)).join(', ')})`);
      const busy = document.querySelectorAll('[aria-busy="true"]').length;
      if (busy) out.push(`${busy} region(s) still loading (aria-busy)`);
      const bodyText = document.body.innerText || '';
      for (const t of spec.requires) if (!bodyText.includes(t)) out.push(`required text not shown yet: "${t.slice(0, 60)}"`);
      // A control is usable when some element matching it is shown (a page can carry a hidden copy for another layout).
      const shown = (el) => {
        const box = el.getBoundingClientRect();
        const style = getComputedStyle(el);
        return box.width > 0 && box.height > 0 && style.visibility !== 'hidden' && style.display !== 'none';
      };
      for (const sel of spec.controls) {
        const matches = [...document.querySelectorAll(sel)];
        if (matches.length === 0) { out.push(`control missing: ${sel}`); continue; }
        const usable = matches.filter((el) => shown(el) && !(el.tagName === 'BUTTON' && el.disabled));
        if (usable.length === 0) out.push(`control not visible or disabled: ${sel}`);
      }
      return out;
    }, { controls: route.controls ?? [], requires: route.requires ?? [] });
    if (problems.length === 0) break;
    await new Promise((r) => setTimeout(r, 250));
  } while (Date.now() < deadline);
  return problems;
}

/** Controls that a viewport actually shows: a route may name a separate list for mobile (controlsMobile). */
function forViewport(spec, viewport) {
  if (!spec || viewport !== 'mobile' || !Array.isArray(spec.controlsMobile)) return spec;
  return { ...spec, controls: spec.controlsMobile };
}

async function openRoute(page, route, app, viewport) {
  currentRoute = `${app} ${viewport} ${route.path}`;
  await page.setViewport(VIEWPORTS[viewport]);
  // The MFA setup state exists only on the page the password step leaves open: revisiting it is not the same state
  // (the original answers a revisit with /login), so that page is captured as it is.
  if (route.auth === 'mfa-setup') {
    return { notes: [], unready: await readiness(page, route) };
  }
  const pending = trackPending(page);
  await instrumentTouches(page);
  const began = Date.now();
  await page.goto(targetFor(route, app), { waitUntil: 'domcontentloaded', timeout: NAV_TIMEOUT_MS });
  await page.waitForFunction(() => document.readyState === 'complete', { timeout: NAV_TIMEOUT_MS });
  const idle = await page.waitForNetworkIdle({ idleTime: 500, timeout: NET_IDLE_TIMEOUT_MS }).then(() => true, () => false);
  // Only requests started by this navigation count; entries left from earlier routes are reported as stale.
  const open = [...pending.open.values()].filter((v) => v.since >= began);
  const notes = [];
  if (!idle) {
    const waiting = open.slice(0, 6).map((v) => `${v.label} (open ${Math.round((Date.now() - v.since) / 1000)}s)`).join(' ; ') || 'none started by this navigation';
    // An unresolved diagnostic, kept visible in the results. It does not decide readiness.
    notes.push(`UNRESOLVED diagnostic (not a readiness failure): ${app} ${viewport}: loaded at ${page.url()}; network still busy after ${NET_IDLE_TIMEOUT_MS / 1000}s: ${waiting}`);
  }
  return { notes, unready: await readiness(page, route), stalled: open };
}

/** Requests started on this page. Open ones name what a page is waiting for; finished ones keep their outcome. */
function trackPending(page) {
  if (!pendingByPage.has(page)) {
    const state = { open: new Map(), all: [] };
    pendingByPage.set(page, state);
    const entryOf = (req) => state.open.get(req);
    const finish = (req, result) => {
      const e = entryOf(req);
      if (!e) return;
      e.ended = Date.now();
      e.result = result;
      state.open.delete(req);
    };
    page.on('request', (req) => {
      const e = { label: `${req.method()} ${req.url().replace(/^https?:\/\/[^/]+/, '')}`, since: Date.now(), status: null, ended: null, result: null };
      state.open.set(req, e);
      state.all.push(e);
    });
    page.on('response', (res) => { const e = entryOf(res.request()); if (e) e.status = res.status(); });
    page.on('requestfinished', (req) => finish(req, 'finished'));
    page.on('requestfailed', (req) => finish(req, `failed (${req.failure()?.errorText ?? 'unknown error'})`));
  }
  return pendingByPage.get(page);
}

/**
 * Session touches, as the page itself saw them. An init script wraps fetch for POST .../session/touch, sends a
 * unique X-Request-Id, and reports each stage: dispatch, response headers, body read, JSON parse, and the echoed id.
 * Each report is keyed by that id, so the server log can be matched exactly (no timing guesses).
 */
const TOUCHES = new Map();
const UNWRAPPED = [];
let currentRoute = 'none';
const TOUCH_INIT = `(() => {
  if (window.__fmbTouchWrapped || typeof window.fetch !== 'function') return;
  window.__fmbTouchWrapped = true;
  const native = window.fetch;
  let n = 0;
  const report = (rec) => { try { if (window.__fmbTouchReport) window.__fmbTouchReport(Object.assign({}, rec)); } catch (e) {} };
  window.fetch = function (input, init) {
    let path = '';
    try { path = new URL(typeof input === 'string' ? input : input.url, location.href).pathname; } catch (e) {}
    if (!/\\/session\\/touch$/.test(path)) return native.apply(this, arguments);
    const rid = 'bt-' + Date.now().toString(36) + '-' + (++n) + '-' + Math.random().toString(36).slice(2, 8);
    const headers = new Headers((init && init.headers) || (input && input.headers) || undefined);
    headers.set('X-Request-Id', rid);
    const rec = { rid, dispatchMs: Date.now(), headersMs: null, status: null, echoRid: null, bodyMs: null, bytes: null, jsonOk: null, bodyOk: null, error: null };
    report(rec);
    return native.call(this, input, Object.assign({}, init || {}, { headers: headers })).then(function (res) {
      rec.headersMs = Date.now(); rec.status = res.status; rec.echoRid = res.headers.get('X-Request-Id');
      report(rec);
      return res.clone().text().then(function (txt) {
        rec.bodyMs = Date.now(); rec.bytes = txt.length;
        try { const j = JSON.parse(txt); rec.jsonOk = true; rec.bodyOk = j.ok === true; } catch (e) { rec.jsonOk = false; }
        report(rec);
        return res;
      }, function (e) { rec.error = 'body: ' + (e && e.name); report(rec); return res; });
    }, function (e) { rec.error = 'fetch: ' + (e && e.name); report(rec); throw e; });
  };
})();`;
const touchInstrumented = new WeakSet();
async function instrumentTouches(page) {
  if (!touchInstrumented.has(page)) {
    touchInstrumented.add(page);
    // A touch the page sent without the wrapper's X-Request-Id (no id, so the server cannot match it to a report).
    page.on('request', (req) => {
      if (!/\/session\/touch$/.test(new URL(req.url()).pathname)) return;
      if (req.headers()['x-request-id']) return;
      UNWRAPPED.push({ rid: null, unwrapped: true, route: currentRoute, dispatchMs: Date.now(), error: null, status: null });
    });
    await page.exposeFunction('__fmbTouchReport', (rec) => {
      const prev = TOUCHES.get(rec.rid) || { route: currentRoute };
      TOUCHES.set(rec.rid, { ...prev, ...rec });
    });
    await page.evaluateOnNewDocument(TOUCH_INIT);
  }
  // The current document (a signed-in page reused across routes) gets the wrapper now; later documents get it from the init script.
  await page.evaluate(TOUCH_INIT).catch(() => {});
}

/** Outcome of each request that stalled, read after the screenshot: finished or failed (with status), or still open. */
function stallOutcomes(entries, app, viewport) {
  return entries.map((e) => {
    if (e.result) {
      return `STALL OUTCOME (diagnostic, not a readiness failure): ${app} ${viewport}: ${e.label} ${e.result}, HTTP ${e.status ?? 'none'}, ${Math.round((e.ended - e.since) / 1000)}s after it started`;
    }
    return `UNRESOLVED diagnostic (not a readiness failure): ${app} ${viewport}: ${e.label} still open ${Math.round((Date.now() - e.since) / 1000)}s after it started`;
  });
}
const pendingByPage = new WeakMap();
const NAV_TIMEOUT_MS = 30000;
const NET_IDLE_TIMEOUT_MS = 15000;
/** Time budget for the whole capture; routes not reached by then are reported as not captured (the job cannot run out). */
const DEADLINE = Date.now() + 30 * 60 * 1000;
const clock = () => new Date().toISOString().slice(11, 19);

/** Dispatches the events the apps count as activity, so a long capture does not idle a session out. */
async function keepAlive(page) {
  await page.evaluate(() => {
    for (const name of ['pointerdown', 'keydown', 'mousemove', 'scroll']) window.dispatchEvent(new Event(name));
  }).catch(() => {});
}

/** Facts read from the rendered page: the functional checks run here, on the page the user sees. */
async function inspect(page, route, app) {
  const errors = [];
  const reached = reachedLocation(page.url(), app);
  const expected = expectedLocation(route, app);
  if (reached.path !== expected.path || reached.search !== expected.search) {
    errors.push(`wrong page: asked for ${expected.path}${expected.search}, the app is on ${reached.path}${reached.search}`);
  }
  const facts = await page.evaluate((spec) => {
    const body = document.body;
    const bodyText = body.innerText || '';
    const has = (sel) => document.querySelector(sel) !== null;
    const missingControls = spec.controls.filter((sel) => !has(sel));
    const pressed = [...document.querySelectorAll('button[aria-pressed="true"]')].map((b) => b.textContent.trim());
    const notFound = spec.requires.filter((t) => !bodyText.includes(t));
    const forbiddenFound = spec.forbidden.filter((t) => bodyText.includes(t));
    const limitationsMissing = spec.limitations.filter((t) => !bodyText.includes(t));
    // Leaf text per element (not per text node), so an interpolated sentence stays whole.
    const BLOCK = new Set(['DIV','P','SECTION','UL','OL','LI','TABLE','THEAD','TBODY','TR','FORM','HEADER','NAV','MAIN','FOOTER','ASIDE','H1','H2','H3','H4','H5','H6','DETAILS','SUMMARY']);
    const lines = [];
    for (const el of body.querySelectorAll('*')) {
      if (el.closest('script,style,noscript')) continue;
      if ((spec.skip ?? []).some((sel) => el.matches(sel) || el.closest(sel))) continue;
      // checkVisibility looks at ancestors too: children of a display:none panel are not visible text.
      if (typeof el.checkVisibility === 'function' ? !el.checkVisibility() : getComputedStyle(el).display === 'none') continue;
      if ([...el.children].some((c) => BLOCK.has(c.tagName) && c.textContent.trim())) continue;
      const t = el.textContent.replace(/\s+/g, ' ').trim();
      if (t && t.length < 400) lines.push(t);
    }
    const vw = window.innerWidth;
    const overflow = [];
    for (const el of body.querySelectorAll('*')) {
      const r = el.getBoundingClientRect();
      if (r.width > 0 && r.right > vw + 0.5) overflow.push(`${el.tagName.toLowerCase()} right=${Math.round(r.right)}`);
      if (overflow.length >= 5) break;
    }
    const boxes = [];
    for (const el of body.querySelectorAll('*')) {
      if (el.closest('script,style,noscript')) continue;
      if (typeof el.checkVisibility === 'function' ? !el.checkVisibility() : getComputedStyle(el).display === 'none') continue;
      if ([...el.children].some((c) => BLOCK.has(c.tagName) && c.textContent.trim())) continue;
      const t = el.textContent.replace(/\s+/g, ' ').trim();
      if (!t) continue;
      const r = el.getBoundingClientRect();
      if (r.width < 1 || r.height < 1) continue;
      boxes.push({ t: t.slice(0, 60), x: Math.round(r.left), y: Math.round(r.top + window.scrollY), w: Math.round(r.width), h: Math.round(r.height) });
      if (boxes.length >= 600) break;
    }
    return {
      boxes,
      title: document.title,
      bodyTextLength: bodyText.length,
      missingControls,
      notFound,
      forbiddenFound,
      limitationsMissing,
      pressed,
      lines,
      overflow,
      scrollWidth: document.documentElement.scrollWidth,
      scrollHeight: document.documentElement.scrollHeight,
    };
  }, { controls: route.controls ?? [], requires: route.requires ?? [], skip: route.skip ?? [], forbidden: SPEC.forbidden, limitations: app === 'php' ? (route.limitations ?? []) : [] });

  if (facts.title !== route.title) errors.push(`title is "${facts.title}", expected "${route.title}"`);
  if (facts.bodyTextLength < 150) errors.push(`page is nearly empty (${facts.bodyTextLength} characters of text)`);
  for (const sel of facts.missingControls) errors.push(`missing control: ${sel}`);
  for (const t of facts.notFound) errors.push(`missing seeded text: "${t}"`);
  for (const t of facts.forbiddenFound) errors.push(`forbidden text shown: "${t}"`);
  // Functional limitations (honest notes about external operations the port does not run) are checked on the PHP page only.
  for (const t of facts.limitationsMissing) errors.push(`limitation note missing: "${t}"`);
  if (route.activeTab !== undefined) {
    if (facts.pressed.length !== 1 || facts.pressed[0] !== route.activeTab) {
      errors.push(`active tab is ${JSON.stringify(facts.pressed)}, expected "${route.activeTab}"`);
    }
  }
  return { errors, facts };
}

async function screenshot(page, file, mask = []) {
  const maskCss = mask.length ? `${mask.join(',')}{visibility:hidden!important}` : '';
  await page.addStyleTag({ content: FREEZE_CSS + maskCss });
  await new Promise((r) => setTimeout(r, 150));
  const buffer = await page.screenshot({ path: file, fullPage: true, type: 'png' });
  return PNG.sync.read(Buffer.from(buffer));
}

function padTo(png, width, height) {
  if (png.width === width && png.height === height) return png.data;
  const out = Buffer.alloc(width * height * 4, 255);
  for (let y = 0; y < png.height; y++) png.data.copy(out, y * width * 4, y * png.width * 4, (y + 1) * png.width * 4);
  return out;
}

function escapeAnnotation(text) {
  return text.replace(/%/g, '%25').replace(/\r/g, '%0D').replace(/\n/g, '%0A');
}

// ---- run --------------------------------------------------------------------------------------------
const browser = await puppeteer.launch({
  executablePath: process.env.CHROME_PATH,
  headless: true,
  args: ['--no-sandbox', '--disable-dev-shm-usage', '--font-render-hinting=none'],
});
fs.mkdirSync(OUT, { recursive: true });
const results = [];
let failed = false;
const sessions = {};
const contexts = [];

try {
  const routes = SPEC.routes.filter((r) => !ONLY || ONLY.has(r.path));
  // Order matters: the MFA setup state needs a customer who is not yet enrolled, and MFA verify needs one who is.
  // The original expires a pending authenticator set-up after 15 minutes (src/lib/actions.ts). The set-up pages are
  // therefore captured first, straight after their sign-in, so both viewports fall inside that window.
  const ordered = [...routes].sort((x, y) => (x.auth === 'mfa-setup' ? 0 : 1) - (y.auth === 'mfa-setup' ? 0 : 1));
  const captureSpec = async (spec) => {
    // Routes whose path carries a record id (account, receipt, statement) use the id each app really has.
    const route = spec.discover ? await discover(spec, sessions) : spec;
    for (const viewport of Object.keys(VIEWPORTS)) {
      const slug = `${route.path.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'home'}${route.path.includes('?') ? '' : ''}-${viewport}`;
      const row = { route: route.path, auth: route.auth, title: route.title, viewport, slug, errors: [], notes: [] };
      results.push(row);
      const shots = {};
      const facts = {};
      const qrByApp = {};
      if (Date.now() > DEADLINE) {
        row.errors.push('not captured: the capture time budget ran out before this route');
        row.passed = false;
        failed = true;
        console.log(`[${clock()}] SKIPPED ${route.path} ${viewport}: time budget`);
        continue;
      }
      console.log(`[${clock()}] start ${route.path} ${viewport}`);
      for (const app of Object.keys(APPS)) {
        let page = null;
        let ctx = null;
        const appRouteSpec = forViewport(effectiveRoute(route, app), viewport);
        if (!appRouteSpec) {
          row.errors.push(`${app}: no link matching ${route.discover.selector} on ${route.discover.from}`);
          continue;
        }
        try {
          if (route.auth === 'none') {
            ctx = await browser.createBrowserContext();
            contexts.push(ctx);
            page = await ctx.newPage();
            await page.setBypassCSP(true);
          } else {
            page = sessions[route.auth]?.[app];
            if (!page) { row.errors.push(`${app}: no ${route.auth} session (sign-in failed)`); continue; }
          }
          await keepAlive(page);
          const began = Date.now();
          const opened = await openRoute(page, appRouteSpec, app, viewport);
          row.notes.push(...(await applyApprovedEdits(page, appRouteSpec.path, app)).map((x) => `approved difference on ${app}: ${x}`));
          row.notes.push(...opened.notes);
          row.errors.push(...opened.unready.map((u) => `${app}: not ready before capture: ${u}`));
          console.log(`[${clock()}]   ${app} ${route.path} ${viewport} loaded in ${Date.now() - began} ms`);
          const found = await inspect(page, appRouteSpec, app);
          row.errors.push(...found.errors.map((e) => `${app}: ${e}`));
          if (appRouteSpec.qrCheck) {
            try {
              qrByApp[app] = await qrParams(page, `${app} ${route.path} ${viewport}`, { fresh: app === 'php' });
            } catch (error) {
              row.errors.push(`${app}: QR check: ${String(error.message ?? error).slice(0, 500)}`);
            }
          }
          facts[app] = found.facts;
          shots[app] = await screenshot(page, path.join(OUT, `${slug}.${app}.png`), appRouteSpec.mask);
          row.notes.push(...stallOutcomes(opened.stalled ?? [], app, viewport));
          if (app === 'php' && viewport === 'mobile' && found.facts.scrollWidth > VIEWPORTS.mobile.width) {
            row.errors.push(`php: scrolls sideways on mobile (document ${found.facts.scrollWidth}px wide)`);
          }
        } catch (error) {
          console.log(`[${clock()}]   ${app} ${route.path} ${viewport} FAILED: ${String(error.message ?? error).slice(0, 300)}`);
          row.errors.push(`${app}: capture failed: ${String(error.message ?? error).slice(0, 300)}`);
        } finally {
          if (ctx) await ctx.close().catch(() => {});
        }
      }

      if (qrByApp.original && qrByApp.php) {
        const pick = (q) => ({ label: q.label, issuer: q.issuer, algorithm: q.algorithm, digits: q.digits, period: q.period });
        if (JSON.stringify(pick(qrByApp.original)) !== JSON.stringify(pick(qrByApp.php))) {
          row.errors.push(`QR provisioning parameters differ: original ${JSON.stringify(pick(qrByApp.original))} | php ${JSON.stringify(pick(qrByApp.php))}`);
        }
      }
      if (shots.original && shots.php) {
        const a = shots.original, b = shots.php;
        const width = Math.max(a.width, b.width), height = Math.max(a.height, b.height);
        const diff = new PNG({ width, height });
        const mismatch = pixelmatch(padTo(a, width, height), padTo(b, width, height), diff.data, width, height, { threshold: 0.1 });
        fs.writeFileSync(path.join(OUT, `${slug}.diff.png`), PNG.sync.write(diff));
        const pct = (mismatch / (width * height)) * 100;
        // Localize differences: count differing pixels in 40px bands, then name the text boxes in the worst bands.
        const BAND = 40;
        const bands = new Map();
        let firstY = -1;
        for (let y = 0; y < height; y++) for (let x = 0; x < width; x++) {
          const i = (y * width + x) * 4;
          if (diff.data[i] === 255 && diff.data[i + 1] === 0 && diff.data[i + 2] === 0) {
            if (firstY < 0) firstY = y;
            const k = Math.floor(y / BAND) * BAND;
            const b = bands.get(k) ?? { count: 0, minX: x, maxX: x };
            b.count++; b.minX = Math.min(b.minX, x); b.maxX = Math.max(b.maxX, x);
            bands.set(k, b);
          }
        }
        row.hotBands = [...bands.entries()].sort((p, q) => q[1].count - p[1].count).slice(0, 4)
          .map(([y, b]) => ({ y, height: BAND, x: b.minX, width: b.maxX - b.minX + 1, pixels: b.count }));
        const near = (list, band) => list.filter((e) => e.y < band.y + band.height + 4 && e.y + e.h > band.y - 4).slice(0, 6).map((e) => `"${e.t}" @${e.x},${e.y} ${e.w}x${e.h}`);
        row.hotBandText = row.hotBands.map((hb) => ({ ...hb, original: near(facts.original?.boxes ?? [], hb), php: near(facts.php?.boxes ?? [], hb) }));
        row.differentPercent = Number(pct.toFixed(3));
        row.size = { original: `${a.width}x${a.height}`, php: `${b.width}x${b.height}` };
        if (pct > FAIL_ABOVE) {
          row.errors.push(`screenshots differ by ${pct.toFixed(3)}% of pixels (limit ${FAIL_ABOVE}%)`);
          // Where the page first diverges, and the page heights: a vertical shift starts at the first differing row.
          const near0 = (list) => list.filter((e) => e.y < firstY + 60 && e.y + e.h > firstY - 20).slice(0, 4).map((e) => `"${e.t}" @${e.x},${e.y} ${e.w}x${e.h}`);
          row.errors.push(`  first differing row y=${firstY}; page height original ${a.height}px, php ${b.height}px; original near ${near0(facts.original?.boxes ?? []).join(' ; ') || 'nothing'} || php near ${near0(facts.php?.boxes ?? []).join(' ; ') || 'nothing'}`);
          for (const hb of row.hotBandText) {
            row.errors.push(`  band y=${hb.y}-${hb.y + hb.height} x=${hb.x}-${hb.x + hb.width} (${hb.pixels}px): original near ${hb.original.join(' ; ') || 'nothing'} || php near ${hb.php.join(' ; ') || 'nothing'}`);
          }
        }
        if (a.width !== b.width) row.errors.push(`screenshot widths differ (${a.width} vs ${b.width})`);

        // Content: normalized visible text must match both ways, except documented exceptions.
        const keys = (lines) => new Map(lines.map((t) => [normalize(t), t]));
        const ka = keys(facts.original.lines), kb = keys(facts.php.lines);
        const allow = new Set((route.contentAllow ?? []).map(normalize));
        const onlyOriginal = [...ka].filter(([k]) => !kb.has(k) && !allow.has(k)).map(([, t]) => t);
        const onlyPhp = [...kb].filter(([k]) => !ka.has(k) && !allow.has(k)).map(([, t]) => t);
        row.content = { onlyOriginal, onlyPhp };
        if (onlyOriginal.length) row.errors.push(`text only in the original: ${onlyOriginal.slice(0, 25).map((t) => `"${t}"`).join(' | ')}`);
        if (onlyPhp.length) row.errors.push(`text only in PHP: ${onlyPhp.slice(0, 25).map((t) => `"${t}"`).join(' | ')}`);
        row.facts = facts;
      }

      row.passed = row.errors.length === 0;
      if (!row.passed) failed = true;
      // Full visible text for chosen routes, so the content can be read in the job output.
      if (DUMP.has(route.path) && facts.original && facts.php && process.env.PARITY_DUMP_TEXT === '1') {
        for (const app of Object.keys(APPS)) {
          const text = facts[app].lines.join(' | ').slice(0, 4000);
        }
      }
      // GitHub keeps only 10 error and 10 warning annotations per step, so every route result is a notice
      // (prefixed PASS or FAIL) and the job fails through the exit code and one summary error below.
      const message = row.passed
        ? `PASS passed (${row.differentPercent ?? 'n/a'}% pixels differ)`
        : `FAIL ${row.errors.join('\n')}`;
    }
  };
  const ROLE_ORDER = ['mfa-setup', 'customer', 'admin', 'mfa-verify'];
  const roles = [...new Set(routes.map((r) => r.auth).filter((a) => a !== 'none'))]
    .sort((a, b) => ROLE_ORDER.indexOf(a) - ROLE_ORDER.indexOf(b));
  for (const role of roles) {
    sessions[role] = {};
    for (const app of Object.keys(APPS)) {
      try {
        const creds = role.startsWith('mfa-') ? CREDS.customer : CREDS[role];
        const s = role.startsWith('mfa-')
          ? await signInToMfa(browser, APPS[app], creds, `${app} ${role}`, role === 'mfa-setup' ? '/mfa/setup' : '/mfa/verify')
          : await signIn(browser, APPS[app], CREDS[role], `${app} ${role}`);
        sessions[role][app] = s.page;
        contexts.push(s.context);
        if (s.enrolment) {
          ENROLMENTS.push({ role, app, ...s.enrolment });
          if (s.enrolment.via !== 'qr') {
            failed = true;
            console.log(`::error title=parity enrolment ${role} ${app}::the sign-in used the displayed key, not the decoded QR secret: ${escapeAnnotation(s.enrolment.qrError ?? '')}`);
          }
        }
      } catch (error) {
        failed = true;
        console.log(`::error title=parity sign-in ${role} ${app}::${escapeAnnotation(String(error.message ?? error).slice(0, 400))}`);
      }
    }
    // Each role's pages are captured straight after its own sign-in. A set-up role must be captured before any later
    // sign-in of the same account (auth_challenges is per user), and no session may sit idle for the other roles'
    // captures: the server ends a session after 10 idle minutes.
    for (const spec of ordered) if (spec.auth === role) await captureSpec(spec);
  }

  for (const spec of ordered) {
    if (spec.auth === 'none') await captureSpec(spec);
  }
} finally {
  for (const c of contexts) await c.close().catch(() => {});
  await browser.close();
  writeReport(results);
}

function writeReport(rows) {
  const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const cards = rows.map((r) => {
    const status = r.passed ? '<b style="color:#060">PASSED</b>' : '<b style="color:#b00">FAILED</b>';
    const errs = r.errors.length ? `<ul>${r.errors.map((e) => `<li>${esc(e)}</li>`).join('')}</ul>` : '';
    const img = (name, label) => `<figure><figcaption>${label}</figcaption><a href="${esc(r.slug + name)}"><img loading="lazy" src="${esc(r.slug + name)}"></a></figure>`;
    return `<section><h2>${esc(r.route)} <small>${r.viewport} · ${r.auth}</small> ${status}</h2>
      <p>Title: ${esc(r.title)} · pixels differing: ${r.differentPercent ?? 'n/a'}% · sizes: ${esc(JSON.stringify(r.size ?? {}))}</p>${errs}
      <div class="row">${img('.original.png', 'Original (reference)')}${img('.php.png', 'PHP (corrected)')}${img('.diff.png', 'Difference')}</div></section>`;
  }).join('\n');
  const passed = rows.filter((r) => r.passed).length;
  fs.writeFileSync(path.join(OUT, 'report.html'), `<!doctype html><meta charset="utf-8"><title>FMB parity report</title>
<style>body{font-family:system-ui,sans-serif;margin:24px;color:#111}section{border-top:1px solid #ccc;padding:12px 0}.row{display:flex;gap:12px;align-items:flex-start;overflow-x:auto}figure{margin:0;flex:0 0 auto;max-width:48%}figure img{max-width:100%;border:1px solid #ddd}figcaption{font-size:12px;color:#555;margin-bottom:4px}small{color:#666;font-weight:400}</style>
<h1>FMB parity report</h1><p>${passed} of ${rows.length} route and viewport checks passed. Left: original. Middle: PHP. Right: differing pixels in red.</p>${cards}`);
}

// One machine-readable file is the source for every total, route list and failure in the summary.
// Two notice formats come from the same object, so they cannot disagree:
//   PARITY-CHECKS i/n: one plain line per check (readable straight from the job log)
//   PARITY-JSON i/n:   the full results file, gzip + base64, split into indexed pieces
const zlib = await import('node:zlib');
const checks = results.map((r) => ({
  route: r.route,
  viewport: r.viewport,
  auth: r.auth,
  passed: r.passed === true,
  differentPercent: r.differentPercent ?? null,
  screenshots: { original: `${r.slug}.original.png`, php: `${r.slug}.php.png`, diff: `${r.slug}.diff.png` },
  errors: r.errors.map((e) => e.slice(0, 300)).slice(0, 6),
  notes: r.notes.map((n) => n.slice(0, 300)).slice(0, 6),
}));
const contractRoutes = SPEC.routes.map((r) => r.path);
const doc = {
  schema: 'fmb-parity-results/1',
  commit: process.env.PARITY_HEAD_SHA || process.env.GITHUB_SHA || null,
  run: process.env.GITHUB_RUN_ID ?? null,
  contract: { routes: contractRoutes, expectedChecks: contractRoutes.length * Object.keys(VIEWPORTS).length },
  summary: {
    checks: checks.length,
    routes: new Set(checks.map((c) => c.route)).size,
    passed: checks.filter((c) => c.passed).length,
    failed: checks.filter((c) => !c.passed).length,
    failing: checks.filter((c) => !c.passed).map((c) => `${c.route} ${c.viewport}`),
  },
  enrolments: ENROLMENTS,
  qr: QR_LOG,
  checks,
};
fs.writeFileSync(path.join(OUT, 'parity-results.json'), JSON.stringify(doc, null, 2));
// Browser-side session touches (URLs are paths only; no cookies, tokens or CSRF values are recorded).
fs.writeFileSync(path.join(OUT, 'touch-browser.json'), JSON.stringify([...TOUCHES.values(), ...UNWRAPPED], null, 1));

const LIMIT = 3500; // GitHub cuts one annotation message at 4096 characters
// GitHub's annotation API keeps only the text before the first newline, so checks are joined by ' || ' on one line.
const SEP = ' || ';
const packed = (prefix, pieces) => {
  const out = [];
  let cur = '';
  for (const piece of pieces) {
    if (cur && (cur + SEP + piece).length > LIMIT) { out.push(cur); cur = piece; } else { cur = cur ? cur + SEP + piece : piece; }
  }
  if (cur) out.push(cur);
  return out.map((body, i) => `${prefix} ${i + 1}/${out.length}: ${body}`);
};
const checkLines = checks.map((c) => {
  const pct = c.differentPercent === null ? '-' : `${c.differentPercent}%`;
  const forbidden = c.errors.filter((e) => e.startsWith('forbidden text')).map((e) => e.replace(/^forbidden text: /, '')).join('; ');
  return `${c.route} | ${c.viewport} | ${c.passed ? 'PASS' : 'FAIL'} | ${pct}${forbidden ? ' | forbidden: ' + forbidden : ''}`;
});
const jsonB64 = zlib.gzipSync(Buffer.from(JSON.stringify(doc))).toString('base64');
const jsonPieces = [];
for (let i = 0; i < jsonB64.length; i += LIMIT) jsonPieces.push(jsonB64.slice(i, i + LIMIT));
const noticeLines = [...packed('PARITY-CHECKS', checkLines), ...jsonPieces.map((p, i) => `PARITY-JSON ${i + 1}/${jsonPieces.length}: ${p}`)];
if (noticeLines.length > 9) throw new Error(`parity output needs ${noticeLines.length} notices; the step keeps about 10`);
for (const line of noticeLines) console.log(`::notice title=parity results::${escapeAnnotation(line)}`);
console.log(`::error title=parity summary::${doc.summary.failed} of ${doc.summary.checks} checks failed across ${doc.summary.routes} routes`);
if (failed) process.exitCode = 1;
