/**
 * QR helpers for the parity check: two independent decoders (jsQR, and ZXing compiled to WebAssembly), the module grid
 * of a chillerlan-style SVG, and a structural check of the grid (format and version information, per ISO/IEC 18004).
 * None of these functions prints or returns a secret except through the caller's own decoded value.
 */
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import jsQR from 'jsqr';
import { readBarcodes, setZXingModuleOverrides } from 'zxing-wasm/reader';

const ZXING_WASM = fileURLToPath(new URL('node_modules/zxing-wasm/dist/reader/zxing_reader.wasm', import.meta.url));
setZXingModuleOverrides({ wasmBinary: fs.readFileSync(ZXING_WASM) });

/** The dark modules of a chillerlan-style SVG: one path per colour; the dark paths carry the class token "dark". */
export function svgMatrix(svg) {
  const vb = /viewBox="0 0 (\d+) (\d+)"/.exec(svg);
  if (!vb || vb[1] !== vb[2]) return null;
  const n = Number(vb[1]);
  const dark = new Uint8Array(n * n);
  const pathRe = /<path class="([^"]*)"[^>]*? d="([^"]*)"/g;
  let p;
  while ((p = pathRe.exec(svg))) {
    if (!p[1].split(/\s+/).includes('dark')) continue;
    const modRe = /M(-?\d+) (-?\d+) h1 v1 h-1Z/g;
    let m;
    while ((m = modRe.exec(p[2]))) dark[Number(m[2]) * n + Number(m[1])] = 1;
  }
  return { n, dark };
}

/** The module grid drawn as an RGBA image with a 4-module quiet zone, independent of any browser rasterisation. */
export function matrixRgba(m, scale = 8, quiet = 4) {
  const side = (m.n + 2 * quiet) * scale;
  const data = Buffer.alloc(side * side * 4, 255);
  for (let y = 0; y < m.n; y++) for (let x = 0; x < m.n; x++) {
    if (!m.dark[y * m.n + x]) continue;
    for (let dy = 0; dy < scale; dy++) for (let dx = 0; dx < scale; dx++) {
      const px = (((y + quiet) * scale + dy) * side + (x + quiet) * scale + dx) * 4;
      data[px] = 0; data[px + 1] = 0; data[px + 2] = 0;
    }
  }
  return { data, width: side, height: side };
}

/** Shape of a provisioning URI without the secret: everything except the secret value is reported. */
export function uriShape(text, shownSecret) {
  try {
    const u = new URL(text);
    const secret = u.searchParams.get('secret') ?? '';
    return {
      scheme: u.protocol, host: u.host, labelLength: u.pathname.length, issuer: u.searchParams.get('issuer'),
      algorithm: u.searchParams.get('algorithm'), digits: u.searchParams.get('digits'), period: u.searchParams.get('period'),
      secretLength: secret.length, secretIsBase32: /^[A-Z2-7]+=*$/.test(secret), secretMatchesDisplayed: secret !== '' && secret === shownSecret,
    };
  } catch {
    return { parseError: true };
  }
}

export function decodeDataUrl(url) {
  const comma = url.indexOf(',');
  const body = url.slice(comma + 1);
  return url.slice(0, comma).includes(';base64') ? Buffer.from(body, 'base64').toString('utf8') : decodeURIComponent(body);
}

/** Decodes RGBA pixels with one engine: "jsqr" or "zxing". Returns the text or null. */
export async function decodeWith(engine, rgba, width, height) {
  if (engine === 'jsqr') return jsQR(new Uint8ClampedArray(rgba), width, height)?.data ?? null;
  const found = await readBarcodes({ data: new Uint8ClampedArray(rgba), width, height }, { formats: ['QRCode'], tryHarder: true });
  return found.length ? found[0].text : null;
}

// ---- structure: format and version information --------------------------------------------------------------
const FORMAT_GEN = 0x537;   // BCH(15,5) generator for format information
const FORMAT_XOR = 0x5412;  // mask applied to format information
const VERSION_GEN = 0x1f25; // BCH(18,6) generator for version information
function bchFormat(data5) {
  let v = data5 << 10;
  for (let i = 14; i >= 10; i--) if (v & (1 << i)) v ^= FORMAT_GEN << (i - 10);
  return ((data5 << 10) | v) ^ FORMAT_XOR;
}
const VALID_FORMATS = new Map();
for (let ecc = 0; ecc < 4; ecc++) for (let mask = 0; mask < 8; mask++) VALID_FORMATS.set(bchFormat((ecc << 3) | mask), { ecc, mask });
function bchVersion(version) {
  let r = version << 12;
  for (let i = 17; i >= 12; i--) if (r & (1 << i)) r ^= VERSION_GEN << (i - 12);
  return (version << 12) | r;
}
/**
 * Reads the two format copies and the two version copies from the grid (symbol coordinates, the quiet zone removed)
 * and checks them against the BCH codes. The dark module at (8, size-8) is checked as well.
 */
export function qrStructure(m) {
  const dim = m.n - 2;
  const dark = (x, y) => m.dark[(y + 1) * m.n + (x + 1)] === 1;
  const bits = (cells) => cells.reduce((acc, [x, y]) => (acc << 1) | (dark(x, y) ? 1 : 0), 0);
  const copy1 = [];
  for (let i = 0; i <= 5; i++) copy1.push([i, 8]);
  copy1.push([7, 8], [8, 8], [8, 7]);
  for (let j = 5; j >= 0; j--) copy1.push([8, j]);
  const copy2 = [];
  for (let j = dim - 1; j >= dim - 7; j--) copy2.push([8, j]);
  for (let i = dim - 8; i < dim; i++) copy2.push([i, 8]);
  const f1 = bits(copy1), f2 = bits(copy2);
  const version = (dim - 17) / 4;
  let versionInfo = 'not required';
  if (Number.isInteger(version) && version >= 7) {
    const expected = bchVersion(version);
    const a = [], b = [];
    for (let j = 5; j >= 0; j--) for (let i = dim - 9; i >= dim - 11; i--) a.push([i, j]);
    for (let i = 5; i >= 0; i--) for (let j = dim - 9; j >= dim - 11; j--) b.push([i, j]);
    versionInfo = bits(a) === expected && bits(b) === expected;
  }
  return {
    dimension: dim,
    version: Number.isInteger(version) ? version : null,
    formatCopiesAgree: f1 === f2,
    formatValid: VALID_FORMATS.has(f1) && VALID_FORMATS.has(f2) ? VALID_FORMATS.get(f1) : false,
    versionInfoValid: versionInfo,
    darkModuleSet: dark(8, dim - 8),
  };
}
