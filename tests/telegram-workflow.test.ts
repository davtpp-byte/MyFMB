import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useDisposableDatabase } from "./helpers/test-db";
let testDb: ReturnType<typeof useDisposableDatabase>;
let db: typeof import("@/lib/db").db;
let tg: typeof import("@/lib/telegram");
beforeEach(async () => {
  testDb = useDisposableDatabase();
  ({ db } = await import("@/lib/db")); tg = await import("@/lib/telegram");
  for (const [id, role] of [["admin", "ADMIN"], ["customer", "CUSTOMER"]]) await db.user.create({ data: { id, email: `${id}@example.test`, passwordHash: "hash", firstName: id, lastName: "Test", role } });
  await db.account.create({ data: { id: "checking", userId: "customer", type: "CHECKING", name: "Checking", accountNumber: "987654321000", routingNumber: "021000021", balance: 100_000 } });
  vi.stubEnv("LOCAL_WORKFLOW_TEST_MODE", "true"); vi.stubEnv("TELEGRAM_MODE", "mock");
  vi.stubEnv("TELEGRAM_ADMIN_DB_USER_ID", "admin"); vi.stubEnv("TELEGRAM_ADMIN_USER_ID", "123"); vi.stubEnv("TELEGRAM_ADMIN_CHAT_ID", "123");
  vi.stubEnv("APP_BASE_URL", "https://example.test");
});
afterEach(() => { testDb.cleanup(); vi.unstubAllEnvs(); vi.unstubAllGlobals(); vi.resetModules(); });
async function payment(reference = "adminwire_test") {
  return db.transaction.create({ data: { accountId: "checking", amount: 50_000, paymentMethod: "WIRE", reference, type: "DEPOSIT", category: "TRANSFER", description: "Test payment", status: "PENDING_APPROVAL" } });
}
const firstToken = (message: Awaited<ReturnType<typeof tg.notificationMessage>>) => message.buttons[0][0].callback_data!;
describe("Telegram notifications and approvals", () => {
  it("deduplicates notification scans, retries safely, and excludes microdeposit secrets", async () => {
    await payment();
    await db.externalAccount.create({ data: { id: "external", userId: "customer", institutionName: "Bank", nickname: "External", accountType: "CHECKING", accountMask: "4321", status: "CHALLENGE_ACTIVE", microdepositAmount1: 17, microdepositAmount2: 29 } });
    await tg.collectNotifications(); await tg.collectNotifications();
    expect(await db.adminNotification.count()).toBe(2);
    const messages = await db.adminNotification.findMany();
    expect(messages.map(n => n.text).join(" ")).not.toMatch(/customer@example|4321|17|29/);
    await tg.dispatchNotifications(); await tg.dispatchNotifications();
    expect((await db.adminNotification.findMany()).every(n => n.status === "MOCK_SENT" && n.attempts === 1)).toBe(true);
    const external = messages.find(n => n.kind.startsWith("external"))!;
    const notification = await tg.notificationMessage(external);
    expect(notification.buttons.flat().every(b => !b.callback_data)).toBe(true);
  });
  it("requires confirmation for direct posting, rejects unauthorized actors and ignores replay", async () => {
    await payment();
    const message = await tg.notificationMessage({ kind: "payment", target: "ref:adminwire_test", text: "Review" });
    await expect(tg.handleTelegramCallback(firstToken(message), "customer")).rejects.toThrow("unauthorized");
    const modes = await tg.handleTelegramCallback(firstToken(message), "admin");
    expect(modes.text).toContain("Choose the approval mode");
    const confirm = await tg.handleTelegramCallback(firstToken(modes), "admin");
    expect(confirm.text).toContain("Normal mode: approve and post this payment now");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
    const result = await tg.handleTelegramCallback(firstToken(confirm), "admin");
    expect(result.text).toContain("Approved and posted");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(150_000);
    expect((await tg.handleTelegramCallback(firstToken(confirm), "admin")).text).toContain("already used");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(150_000);
  });
  it("asks for an eligible date and a second confirmation for customer payments", async () => {
    await payment("customer_wire");
    const message = await tg.notificationMessage({ kind: "payment", target: "ref:customer_wire", text: "Review" });
    const modes = await tg.handleTelegramCallback(firstToken(message), "admin");
    const choices = await tg.handleTelegramCallback(modes.buttons[1][0].callback_data!, "admin");
    expect(choices.text).toContain("Choose a posting date");
    const confirm = await tg.handleTelegramCallback(firstToken(choices), "admin");
    expect(confirm.text).toContain("schedule posting");
    expect((await db.transaction.findFirst())?.status).toBe("PENDING_APPROVAL");
    const approved = await tg.handleTelegramCallback(firstToken(confirm), "admin");
    expect(approved.text).toContain("Processing");
    expect((await db.transaction.findFirst())?.status).toBe("PROCESSING");
    expect((await db.account.findUniqueOrThrow({ where: { id: "checking" } })).balance).toBe(100_000);
  });
  it("posts customer requests in Normal mode and records the selected Telegram mode", async () => {
    await payment("customer_normal");
    const message = await tg.notificationMessage({ kind: "payment", target: "ref:customer_normal", text: "Review" });
    const modes = await tg.handleTelegramCallback(firstToken(message), "admin");
    const confirmation = await tg.handleTelegramCallback(firstToken(modes), "admin");
    expect(confirmation.text).toContain("Normal mode");
    const result = await tg.handleTelegramCallback(firstToken(confirmation), "admin");
    expect(result.text).toContain("Normal mode: Approved and posted");
    expect(await db.transaction.findFirst()).toMatchObject({ status: "COMPLETED", approvalMode: "NORMAL" });
  });
  it("posts direct admin payments immediately in Real-life mode too", async () => {
    await payment();
    const message = await tg.notificationMessage({ kind: "payment", target: "ref:adminwire_test", text: "Review" });
    const modes = await tg.handleTelegramCallback(firstToken(message), "admin");
    const confirmation = await tg.handleTelegramCallback(modes.buttons[1][0].callback_data!, "admin");
    expect(confirmation.text).toContain("Real-life mode: approve and post");
    await tg.handleTelegramCallback(firstToken(confirmation), "admin");
    expect(await db.transaction.findFirst()).toMatchObject({ status: "COMPLETED", approvalMode: "REAL_LIFE", scheduledFor: null });
  });
  it("cannot use an old Normal callback to override a Real-life schedule", async () => {
    await payment("customer_scheduled");
    const message = await tg.notificationMessage({ kind: "payment", target: "ref:customer_scheduled", text: "Review" });
    const modes = await tg.handleTelegramCallback(firstToken(message), "admin");
    const normalConfirmation = await tg.handleTelegramCallback(firstToken(modes), "admin");
    const dates = await tg.handleTelegramCallback(modes.buttons[1][0].callback_data!, "admin");
    const realConfirmation = await tg.handleTelegramCallback(firstToken(dates), "admin");
    await tg.handleTelegramCallback(firstToken(realConfirmation), "admin");
    const before = await db.transaction.findFirst();
    expect(before).toMatchObject({ status: "PROCESSING", approvalMode: "REAL_LIFE" });
    expect((await tg.handleTelegramCallback(firstToken(normalConfirmation), "admin")).text).toContain("already been reviewed");
    expect(await db.transaction.findFirst()).toEqual(before);
  });
  it("fails closed for outdated approval buttons without an explicit mode", async () => {
    await payment();
    await db.telegramAction.create({ data: { id: "legacy-token", kind: "payment", target: "ref:adminwire_test", action: "approve", payload: "{}", expiresAt: new Date(Date.now() + 60000) } });
    expect((await tg.handleTelegramCallback("legacy-token", "admin")).text).toContain("outdated");
    expect((await db.transaction.findFirst())?.status).toBe("PENDING_APPROVAL");
  });
  it("authenticates both private chat and sender and rechecks the app role", async () => {
    expect((await tg.authorizedTelegramActor("123", "123", "private")).id).toBe("admin");
    await expect(tg.authorizedTelegramActor("456", "123", "private")).rejects.toThrow();
    await expect(tg.authorizedTelegramActor("123", "456", "private")).rejects.toThrow();
    await expect(tg.authorizedTelegramActor("123", "123", "group")).rejects.toThrow();
    await db.user.update({ where: { id: "admin" }, data: { role: "CUSTOMER" } });
    await expect(tg.authorizedTelegramActor("123", "123", "private")).rejects.toThrow();
  });
  it("expires callbacks, detects stale requests and confirms rejection", async () => {
    await payment();
    const message = await tg.notificationMessage({ kind: "payment", target: "ref:adminwire_test", text: "Review" });
    const confirmReject = await tg.handleTelegramCallback(message.buttons[0][1].callback_data!, "admin");
    expect(confirmReject.text).toContain("Reject this request");
    await tg.handleTelegramCallback(firstToken(confirmReject), "admin");
    expect((await tg.handleTelegramCallback(firstToken(message), "admin")).text).toContain("already been reviewed");
    const fresh = await tg.notificationMessage({ kind: "payment", target: "ref:adminwire_test", text: "Review" });
    await db.telegramAction.update({ where: { id: firstToken(fresh) }, data: { expiresAt: new Date(0) } });
    expect((await tg.handleTelegramCallback(firstToken(fresh), "admin")).text).toContain("expired");
    expect((await db.transaction.findFirst())?.status).toBe("REJECTED");
  });
  it("retries failed real delivery without logging token-bearing errors", async () => {
    vi.stubEnv("TELEGRAM_MODE", "live"); vi.stubEnv("TELEGRAM_BOT_TOKEN", "test-token"); vi.stubEnv("TELEGRAM_WEBHOOK_SECRET", "a".repeat(32));
    await payment(); await tg.collectNotifications();
    const fetchMock = vi.fn().mockRejectedValue(new Error("secret URL should never persist")); vi.stubGlobal("fetch", fetchMock);
    const now = new Date(); await tg.dispatchNotifications(now);
    let notification = (await db.adminNotification.findFirst())!;
    expect(notification).toMatchObject({ status: "PENDING", attempts: 1, lastError: "Delivery failed; retry scheduled" });
    await tg.dispatchNotifications(now); expect(fetchMock).toHaveBeenCalledTimes(1);
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ ok: true }) });
    await tg.dispatchNotifications(new Date(notification.nextAttemptAt.getTime() + 1));
    notification = (await db.adminNotification.findFirst())!;
    expect(notification).toMatchObject({ status: "SENT", attempts: 2, lastError: null });
    expect(tg.validWebhookSecret("a".repeat(32))).toBe(true);
    expect(tg.validWebhookSecret("wrong")).toBe(false);
  });
  it("rejects unsigned webhook requests and unauthorized worker requests", async () => {
    const { POST: webhook } = await import("@/app/api/telegram/webhook/route");
    expect((await webhook(new Request("http://example.test/api/telegram/webhook", { method: "POST", body: "{}" }))).status).toBe(401);
    const { POST: worker } = await import("@/app/api/internal/workflow/route");
    expect((await worker(new Request("http://example.test/api/internal/workflow", { method: "POST" }))).status).toBe(401);
  });
});
