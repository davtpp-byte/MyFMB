import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cookieJar, run } from "./helpers/next-mocks";
import { useDisposableDatabase } from "./helpers/test-db";
let testDb: ReturnType<typeof useDisposableDatabase>;
let db: typeof import("@/lib/db").db;
let auth: typeof import("@/lib/auth");
let preference: typeof import("@/lib/admin-mode-preference");
let modeActions: typeof import("@/lib/admin-mode-actions");
let actions: typeof import("@/lib/admin-actions");
const form = (fields: Record<string, string>) => {
  const fd = new FormData(); for (const [key, value] of Object.entries(fields)) fd.set(key, value); return fd;
};
beforeEach(async () => {
  cookieJar.clear(); testDb = useDisposableDatabase();
  ({ db } = await import("@/lib/db")); auth = await import("@/lib/auth");
  preference = await import("@/lib/admin-mode-preference"); modeActions = await import("@/lib/admin-mode-actions"); actions = await import("@/lib/admin-actions");
  for (const id of ["admin-one", "admin-two", "customer"]) await db.user.create({ data: { id, email: `${id}@example.test`, passwordHash: "hash", firstName: id, lastName: "Test", role: id.startsWith("admin") ? "ADMIN" : "CUSTOMER" } });
  await db.account.create({ data: { id: "checking", userId: "customer", type: "CHECKING", name: "Checking", accountNumber: "900000000009", routingNumber: "021000021", balance: 100_000 } });
  await auth.setSessionCookie("admin-one");
});
afterEach(() => { testDb.cleanup(); vi.resetModules(); });
async function payment(ref: string, method = "ACH") {
  return db.transaction.create({ data: { accountId: "checking", amount: 1000, paymentMethod: method, reference: ref, type: "DEPOSIT", category: "TRANSFER", description: "Mode test", status: "PENDING_APPROVAL" } });
}
describe("personal admin approval modes", () => {
  it("defaults to Normal and scopes the preference to the current admin", async () => {
    expect(await preference.getAdminMode("admin-one")).toBe("NORMAL");
    const switched = await run(() => modeActions.switchAdminMode(form({ mode: "REAL_LIFE", view: "approvals", customer: "customer", returnTo: "https://evil.example" })));
    expect(switched.redirectedTo).toBe("/admin?view=approvals&customer=customer");
    expect(await preference.getAdminMode("admin-one")).toBe("REAL_LIFE");
    expect(await preference.getAdminMode("admin-two")).toBe("NORMAL");
    expect(await db.transaction.count()).toBe(0);
    cookieJar.set(preference.adminModeCookieName("admin-two"), "UNKNOWN");
    expect(await preference.getAdminMode("admin-two")).toBe("NORMAL");
  });
  it("requires admin authentication and rejects invalid modes", async () => {
    await expect(modeActions.switchAdminMode(form({ mode: "unknown" }))).rejects.toThrow("Invalid admin mode");
    await auth.setSessionCookie("customer");
    expect((await run(() => modeActions.switchAdminMode(form({ mode: "REAL_LIFE" })))).redirectedTo).toBe("/dashboard");
    expect(await preference.getAdminMode("customer")).toBe("NORMAL");
  });
  it.each(["ACH", "WIRE", "BILL_PAY", "MOBILE_DEPOSIT"])("posts %s immediately in Normal mode and records its mode", async method => {
    const p = await payment(`normal_${method}`, method);
    const result = await run(() => actions.approveTransactionGroupAction(form({ groupKey: `ref:${p.reference}`, approvalMode: "NORMAL" })));
    expect(result.redirectedTo).toBe("/admin?notice=approved");
    expect(await db.transaction.findUniqueOrThrow({ where: { id: p.id } })).toMatchObject({ status: "COMPLETED", approvalMode: "NORMAL", scheduledFor: null });
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(101_000);
  });
  it("blocks missing, invalid and stale mode snapshots without applying an approval", async () => {
    const p = await payment("stale_form");
    for (const mode of ["", "UNKNOWN", "REAL_LIFE"]) {
      const result = await run(() => actions.approveTransactionGroupAction(form({ groupKey: `ref:${p.reference}`, approvalMode: mode })));
      expect(result.redirectedTo).toBe("/admin?notice=mode-changed");
    }
    await run(() => modeActions.switchAdminMode(form({ mode: "REAL_LIFE" })));
    expect((await run(() => actions.approveTransactionGroupAction(form({ groupKey: `ref:${p.reference}`, approvalMode: "NORMAL" })))).redirectedTo).toBe("/admin?notice=mode-changed");
    expect((await db.transaction.findUniqueOrThrow({ where: { id: p.id } })).status).toBe("PENDING_APPROVAL");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
  });
  it("keeps a Real-life schedule immutable when switching back to Normal", async () => {
    const { approvePayment, postDuePayments } = await import("@/lib/payment-workflow");
    const p = await payment("real_scheduled");
    const now = new Date("2026-11-25T18:00:00Z");
    await run(() => modeActions.switchAdminMode(form({ mode: "REAL_LIFE" })));
    await approvePayment("admin-one", "ref:real_scheduled", "2026-11-27", "", now, "REAL_LIFE");
    const before = await db.transaction.findUniqueOrThrow({ where: { id: p.id } });
    await run(() => modeActions.switchAdminMode(form({ mode: "NORMAL" })));
    const result = await run(() => actions.approveTransactionGroupAction(form({ groupKey: "ref:real_scheduled", approvalMode: "NORMAL" })));
    expect(result.redirectedTo).toBe("/admin?notice=unavailable");
    expect(await db.transaction.findUniqueOrThrow({ where: { id: p.id } })).toEqual(before);
    expect(before).toMatchObject({ status: "PROCESSING", approvalMode: "REAL_LIFE" });
    expect(await postDuePayments(new Date("2026-11-27T21:59:59Z"))).toEqual([]);
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
    await postDuePayments(new Date("2026-11-27T22:00:00Z"));
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(101_000);
  });
  it("does not allow invalid domain modes and defaults new approvals to Normal", async () => {
    const { approvePayment } = await import("@/lib/payment-workflow");
    await payment("domain_default");
    await expect(approvePayment("admin-one", "ref:domain_default", "", "", new Date(), "BAD" as any)).rejects.toThrow("invalid-mode");
    expect((await approvePayment("admin-one", "ref:domain_default")).status).toBe("approved");
  });
});
