/**
 * Visual parity check: the original Next.js app against the PHP app, page by page, at matching
 * viewports. Full-page screenshots are compared pixel by pixel. Results go to stdout as GitHub
 * annotations and to parity-out/results.json. CI-only; nothing here ships with the release.
 *
 * Env:
 *   ORIGINAL_URL  base URL of the original app (no trailing slash)
 *   PHP_URL       base URL of the PHP app (no trailing slash)
 *   PARITY_PAGES  comma-separated paths, e.g. /login,/signup
 *   CHROME_PATH   Chrome executable
 *   PARITY_OUT    output folder (default parity-out)
 *   PARITY_FAIL_ABOVE  fail when a page differs by more than this percentage (default: report only)
 */
import puppeteer from 'puppeteer-core';
import { PNG } from 'pngjs';
import pixelmatch from 'pixelmatch';
import fs from 'node:fs';
import path from 'node:path';

const ORIGINAL = required('ORIGINAL_URL');
const PHP = required('PHP_URL');
const PAGES = (process.env.PARITY_PAGES ?? '/login,/signup').split(',').map((p) => p.trim()).filter(Boolean);
const OUT = process.env.PARITY_OUT ?? 'parity-out';
const FAIL_ABOVE = Number(process.env.PARITY_FAIL_ABOVE ?? 'Infinity');
const VIEWPORTS = {
  desktop: { width: 1440, height: 900, deviceScaleFactor: 1, isMobile: false },
  mobile: { width: 390, height: 844, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
};

function required(name) {
  const value = process.env[name];
  if (!value) throw new Error(`${name} is required`);
  return value.replace(/\/$/, '');
}

// Same freeze for both apps so only real layout differences remain.
const FREEZE_CSS = `*,*::before,*::after{transition:none!important;animation:none!important;caret-color:transparent!important}`;

async function capture(browser, url, viewport, file) {
  const page = await browser.newPage();
  try {
    // The freeze stylesheet below is test-only; bypass the app CSP for it. App rendering is unchanged.
    await page.setBypassCSP(true);
    await page.setViewport(VIEWPORTS[viewport]);
    await page.goto(url, { waitUntil: 'networkidle0', timeout: 60000 });
    await page.addStyleTag({ content: FREEZE_CSS });
    await page.evaluate(() => document.fonts.ready);
    await new Promise((r) => setTimeout(r, 300));
    const buffer = await page.screenshot({ path: file, fullPage: true, type: 'png' });
    return PNG.sync.read(Buffer.from(buffer));
  } finally {
    await page.close();
  }
}

function padTo(png, width, height) {
  if (png.width === width && png.height === height) return png.data;
  const out = Buffer.alloc(width * height * 4, 255);
  for (let y = 0; y < png.height; y++) {
    png.data.copy(out, y * width * 4, y * png.width * 4, (y + 1) * png.width * 4);
  }
  return out;
}


// Layout and wording facts read from the rendered page. Used to explain pixel differences.
async function facts(browser, url, viewport) {
  const page = await browser.newPage();
  try {
    await page.setViewport(VIEWPORTS[viewport]);
    await page.setBypassCSP(true);
    await page.goto(url, { waitUntil: 'networkidle0', timeout: 60000 });
    await page.evaluate(() => document.fonts.ready);
    return await page.evaluate(() => {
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
  } finally {
    await page.close();
  }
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

const executablePath = process.env.CHROME_PATH;
const browser = await puppeteer.launch({
  executablePath,
  headless: true,
  args: ['--no-sandbox', '--disable-dev-shm-usage', '--font-render-hinting=none'],
});

fs.mkdirSync(OUT, { recursive: true });
const results = [];
let failed = false;

try {
  for (const pagePath of PAGES) {
    for (const viewport of Object.keys(VIEWPORTS)) {
      const slug = `${pagePath.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'home'}-${viewport}`;
      const origFile = path.join(OUT, `${slug}.original.png`);
      const phpFile = path.join(OUT, `${slug}.php.png`);
      const diffFile = path.join(OUT, `${slug}.diff.png`);
      const row = { page: pagePath, viewport, slug };
      try {
        const a = await capture(browser, `${ORIGINAL}${pagePath}`, viewport, origFile);
        const b = await capture(browser, `${PHP}${pagePath}`, viewport, phpFile);
        const width = Math.max(a.width, b.width);
        const height = Math.max(a.height, b.height);
        const diff = new PNG({ width, height });
        const mismatch = pixelmatch(padTo(a, width, height), padTo(b, width, height), diff.data, width, height, { threshold: 0.1 });
        fs.writeFileSync(diffFile, PNG.sync.write(diff));
        const pct = (mismatch / (width * height)) * 100;
        Object.assign(row, {
          originalSize: `${a.width}x${a.height}`,
          phpSize: `${b.width}x${b.height}`,
          differentPixels: mismatch,
          differentPercent: Number(pct.toFixed(3)),
        });
        const fo = await facts(browser, `${ORIGINAL}${pagePath}`, viewport);
        const fp = await facts(browser, `${PHP}${pagePath}`, viewport);
        const words = diffLines(fo.lines, fp.lines);
        row.facts = { original: { scrollWidth: fo.scrollWidth, scrollHeight: fo.scrollHeight, landmarks: fo.landmarks, overflow: fo.overflow }, php: { scrollWidth: fp.scrollWidth, scrollHeight: fp.scrollHeight, landmarks: fp.landmarks, overflow: fp.overflow }, onlyOriginal: words.onlyOriginal, onlyPhp: words.onlyPhp };
        const sizeNote = a.width !== b.width || a.height !== b.height ? ` size differs (original ${a.width}x${a.height}, php ${b.width}x${b.height})` : '';
        const level = pct > FAIL_ABOVE ? 'error' : 'notice';
        if (pct > FAIL_ABOVE) failed = true;

        const report = [`${pct.toFixed(3)}% of pixels differ.${sizeNote}`,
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
        console.log(`::${level} title=parity ${pagePath} ${viewport}::${escapeAnnotation(report.join('\n'))}`);
      } catch (error) {
        row.error = String(error && error.message ? error.message : error).slice(0, 300);
        failed = true;
        console.log(`::error title=parity ${pagePath} ${viewport}::capture failed: ${row.error}`);
      }
      results.push(row);
    }
  }
} finally {
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
}

if (failed) process.exitCode = 1;
