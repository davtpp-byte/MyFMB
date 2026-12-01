import "server-only";
import { db, type Database, type Transaction } from "@/lib/db";
import { isAdminCreditReference } from "@/lib/external-account-display";
import { isAdminMode, type AdminMode } from "@/lib/admin-mode";
import { timingPolicy, validatePostingDate } from "@/lib/business-calendar";

export function groupWhere(key: string): Record<string, string> {
  if (key.startsWith("ref:") && key.length > 4) return { reference: key.slice(4) };
  if (key.startsWith("id:") && key.length > 3) return { id: key.slice(3) };
  throw new Error("unavailable");
}
export function paymentNeedsSchedule(row: Pick<Transaction, "reference" | "paymentMethod">) {
  return !isAdminCreditReference(row.reference) && timingPolicy(row.paymentMethod) !== null;
}
async function adminCheck(tx: Database, actorId: string) {
  const actor = await tx.user.findUnique({ where: { id: actorId } });
  if (!actor || actor.role !== "ADMIN" || actor.enrollmentStatus !== "APPROVED" || actor.accessLocked) throw new Error("unauthorized");
}
export async function reservedCents(tx: Database, accountId: string): Promise<number> {
  const rows = await tx.transaction.findMany({ where: { accountId, status: "PROCESSING", amount: { lt: 0 } } });
  return rows.reduce((sum, r) => sum - r.amount, 0);
}
export async function availableBalance(accountId: string): Promise<number> {
  const account = await db.account.findUniqueOrThrow({ where: { id: accountId } });
  return account.balance - await reservedCents(db, accountId);
}
async function validateAccounts(tx: Database, rows: Transaction[], reserve: boolean) {
  const deltas = new Map<string, number>();
  for (const row of rows) deltas.set(row.accountId, (deltas.get(row.accountId) || 0) + row.amount);
  // Stable lock order prevents cross-account transfer deadlocks on PostgreSQL.
  for (const accountId of [...deltas.keys()].sort()) {
    const locked = await tx.account.updateMany({ where: { id: accountId, status: "ACTIVE" }, data: { balance: { increment: 0 } } });
    if (locked.count !== 1) throw new Error("account");
    const account = await tx.account.findUniqueOrThrow({ where: { id: accountId }, include: { user: true } });
    if (account.user.enrollmentStatus !== "APPROVED") throw new Error("enrollment-pending");
    const delta = deltas.get(accountId)!;
    const held = reserve ? await reservedCents(tx, accountId) : 0;
    if (delta < 0 && account.balance - held < -delta) throw new Error("insufficient");
    // Current schemas use signed 32-bit cents. Fail safely before overflow.
    if (!Number.isSafeInteger(account.balance + delta) || account.balance + delta > 2_147_483_647 || account.balance + delta < -2_147_483_648) throw new Error("balance-capacity");
  }
  return deltas;
}
async function applyPosting(tx: Database, rows: Transaction[], now: Date, checkReservations: boolean) {
  const deltas = await validateAccounts(tx, rows, checkReservations);
  for (const [accountId, delta] of deltas) {
    const account = await tx.account.update({ where: { id: accountId }, data: { balance: { increment: delta } } });
    for (const row of rows.filter(r => r.accountId === accountId)) {
      await tx.transaction.update({ where: { id: row.id }, data: { status: "COMPLETED", balanceAfter: account.balance, postedAt: now, postingError: null } });
    }
  }
  const reference = rows[0].reference;
  if (reference) {
    await tx.billPayment.updateMany({ where: { confirmationNumber: reference, status: { in: ["PENDING_APPROVAL", "PROCESSING"] } }, data: { status: "COMPLETED" } });
    await tx.moneyRequest.updateMany({ where: { reference, status: "PENDING_APPROVAL" }, data: { status: "PAID", paidAt: now } });
  }
}
export async function approvePayment(actorId: string, key: string, date = "", reason = "", now = new Date(), mode: AdminMode = "NORMAL") {
  if (!isAdminMode(mode)) throw new Error("invalid-mode");
  return db.$transaction(async tx => {
    await adminCheck(tx, actorId);
    const where = { ...groupWhere(key), status: "PENDING_APPROVAL" };
    const rows = await tx.transaction.findMany({ where });
    if (!rows.length) throw new Error("unavailable");
    const scheduled = mode === "REAL_LIFE" && paymentNeedsSchedule(rows[0]);
    let scheduledFor: Date | null = null;
    if (scheduled) {
      try { scheduledFor = validatePostingDate(rows[0].paymentMethod, date, reason, now); }
      catch (error) { throw new Error(`schedule:${(error as Error).message}`); }
    }
    const claimed = await tx.transaction.updateMany({ where, data: { status: "PROCESSING_APPROVAL", reviewedById: actorId, reviewedAt: now, approvalMode: mode } });
    if (claimed.count !== rows.length) throw new Error("unavailable");
    if (scheduledFor) {
      await validateAccounts(tx, rows, true);
      await tx.transaction.updateMany({ where: { ...groupWhere(key), status: "PROCESSING_APPROVAL" }, data: { status: "PROCESSING", scheduledFor, scheduleReason: reason.trim() || null, postingError: null } });
      if (rows[0].reference) await tx.billPayment.updateMany({ where: { confirmationNumber: rows[0].reference, status: "PENDING_APPROVAL" }, data: { status: "PROCESSING", scheduledFor } });
      return { status: "scheduled", scheduledFor };
    }
    await applyPosting(tx, rows, now, true);
    return { status: "approved", scheduledFor: null };
  });
}
export async function rejectPayment(actorId: string, key: string, now = new Date()) {
  return db.$transaction(async tx => {
    await adminCheck(tx, actorId);
    const result = await tx.transaction.updateMany({ where: { ...groupWhere(key), status: "PENDING_APPROVAL" }, data: { status: "REJECTED", reviewedById: actorId, reviewedAt: now } });
    if (!result.count) throw new Error("unavailable");
    const reference = key.startsWith("ref:") ? key.slice(4) : null;
    if (reference) {
      await tx.billPayment.updateMany({ where: { confirmationNumber: reference, status: "PENDING_APPROVAL" }, data: { status: "CANCELED" } });
      await tx.moneyRequest.updateMany({ where: { reference, status: "PENDING_APPROVAL" }, data: { status: "DECLINED" } });
    }
    return "rejected";
  });
}
/** Claim and post the whole group atomically. Rollback leaves it Processing for retry. */
export async function postDuePayments(now = new Date()) {
  const due = await db.transaction.findMany({ where: { status: "PROCESSING", scheduledFor: { lte: now } }, orderBy: { scheduledFor: "asc" } });
  const keys = [...new Set(due.map(r => r.reference ? `ref:${r.reference}` : `id:${r.id}`))];
  const results: { key: string; status: string }[] = [];
  for (const key of keys) {
    try {
      const posted = await db.$transaction(async tx => {
        const where = { ...groupWhere(key), status: "PROCESSING", scheduledFor: { lte: now } };
        const rows = await tx.transaction.findMany({ where });
        if (!rows.length) return false;
        const claimed = await tx.transaction.updateMany({ where, data: { status: "PROCESSING_APPROVAL" } });
        if (claimed.count !== rows.length) throw new Error("unavailable");
        await applyPosting(tx, rows, now, false);
        return true;
      });
      if (posted) results.push({ key, status: "posted" });
    } catch (error) {
      const code = (error as Error).message;
      const safeError = ["account", "insufficient", "balance-capacity", "enrollment-pending"].includes(code) ? code : "posting-failed";
      await db.transaction.updateMany({ where: { ...groupWhere(key), status: "PROCESSING" }, data: { postingError: safeError } });
      results.push({ key, status: safeError });
    }
  }
  return results;
}
