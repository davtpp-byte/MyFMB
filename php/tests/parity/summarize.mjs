/**
 * Reconciliation for the visual parity run. Every number in the checklist comes from one machine-readable file
 * (schema fmb-parity-results/1, written by capture.mjs). This script does not count anything by hand.
 *
 *   node summarize.mjs --log <file>   Read a CI job's annotation text (from the check-run annotations API).
 *                                     Decodes the PARITY-JSON pieces, verifies them against the PARITY-CHECKS lines and
 *                                     the contract, then writes docs/parity-results.json and rebuilds the checklist.
 *   node summarize.mjs                Rebuild the checklist from docs/parity-results.json only. Fails on any mismatch.
 *
 * Paths resolve from this file's location, so the script works from any working directory.
 */
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '..', '..', '..');
const RESULTS = path.join(repo, 'docs', 'parity-results.json');
const DOC = path.join(repo, 'docs', 'php-feature-parity.md');
const CONTRACT = path.join(here, 'pages.json');
const START = '<!-- parity-table:start -->';
const END = '<!-- parity-table:end -->';
const VIEWPORTS = ['desktop', 'mobile'];

const fail = (message) => {
  throw new Error(message);
};

/** Totals recomputed from the checks; every stored total must agree with these. */
function totals(doc) {
  const checks = doc.checks;
  const routes = new Set(checks.map((c) => c.route));
  return {
    checks: checks.length,
    routes: routes.size,
    passed: checks.filter((c) => c.passed).length,
    failed: checks.filter((c) => !c.passed).length,
    failing: checks.filter((c) => !c.passed).map((c) => `${c.route} ${c.viewport}`),
    transferRoutes: [...routes].filter((r) => r.startsWith('/transfer')).length,
    transferChecks: checks.filter((c) => c.route.startsWith('/transfer')).length,
    transferPassed: checks.filter((c) => c.route.startsWith('/transfer') && c.passed).length,
  };
}

/** Every contract route must have both viewports, and nothing else may appear. */
function coverage(doc) {
  const contract = JSON.parse(fs.readFileSync(CONTRACT, 'utf8')).routes.map((r) => r.path);
  const expected = new Set(contract.flatMap((p) => VIEWPORTS.map((v) => `${p} ${v}`)));
  const seen = new Set(doc.checks.map((c) => `${c.route} ${c.viewport}`));
  const missing = [...expected].filter((k) => !seen.has(k));
  const extra = [...seen].filter((k) => !expected.has(k));
  if (missing.length || extra.length) {
    fail(`contract coverage mismatch: missing ${JSON.stringify(missing)}, unexpected ${JSON.stringify(extra)}`);
  }
  return { contractRoutes: contract.length, expectedChecks: expected.size };
}

function assertConsistent(doc) {
  const computed = totals(doc);
  const stored = doc.summary;
  const keys = ['checks', 'routes', 'passed', 'failed'];
  const mismatch = keys.filter((k) => stored[k] !== computed[k]);
  if (mismatch.length || JSON.stringify(stored.failing) !== JSON.stringify(computed.failing)) {
    fail(`stored summary disagrees with its checks: ${mismatch.join(', ') || 'failing list'}`);
  }
  const cov = coverage(doc);
  if (doc.contract && doc.contract.expectedChecks !== cov.expectedChecks) {
    fail(`results were produced for ${doc.contract.expectedChecks} expected checks, the contract has ${cov.expectedChecks}`);
  }
  return { computed, cov };
}

/** Parses the CI annotation text: plain check lines and gzip JSON pieces, as capture.mjs prints them. */
function fromLog(file) {
  const text = fs.readFileSync(file, 'utf8');
  // Each annotation message may contain several lines; the API keeps the newlines.
  const lines = text.split(/\r?\n/).map((l) => l.trim());
  const pieces = new Map();
  let total = null;
  const plain = [];
  for (const line of lines) {
    const json = line.match(/^PARITY-JSON (\d+)\/(\d+): ([A-Za-z0-9+/=]+)$/);
    if (json) {
      const i = Number(json[1]);
      const n = Number(json[2]);
      if (total !== null && total !== n) fail('PARITY-JSON pieces disagree on the total');
      total = n;
      if (pieces.has(i)) fail(`duplicate PARITY-JSON piece ${i}`);
      pieces.set(i, json[3]);
      continue;
    }
    // A PARITY-CHECKS notice holds several checks separated by ' || '.
    const pc = line.match(/^PARITY-CHECKS \d+\/\d+: (.*)$/);
    if (pc) {
      for (const entry of pc[1].split(' || ')) {
        const check = entry.match(/^(\/\S*) \| (desktop|mobile) \| (PASS|FAIL) \| (\S+)(?: \| forbidden: (.*))?$/);
        if (!check) fail(`unreadable check line: ${entry.slice(0, 120)}`);
        plain.push({ route: check[1], viewport: check[2], passed: check[3] === 'PASS', pct: check[4], forbidden: check[5] ?? '' });
      }
    }
  }
  if (total === null) fail('no PARITY-JSON pieces found in the log');
  if (pieces.size !== total) fail(`expected ${total} PARITY-JSON pieces, found ${pieces.size}`);
  const b64 = Array.from({ length: total }, (_, k) => pieces.get(k + 1)).join('');
  const doc = JSON.parse(zlib.gunzipSync(Buffer.from(b64, 'base64')).toString('utf8'));
  if (doc.schema !== 'fmb-parity-results/1') fail(`unexpected schema ${doc.schema}`);

  // The plain lines are a second rendering of the same data. They must match it exactly.
  if (plain.length !== doc.checks.length) fail(`plain lines ${plain.length} != JSON checks ${doc.checks.length}`);
  doc.checks.forEach((c, k) => {
    const p = plain[k];
    if (p.route !== c.route || p.viewport !== c.viewport || p.passed !== c.passed) {
      fail(`plain line ${k + 1} disagrees with the JSON for ${c.route} ${c.viewport}`);
    }
  });
  return doc;
}

function table(doc) {
  const order = [];
  const byRoute = new Map();
  for (const c of doc.checks) {
    if (!byRoute.has(c.route)) { byRoute.set(c.route, {}); order.push(c.route); }
    byRoute.get(c.route)[c.viewport] = c;
  }
  // Layout (pixels) and disclosure text (forbidden words) are separate columns: neither stands in for the other.
  const layout = (c) => {
    if (!c) return 'not checked';
    if (c.differentPercent === null || c.differentPercent === undefined) return c.passed ? 'pass' : 'not measured';
    return `${c.passed ? 'pass' : 'fail'} (${c.differentPercent}%)`;
  };
  const text = (c) => {
    if (!c) return '—';
    const forbidden = c.errors.filter((e) => e.startsWith('forbidden text')).map((e) => e.replace(/^forbidden text: /, ''));
    return forbidden.length ? `forbidden: ${forbidden.join(', ')}` : 'ok';
  };
  const rows = order.map((route) => {
    const d = byRoute.get(route).desktop;
    const m = byRoute.get(route).mobile;
    return `| \`${route}\` | ${layout(d)} | ${layout(m)} | ${text(d)} / ${text(m)} |`;
  });
  return ['| Route | Layout desktop 1440×900 | Layout mobile 390×844 | Disclosure text (desktop / mobile) |', '|---|---|---|---|', ...rows].join('\n');
}

function render(doc) {
  const t = totals(doc);
  const head = `Source: \`docs/parity-results.json\` (commit \`${doc.commit ? doc.commit.slice(0, 7) : 'unknown'}\`, run \`${doc.run ?? 'unknown'}\`). ` +
    `${t.checks} route and viewport checks across ${t.routes} routes: ${t.passed} pass, ${t.failed} fail. ` +
    `Transfer routes: ${t.transferRoutes} routes, ${t.transferChecks} checks, ${t.transferPassed} pass.`;
  return `${START}\n${head}\n\n${table(doc)}\n${END}`;
}

function rebuildChecklist(doc) {
  const { computed, cov } = assertConsistent(doc);
  const text = fs.readFileSync(DOC, 'utf8');
  const s = text.indexOf(START);
  const e = text.indexOf(END);
  if (s < 0 || e < 0 || e < s) fail('table markers missing from docs/php-feature-parity.md');
  fs.writeFileSync(DOC, text.slice(0, s) + render(doc) + text.slice(e + END.length));
  console.log(`checklist rebuilt: ${computed.checks} checks (${cov.contractRoutes} contract routes), ${computed.passed} pass, ${computed.failed} fail; transfer routes ${computed.transferRoutes}, checks ${computed.transferChecks}, pass ${computed.transferPassed}`);
}

const args = process.argv.slice(2);
if (args[0] === '--log') {
  const doc = fromLog(args[1]);
  if (args[2] === '--commit' && args[3]) doc.commit = args[3];
  assertConsistent(doc);
  fs.writeFileSync(RESULTS, JSON.stringify(doc, null, 2) + '\n');
  console.log(`wrote ${path.relative(repo, RESULTS)} from ${args[1]}`);
  rebuildChecklist(doc);
} else {
  rebuildChecklist(JSON.parse(fs.readFileSync(RESULTS, 'utf8')));
}
