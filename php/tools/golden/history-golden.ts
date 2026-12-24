/*
 * Generates php/tests/fixtures/history-golden.json from the ORIGINAL TypeScript history generator.
 * Run from the repository root with the UTC time zone (the PHP port is defined in UTC):
 *   TZ=UTC npx tsx php/tools/golden/history-golden.ts > php/tests/fixtures/history-golden.json
 *
 * Every row is an exact copy of the TypeScript output: dates as ISO instants, amounts in cents.
 * All keys are fictional test identities (example.test domain); no real customer data is involved.
 */
import { generateUserHistory, HISTORY_END } from "../../../src/lib/history";
import { generateContinuingHistory } from "../../../src/lib/history-continue";
import { generateProductHistory } from "../../../src/lib/product-history";
import { PRODUCTS } from "../../../src/lib/products";

const keys = ["golden.one@example.test", "demo@vela.app", "Golden.Three@Example.test"];
const windows = [
  { from: HISTORY_END, to: new Date(Date.UTC(2026, 11, 1, 12, 0, 0)) },
  { from: new Date(Date.UTC(2026, 11, 1, 12, 0, 0)), to: new Date(Date.UTC(2027, 1, 15, 12, 0, 0)) },
];

const toRow = (e: any) => ({
  account: e.account,
  date: e.date.toISOString(),
  amount: e.amount,
  type: e.type,
  category: e.category,
  description: e.description,
  counterparty: e.counterparty ?? null,
  paymentMethod: e.paymentMethod ?? null,
  internal: Boolean(e.internal),
  opening: Boolean(e.opening),
});

const out: Record<string, unknown> = { history: {}, continuation: {}, products: {} };
const productThrough = new Date(Date.UTC(2027, 1, 15, 12, 0, 0));
for (const key of keys) {
  const { events, summary } = generateUserHistory(key);
  (out.history as any)[key] = {
    events: events.map(toRow),
    summary: {
      openingCredits: summary.openingCredits,
      laterCredits: summary.laterCredits,
      externalDebits: summary.externalDebits,
      internalNet: summary.internalNet,
      checkingEnding: summary.checkingEnding,
      savingsEnding: summary.savingsEnding,
      endingTotal: summary.endingTotal,
      transactionCount: summary.transactionCount,
      minCheckingBalance: summary.minCheckingBalance,
      minSavingsBalance: summary.minSavingsBalance,
    },
  };
  (out.products as any)[key] = Object.fromEntries(PRODUCTS.map((p) => [p.code, generateProductHistory(key, p.code, { through: productThrough }).map(toRow)]));
  (out.continuation as any)[key] = windows.map((w) => ({
    from: w.from.toISOString(),
    to: w.to.toISOString(),
    events: generateContinuingHistory(key, w.from, w.to).map(toRow),
  }));
}
process.stdout.write(JSON.stringify(out));
