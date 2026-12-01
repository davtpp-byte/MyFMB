import "server-only";
import { createHash, randomBytes, timingSafeEqual } from "node:crypto";
import { db, type AdminNotification } from "@/lib/db";
import { approvePayment, rejectPayment, groupWhere, paymentNeedsSchedule } from "@/lib/payment-workflow";
import { reviewEnrollment, reviewProductApplication } from "@/lib/review-service";
import { addBusinessDays, formatEastern, postingWindow, validatePostingDate } from "@/lib/business-calendar";
import { isAdminMode, adminModeLabel } from "@/lib/admin-mode";
import { formatCents } from "@/lib/money";

export type TelegramButton = { text: string; callback_data?: string; url?: string };
export type TelegramMessage = { text: string; buttons: TelegramButton[][] };
export function telegramMockMode() { return process.env.TELEGRAM_MODE === "mock" && process.env.LOCAL_WORKFLOW_TEST_MODE === "true" && process.env.DATABASE_PROVIDER === "sqlite" && !process.env.NETLIFY; }
export function telegramConfiguration() {
  const mock = telegramMockMode();
  const live = process.env.TELEGRAM_MODE === "live";
  const ready = Boolean((mock || (live && process.env.TELEGRAM_BOT_TOKEN && (process.env.TELEGRAM_WEBHOOK_SECRET?.length || 0) >= 32 && /^https:\/\//.test(process.env.APP_BASE_URL || ""))) && process.env.TELEGRAM_ADMIN_USER_ID && process.env.TELEGRAM_ADMIN_CHAT_ID && process.env.TELEGRAM_ADMIN_DB_USER_ID);
  return { mock, live, ready };
}
export function validWebhookSecret(value: string | null) {
  const expected = process.env.TELEGRAM_WEBHOOK_SECRET;
  if (!expected || expected.length < 32 || !value) return false;
  const a = Buffer.from(value), b = Buffer.from(expected);
  return a.length === b.length && timingSafeEqual(a, b);
}
export async function authorizedTelegramActor(userId: string, chatId: string, chatType: string) {
  if (!telegramConfiguration().ready || chatType !== "private" || userId !== process.env.TELEGRAM_ADMIN_USER_ID || chatId !== process.env.TELEGRAM_ADMIN_CHAT_ID) throw new Error("Unauthorized Telegram sender");
  const actor = await db.user.findUnique({ where: { id: process.env.TELEGRAM_ADMIN_DB_USER_ID! } });
  if (!actor || actor.role !== "ADMIN" || actor.accessLocked || actor.enrollmentStatus !== "APPROVED") throw new Error("Administrator access is no longer active");
  return actor;
}
export function dashboardUrl(view = "approvals") {
  // Never derive approval links from untrusted webhook host headers.
  const base = process.env.APP_BASE_URL || "http://localhost:3000";
  return new URL(`/admin?view=${view}`, base).toString();
}
async function token(kind: string, target: string, action: string, payload: object = {}) {
  const id = randomBytes(18).toString("base64url");
  await db.telegramAction.create({ data: { id, kind, target, action, payload: JSON.stringify(payload), expiresAt: new Date(Date.now() + 24 * 60 * 60 * 1000) } });
  return id;
}
async function button(text: string, kind: string, target: string, action: string, payload = {}) {
  return { text, callback_data: await token(kind, target, action, payload) };
}
export async function notificationMessage(n: Pick<AdminNotification, "kind" | "target" | "text">): Promise<TelegramMessage> {
  const buttons: TelegramButton[][] = [];
  if (["payment", "enrollment", "product"].includes(n.kind)) buttons.push([
    await button("Approve", n.kind, n.target, "choose"),
    await button("Reject", n.kind, n.target, "reject-review"),
  ]);
  buttons.push([{ text: "Open admin dashboard", url: dashboardUrl(n.kind === "posting-error" ? "scheduled" : "approvals") }]);
  return { text: n.text, buttons };
}
async function pending(kind: string, target: string) {
  if (kind === "payment") return db.transaction.findFirst({ where: { ...groupWhere(target), status: "PENDING_APPROVAL" } });
  if (kind === "enrollment") return db.user.findFirst({ where: { id: target, role: "CUSTOMER", enrollmentStatus: "PENDING_APPROVAL" } });
  if (kind === "product") return db.productApplication.findFirst({ where: { id: target, status: "PENDING_APPROVAL" } });
  return null;
}
/** Called only after authenticating the private sender and mapping it to an active app admin. */
export async function handleTelegramCallback(id: string, actorId: string): Promise<TelegramMessage> {
  const configuredActor = process.env.TELEGRAM_ADMIN_DB_USER_ID;
  const actor = await db.user.findUnique({ where: { id: actorId } });
  if (actorId !== configuredActor || !actor || actor.role !== "ADMIN" || actor.accessLocked || actor.enrollmentStatus !== "APPROVED") throw new Error("unauthorized");
  const command = await db.$transaction(async tx => {
    const row = await tx.telegramAction.findUnique({ where: { id } });
    if (!row || row.expiresAt <= new Date() || row.usedAt) return null;
    const claimed = await tx.telegramAction.updateMany({ where: { id, usedAt: null, expiresAt: { gt: new Date() } }, data: { usedAt: new Date() } });
    return claimed.count === 1 ? row : null;
  });
  const link: TelegramButton[] = [{ text: "Open admin dashboard", url: dashboardUrl() }];
  if (!command) return { text: "This button has expired or was already used. Open the dashboard for current status.", buttons: [link] };
  const { kind, target, action } = command;
  const item = await pending(kind, target);
  if (!item) return { text: "This request has already been reviewed. No action was taken.", buttons: [link] };
  const payload = JSON.parse(command.payload);
  if (action === "reject-review") return { text: "Reject this request? No funds will be posted.", buttons: [[await button("Confirm rejection", kind, target, "reject")], link] };
  if (action === "choose") {
    if (kind === "payment") return {
      text: "Choose the approval mode for this payment. Normal posts immediately; Real-life uses eligible posting dates for customer payments. Direct admin payments post immediately in either mode. This does not change your dashboard mode or any existing schedule.",
      buttons: [[await button("Normal mode · Post now", kind, target, "mode", { mode: "NORMAL" })], [await button("Real-life mode · Review timing", kind, target, "mode", { mode: "REAL_LIFE" })], link],
    };
    return { text: "Approve this request? Choose the starting history explicitly; approved products and enrollment take effect immediately in both modes.", buttons: [[await button("Approve without generated history", kind, target, "approve", { historyChoice: "none" })], [await button("Approve with generated history", kind, target, "approve", { historyChoice: "include" })], link] };
  }
  if (action === "mode" && kind === "payment") {
    if (!isAdminMode(payload.mode)) return { text: "Choose a valid approval mode in the dashboard. No change was made.", buttons: [link] };
    const payment = await db.transaction.findFirst({ where: { ...groupWhere(target), status: "PENDING_APPROVAL" } });
    if (!payment) return { text: "Already reviewed.", buttons: [link] };
    const label = adminModeLabel(payload.mode);
    if (payload.mode === "NORMAL" || !paymentNeedsSchedule(payment)) return { text: `${label}: approve and post this payment now? The account balance will change immediately.`, buttons: [[await button("Confirm: approve and post now", kind, target, "approve", { mode: payload.mode })], link] };
    const window = postingWindow(payment.paymentMethod)!;
    const dates: string[] = [];
    for (let date = window.earliest; date <= window.typicalLatest; date = addBusinessDays(date, 1)) dates.push(date);
    return { text: `Real-life mode: Choose a posting date. Posting time: ${window.posting} Eastern Time. Later dates and written reasons are available in the dashboard.`, buttons: [...await Promise.all(dates.map(async date => [await button(date, kind, target, "date", { date, mode: "REAL_LIFE" })])), link] };
  }
  if (action === "date") {
    if (kind !== "payment" || payload.mode !== "REAL_LIFE") return { text: "Invalid scheduling mode. No change made.", buttons: [link] };
    const payment = await db.transaction.findFirst({ where: { ...groupWhere(target), status: "PENDING_APPROVAL" } });
    if (!payment) return { text: "Already reviewed.", buttons: [link] };
    try {
      const instant = validatePostingDate(payment.paymentMethod, payload.date, "");
      return { text: `Real-life mode: Approve this payment and schedule posting for ${formatEastern(instant)}? The balance will not change until posting.`, buttons: [[await button("Confirm scheduled approval", kind, target, "approve", payload)], link] };
    } catch { return { text: "The cutoff or eligible dates changed. Review the current dates in the dashboard.", buttons: [link] }; }
  }
  if (!["approve", "reject"].includes(action)) return { text: "Unsupported action. No change made.", buttons: [link] };
  try {
    if (kind === "payment") {
      if (action === "reject") { await rejectPayment(actorId, target); return { text: "Payment rejected. No balance change was made.", buttons: [link] }; }
      // Old/invalid callback payloads must never silently default to immediate posting.
      if (!isAdminMode(payload.mode)) return { text: "This approval is outdated. Choose an explicit mode from the dashboard. No change made.", buttons: [link] };
      const result = await approvePayment(actorId, target, payload.date || "", "", new Date(), payload.mode);
      return { text: result.scheduledFor ? `Real-life mode: Approved. Processing; expected to post ${formatEastern(result.scheduledFor)}.` : `${adminModeLabel(payload.mode)}: Approved and posted. The account balance has been updated.`, buttons: [link] };
    }
    const fd = new FormData();
    fd.set(kind === "enrollment" ? "userId" : "applicationId", target);
    fd.set("decision", action); fd.set("historyChoice", payload.historyChoice || "none");
    const result = kind === "enrollment" ? await reviewEnrollment(actorId, fd) : await reviewProductApplication(actorId, fd);
    return { text: `Review result: ${result.replaceAll("-", " ")}. Check the dashboard for details.`, buttons: [link] };
  } catch (error) {
    const code = (error as Error).message;
    const message = code.startsWith("schedule:") ? "Posting date is no longer eligible. Review current dates in the dashboard." : "The request could not be applied. It may already be reviewed, or its account or funds may be unavailable. Check the dashboard.";
    return { text: message, buttons: [link] };
  }
}
const notificationId = (kind: string, target: string) => createHash("sha256").update(`${kind}:${target}`).digest("hex").slice(0, 40);
async function enqueue(kind: string, target: string, text: string, now: Date) {
  const id = notificationId(kind, target);
  if (await db.adminNotification.findUnique({ where: { id } })) return;
  try { await db.adminNotification.create({ data: { id, kind, target, text, nextAttemptAt: now } }); }
  catch (error) { if (!await db.adminNotification.findUnique({ where: { id } })) throw error; }
}
/** Reconciliation scan is durable across restarts; no in-memory fire-and-forget alerts. */
export async function collectNotifications(now = new Date()) {
  const rows = await db.transaction.findMany({ where: { status: "PENDING_APPROVAL" } });
  const groups = new Map<string, typeof rows>();
  for (const row of rows) { const key = row.reference ? `ref:${row.reference}` : `id:${row.id}`; groups.set(key, [...groups.get(key) || [], row]); }
  for (const [key, group] of groups) {
    const amount = group.reduce((s, r) => s + (r.amount > 0 ? r.amount : 0), 0) || Math.abs(group[0].amount);
    await enqueue("payment", key, `Payment needs review · ${group[0].paymentMethod || "ACH"} · ${formatCents(amount)} · ${group.length} account entries. Review recipient details securely in the dashboard.`, now);
  }
  for (const user of await db.user.findMany({ where: { role: "CUSTOMER", enrollmentStatus: "PENDING_APPROVAL" } })) await enqueue("enrollment", user.id, "Customer enrollment needs review. Sign in to the dashboard for customer details.", now);
  for (const app of await db.productApplication.findMany({ where: { status: "PENDING_APPROVAL" } })) await enqueue("product", app.id, "Account or card application needs review. Sign in to the dashboard for details.", now);
  for (const account of await db.externalAccount.findMany({ where: { status: { in: ["PENDING_APPROVAL", "CHALLENGE_ACTIVE"] } } })) await enqueue(`external-${account.status}`, account.id, account.status === "CHALLENGE_ACTIVE" ? "External-account verification is in progress. Review verification details only in the dashboard." : "External-account verification needs review. Open the dashboard; verification amounts are never sent through Telegram.", now);
  for (const row of await db.transaction.findMany({ where: { status: "PROCESSING", postingError: { not: null } } })) await enqueue("posting-error", row.reference ? `ref:${row.reference}` : `id:${row.id}`, "A scheduled payment could not post. It remains Processing and will be retried. Review the scheduled-payments queue.", now);
}
export async function telegramApi(method: string, body: object) {
  const config = telegramConfiguration();
  if (!config.live || !config.ready) throw new Error("Telegram is not configured for live delivery");
  const response = await fetch(`https://api.telegram.org/bot${process.env.TELEGRAM_BOT_TOKEN}/${method}`, { method: "POST", headers: { "content-type": "application/json" }, body: JSON.stringify(body), signal: AbortSignal.timeout(10_000) });
  const result = await response.json();
  if (!response.ok || !result.ok) throw new Error("Telegram delivery failed"); // Never log token-bearing URL/response.
}
export async function dispatchNotifications(now = new Date()) {
  if (!telegramConfiguration().ready) return;
  try { await authorizedTelegramActor(process.env.TELEGRAM_ADMIN_USER_ID!, process.env.TELEGRAM_ADMIN_CHAT_ID!, "private"); }
  catch { return; }
  const due = await db.adminNotification.findMany({ where: { status: { in: ["PENDING", "SENDING"] }, nextAttemptAt: { lte: now } }, orderBy: { createdAt: "asc" }, take: 25 });
  for (const n of due) {
    const claim = await db.adminNotification.updateMany({ where: { id: n.id, status: { in: ["PENDING", "SENDING"] }, nextAttemptAt: { lte: now } }, data: { status: "SENDING", attempts: { increment: 1 }, nextAttemptAt: new Date(now.getTime() + 60_000) } });
    if (!claim.count) continue;
    try {
      // Requests already reviewed before delivery need no actionable notification.
      if (["payment", "enrollment", "product"].includes(n.kind) && !await pending(n.kind, n.target)) {
        await db.adminNotification.update({ where: { id: n.id }, data: { status: "OBSOLETE" } }); continue;
      }
      if (!telegramMockMode()) {
        const message = await notificationMessage(n);
        await telegramApi("sendMessage", { chat_id: process.env.TELEGRAM_ADMIN_CHAT_ID, text: message.text, reply_markup: { inline_keyboard: message.buttons } });
      }
      await db.adminNotification.update({ where: { id: n.id }, data: { status: telegramMockMode() ? "MOCK_SENT" : "SENT", sentAt: now, lastError: null } });
    } catch {
      await db.adminNotification.update({ where: { id: n.id }, data: { status: "PENDING", lastError: "Delivery failed; retry scheduled", nextAttemptAt: new Date(now.getTime() + Math.min(3600, 15 * 2 ** Math.min(n.attempts, 8)) * 1000) } });
    }
  }
}
