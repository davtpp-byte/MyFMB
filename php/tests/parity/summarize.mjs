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

function table(doc) {
  const byRoute = new Map();
  for (const c of doc.checks) {
    if (!byRoute.has(c.route)) byRoute.set(c.route, {});
    byRoute.get(c.route)[c.viewport] = c;
  }
  const cell = (c) => {
    if (!c) return 'not checked';
    if (c.passed) return `pass (${c.differentPercent ?? 0}%)`;
    const pct = c.differentPercent !== null && c.differentPercent !== undefined ? ` (${c.differentPercent}%)` : '';
    const reason = c.errors.find((e) => !e.includes('screenshots differ')) ?? null;
    return `fail${pct}${reason ? `: ${reason.replace(/\|/g, '/').slice(0, 90)}` : ''}`;
  };
  const rows = [...byRoute.entries()].map(([route, v]) => `| \`${route}\` | ${cell(v.desktop)} | ${cell(v.mobile)} |`);
  return ['| Route | Desktop 1440×900 | Mobile 390×844 |', '|---|---|---|', ...rows].join('\n');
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
