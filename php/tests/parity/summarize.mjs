/**
 * Reconciliation for the visual parity run. Every number in the checklist comes from one machine-readable file,
 * php-results (schema fmb-parity-results/1), written by capture.mjs. This script does not count anything itself.
 *
 *   node summarize.mjs --chunks <file>   Rebuild the results file from the base64 notice text of a CI run
 *                                         (one chunk per line, in order). Writes docs/parity-results.json.
 *   node summarize.mjs                   Rewrite the checklist table in docs/php-feature-parity.md from
 *                                         docs/parity-results.json. Fails if the file and the table disagree.
 *
 * Paths are resolved from this file's location, so the script works from any working directory.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '..', '..', '..');
const RESULTS = path.join(repo, 'docs', 'parity-results.json');
const DOC = path.join(repo, 'docs', 'php-feature-parity.md');
const START = '<!-- parity-table:start -->';
const END = '<!-- parity-table:end -->';

function fromChunks(file) {
  const lines = fs.readFileSync(file, 'utf8').split('\n').map((l) => l.trim()).filter(Boolean);
  const doc = JSON.parse(Buffer.from(lines.join(''), 'base64').toString('utf8'));
  if (doc.schema !== 'fmb-parity-results/1') throw new Error(`unexpected schema ${doc.schema}`);
  fs.writeFileSync(RESULTS, JSON.stringify(doc, null, 2) + '\n');
  console.log(`wrote ${path.relative(repo, RESULTS)}: ${doc.summary.checks} checks, ${doc.summary.routes} routes, ${doc.summary.failed} failed`);
}

/** Totals computed from the checks themselves; the stored summary must agree, or the file is rejected. */
function totals(doc) {
  const checks = doc.checks;
  return {
    checks: checks.length,
    routes: new Set(checks.map((c) => c.route)).size,
    passed: checks.filter((c) => c.passed).length,
    failed: checks.filter((c) => !c.passed).length,
    failing: checks.filter((c) => !c.passed).map((c) => `${c.route} ${c.viewport}`),
  };
}

/** One route per row, in contract order. Layout (pixels) and disclosure text (forbidden words) are separate columns. */
function table(doc) {
  const order = [];
  const byRoute = new Map();
  for (const c of doc.checks) {
    if (!byRoute.has(c.route)) { byRoute.set(c.route, {}); order.push(c.route); }
    byRoute.get(c.route)[c.viewport] = c;
  }
  const layout = (c) => {
    if (!c) return 'not checked';
    if (c.differentPercent === null || c.differentPercent === undefined) return c.passed ? 'pass' : 'not measured';
    return `${c.passed || c.differentPercent <= 0.05 ? 'pass' : 'fail'} (${c.differentPercent}%)`;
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
    `${t.checks} route and viewport checks across ${t.routes} routes: ${t.passed} pass, ${t.failed} fail.`;
  return `${START}\n${head}\n\n${table(doc)}\n${END}`;
}

function rebuildDoc() {
  const doc = JSON.parse(fs.readFileSync(RESULTS, 'utf8'));
  const stored = doc.summary;
  const computed = totals(doc);
  const mismatch = ['checks', 'routes', 'passed', 'failed'].filter((k) => stored[k] !== computed[k]);
  if (mismatch.length || JSON.stringify(stored.failing) !== JSON.stringify(computed.failing)) {
    throw new Error(`stored summary disagrees with its checks: ${mismatch.join(', ') || 'failing list'}`);
  }
  const text = fs.readFileSync(DOC, 'utf8');
  const s = text.indexOf(START);
  const e = text.indexOf(END);
  if (s < 0 || e < 0 || e < s) throw new Error('table markers missing from docs/php-feature-parity.md');
  fs.writeFileSync(DOC, text.slice(0, s) + render(doc) + text.slice(e + END.length));
  console.log(`checklist rebuilt: ${computed.checks} checks, ${computed.passed} pass, ${computed.failed} fail`);
}

const args = process.argv.slice(2);
if (args[0] === '--chunks') fromChunks(args[1]);
else rebuildDoc();
