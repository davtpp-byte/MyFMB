// Unit test for the dashboard submission banner in php/public/assets/shell.js.
// Runs the real script against small stand-ins for window and document. Run: node php/tests/presentation/shell-toast.test.mjs
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const source = fs.readFileSync(path.join(here, '..', '..', 'public', 'assets', 'shell.js'), 'utf8');

function run({ search = '', pathname = '/dashboard', hash = '', withBanner = true } = {}) {
  const timers = [];
  const replaced = [];
  const banner = {
    parentNode: null,
    removeChild(node) { if (node === banner) banner.removed = true; },
  };
  if (withBanner) banner.parentNode = { removeChild: (n) => { n.removed = true; } };
  const doc = {
    querySelector: (sel) => (sel === '[data-toast-banner]' && withBanner ? banner : null),
    addEventListener() {},
  };
  const win = {
    location: { search, pathname, hash },
    history: { state: null, replaceState: (state, title, url) => replaced.push(url) },
    setTimeout: (fn, ms) => timers.push({ fn, ms }),
  };
  vm.runInNewContext(source, { document: doc, window: win, Element: function () {}, HTMLSelectElement: function () {}, URL, console });
  return { replaced, timers, banner };
}

const cases = [];
const test = (name, fn) => cases.push({ name, fn });

test('removes only toast and keeps the other parameters and the hash', () => {
  const r = run({ search: '?keep=1&toast=deposit', hash: '#activity' });
  assert.deepEqual(r.replaced, ['/dashboard?keep=1#activity']);
});
test('keeps other parameters byte for byte (encoding untouched)', () => {
  const r = run({ search: '?a=b%20c+d&toast=x&z=%2F' });
  assert.deepEqual(r.replaced, ['/dashboard?a=b%20c+d&z=%2F']);
});
test('removes an encoded toast name', () => {
  const r = run({ search: '?to%61st=deposit&x=1' });
  assert.deepEqual(r.replaced, ['/dashboard?x=1']);
});
test('toast as the only parameter leaves no question mark', () => {
  const r = run({ search: '?toast=transfer', hash: '#x' });
  assert.deepEqual(r.replaced, ['/dashboard#x']);
});
test('no toast parameter: address bar is not touched', () => {
  const r = run({ search: '?keep=1', hash: '#activity' });
  assert.deepEqual(r.replaced, []);
});
test('banner is removed after 5000 ms', () => {
  const r = run({ search: '?toast=deposit' });
  assert.equal(r.timers.length, 1);
  assert.equal(r.timers[0].ms, 5000);
  assert.equal(r.banner.removed, undefined);
  r.timers[0].fn();
  assert.equal(r.banner.removed, true);
});
test('no banner on the page: nothing is changed or scheduled', () => {
  const r = run({ search: '?toast=deposit', withBanner: false });
  assert.deepEqual(r.replaced, []);
  assert.equal(r.timers.length, 0);
});

let failed = 0;
for (const c of cases) {
  try { c.fn(); console.log('ok   ' + c.name); }
  catch (e) { failed++; console.log('FAIL ' + c.name + '\n     ' + e.message.split('\n')[0]); }
}
console.log(failed ? `${failed} failed` : `all ${cases.length} passed`);
process.exit(failed ? 1 : 0);
