import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useDisposableDatabase } from "./helpers/test-db";
let testDb: ReturnType<typeof useDisposableDatabase>;
let db: typeof import("@/lib/db").db;
let workflow: typeof import("@/lib/payment-workflow");
const now = new Date("2026-11-25T18:00:00Z");
beforeEach(async () => {
  testDb = useDisposableDatabase();
  ({ db } = await import("@/lib/db")); workflow = await import("@/lib/payment-workflow");
  for (const [id, role] of [["admin", "ADMIN"], ["customer", "CUSTOMER"]]) await db.user.create({ data: { id, email: `${id}@example.test`, passwordHash: "hash", firstName: id, lastName: "Test", role } });
  await db.account.create({ data: { id: "checking", userId: "customer", type: "CHECKING", name: "Checking", accountNumber: "987654321000", routingNumber: "021000021", balance: 100_000 } });
});
afterEach(() => { testDb.cleanup(); vi.resetModules(); });
async function payment(reference: string, amount = 50_000, paymentMethod = "ACH", accountId = "checking") {
  return db.transaction.create({ data: { accountId, amount, paymentMethod, reference, type: amount > 0 ? "DEPOSIT" : "WITHDRAWAL", category: "TRANSFER", description: "Test payment", status: "PENDING_APPROVAL" } });
}
describe("approval and posting", () => {
  it("requires approval and a valid date, preserves balance, and posts once when due", async () => {
    const p = await payment("customer_ach");
    expect(await workflow.postDuePayments(new Date("2026-12-01T23:00:00Z"))).toEqual([]);
    await expect(workflow.approvePayment("admin", "ref:customer_ach", "", "", now, "REAL_LIFE")).rejects.toThrow("schedule:");
    await expect(workflow.approvePayment("admin", "ref:customer_ach", "2026-11-26", "", now, "REAL_LIFE")).rejects.toThrow("schedule:");
    const result = await workflow.approvePayment("admin", "ref:customer_ach", "2026-11-27", "", now, "REAL_LIFE");
    expect(result.status).toBe("scheduled");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
    expect(await db.transaction.findUniqueOrThrow({ where: { id: p.id } })).toMatchObject({ status: "PROCESSING", reviewedById: "admin" });
    expect(await workflow.postDuePayments(new Date("2026-11-27T21:59:59Z"))).toEqual([]);
    await workflow.postDuePayments(new Date("2026-11-27T22:00:00Z"));
    await workflow.postDuePayments(new Date("2026-11-28T23:00:00Z"));
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(150_000);
    expect(await db.transaction.findUniqueOrThrow({ where: { id: p.id } })).toMatchObject({ status: "COMPLETED", balanceAfter: 150_000, postedAt: new Date("2026-11-27T22:00:00Z") });
  });
  it("posts direct admin credits immediately, even if a date was supplied", async () => {
    await payment("adminwire_large", 1_000_000_000, "WIRE");
    await workflow.approvePayment("admin", "ref:adminwire_large", "2026-12-04", "", now, "REAL_LIFE");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(1_000_100_000);
    await expect(workflow.approvePayment("admin", "ref:adminwire_large", "", "", now, "REAL_LIFE")).rejects.toThrow("unavailable");
  });
  it("reserves outgoing scheduled funds and blocks another approval from spending them", async () => {
    await payment("customer_wire", -80_000, "WIRE");
    await workflow.approvePayment("admin", "ref:customer_wire", "2026-11-27", "", now, "REAL_LIFE");
    expect(await workflow.availableBalance("checking")).toBe(20_000);
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
    await payment("internal_second", -30_000, "INTERNAL");
    await expect(workflow.approvePayment("admin", "ref:internal_second", "", "", now, "REAL_LIFE")).rejects.toThrow("insufficient");
    expect((await db.transaction.findFirst({ where: { reference: "internal_second" } }))?.status).toBe("PENDING_APPROVAL");
  });
  it("retries failed posting, records the error and recovers without double credits", async () => {
    const p = await payment("customer_retry");
    await workflow.approvePayment("admin", "ref:customer_retry", "2026-11-27", "", now, "REAL_LIFE");
    await db.account.update({ where: { id: "checking" }, data: { status: "FROZEN" } });
    await workflow.postDuePayments(new Date("2026-11-30T23:00:00Z"));
    expect(await db.transaction.findUniqueOrThrow({ where: { id: p.id } })).toMatchObject({ status: "PROCESSING", postingError: "account" });
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
    await db.account.update({ where: { id: "checking" }, data: { status: "ACTIVE" } });
    await Promise.all([workflow.postDuePayments(new Date("2026-11-30T23:00:00Z")), workflow.postDuePayments(new Date("2026-11-30T23:00:00Z"))]);
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(150_000);
    expect((await db.transaction.findUniqueOrThrow({ where: { id: p.id } })).postingError).toBeNull();
  });
  it("rejects a whole request without changing balance or later posting it", async () => {
    await payment("reject_me");
    await workflow.rejectPayment("admin", "ref:reject_me", now);
    await expect(workflow.approvePayment("admin", "ref:reject_me", "2026-11-27", "", now, "REAL_LIFE")).rejects.toThrow("unavailable");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
  });
  it("blocks non-admins, disabled admins and integer overflow", async () => {
    await payment("adminwire_overflow", 1_000_000_000, "WIRE");
    await expect(workflow.approvePayment("customer", "ref:adminwire_overflow", "", "", now, "REAL_LIFE")).rejects.toThrow("unauthorized");
    await db.account.update({ where: { id: "checking" }, data: { balance: 2_000_000_000 } });
    await expect(workflow.approvePayment("admin", "ref:adminwire_overflow", "", "", now, "REAL_LIFE")).rejects.toThrow("balance-capacity");
    await db.user.update({ where: { id: "admin" }, data: { accessLocked: true } });
    await expect(workflow.rejectPayment("admin", "ref:adminwire_overflow", now)).rejects.toThrow("unauthorized");
  });
  it("claims simultaneous approvals once and posts internal pairs atomically", async () => {
    await db.account.create({ data: { id: "savings", userId: "customer", type: "SAVINGS", name: "Savings", accountNumber: "987654321001", routingNumber: "021000021", balance: 0 } });
    await payment("paired", -30_000, "INTERNAL"); await payment("paired", 30_000, "INTERNAL", "savings");
    const results = await Promise.allSettled([workflow.approvePayment("admin", "ref:paired", "", "", now, "REAL_LIFE"), workflow.approvePayment("admin", "ref:paired", "", "", now, "REAL_LIFE")]);
    expect(results.filter(r => r.status === "fulfilled")).toHaveLength(1);
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(70_000);
    expect((await db.account.findUniqueOrThrow({ where: { id: "savings" } })).balance).toBe(30_000);
  });
});
