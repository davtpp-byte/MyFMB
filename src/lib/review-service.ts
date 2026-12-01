import "server-only";
import { db } from "@/lib/db";
import { ensureUserHistory } from "@/lib/history";
import { applyProductHistory } from "@/lib/product-history";
import { allocateAccountNumber, allocateCardLast4, isCheckingLikeType, productByCode, ROUTING_NUMBER } from "@/lib/products";
async function trustedAdmin(id: string) {
  const admin = await db.user.findUnique({ where: { id } });
  if (!admin || admin.role !== "ADMIN" || admin.accessLocked || admin.enrollmentStatus !== "APPROVED") throw new Error("unauthorized");
  return admin;
}

export async function reviewEnrollment(actorId: string, formData: FormData): Promise<string> {
  const admin = await trustedAdmin(actorId);
  const userId = String(formData.get("userId") ?? "").trim();
  const decision = String(formData.get("decision") ?? "");
  const historyChoice = String(formData.get("historyChoice") ?? "");
  if (!userId || !["approve", "reject"].includes(decision)) return "enrollment-unavailable";
  if (decision === "approve" && !["include", "none"].includes(historyChoice)) {
    return "enrollment-history-choice";
  }

  const where = { id: userId, role: "CUSTOMER", enrollmentStatus: "PENDING_APPROVAL" };
  const now = new Date();
  if (decision === "approve") {
    const result = await db.user.updateMany({
      where,
      data: { enrollmentStatus: "APPROVED", enrollmentReviewedById: admin.id, enrollmentReviewedAt: now },
    });
    if (result.count !== 1) return "enrollment-unavailable";
    let historyProvisioningFailed = false;
    if (historyChoice === "include") {
      // The admin can opt this enrollment into the standard Jan 2023 -> Oct 2026
      // activity. ensureUserHistory is a no-op once a user has completed activity,
      // so existing customer transactions are never overwritten.
      try {
        await ensureUserHistory(db, userId);
      } catch (error) {
        historyProvisioningFailed = true;
        console.error("Failed to provision account history for approved user", userId, error);
      }
    }
    if (historyProvisioningFailed) return "enrollment-history-error";
    return historyChoice === "include" ? "enrollment-approved-history" : "enrollment-approved";
  }

  const rejected = await db.$transaction(async (tx) => {
    const result = await tx.user.updateMany({
      where,
      data: { enrollmentStatus: "REJECTED", enrollmentReviewedById: admin.id, enrollmentReviewedAt: now },
    });
    if (result.count !== 1) return 0;
    const accounts = await tx.account.findMany({ where: { userId }, select: { id: true } });
    if (accounts.length > 0) {
      await tx.transaction.updateMany({
        where: { accountId: { in: accounts.map((account) => account.id) }, status: "PENDING_APPROVAL" },
        data: { status: "REJECTED", reviewedById: admin.id, reviewedAt: now },
      });
    }
    return result.count;
  });
  if (rejected !== 1) return "enrollment-unavailable";
  return "enrollment-rejected";
}

export async function reviewProductApplication(actorId: string, formData: FormData): Promise<string> {
  const admin = await trustedAdmin(actorId);
  const applicationId = String(formData.get("applicationId") ?? "").trim();
  const decision = String(formData.get("decision") ?? "");
  const historyChoice = String(formData.get("historyChoice") ?? "");
  if (!applicationId || !["approve", "reject"].includes(decision)) return "product-unavailable";

  const application = await db.productApplication.findFirst({
    where: { id: applicationId, status: "PENDING_APPROVAL" },
    include: { user: { select: { id: true, email: true, enrollmentStatus: true } } },
  });
  if (!application) return "product-unavailable";
  if (application.user.enrollmentStatus !== "APPROVED") return "enrollment-pending";

  const product = productByCode(application.productCode);
  if (!product) return "product-unavailable";

  const now = new Date();
  if (decision === "reject") {
    const result = await db.productApplication.updateMany({
      where: { id: application.id, status: "PENDING_APPROVAL" },
      data: { status: "REJECTED", reviewedById: admin.id, reviewedAt: now },
    });
    if (result.count !== 1) return "product-unavailable";
    return "product-rejected";
  }

  const needsHistoryChoice = product.kind === "ACCOUNT" || product.kind === "CREDIT_CARD";
  if (needsHistoryChoice && !["include", "none"].includes(historyChoice)) {
    return "product-history-choice";
  }

  let createdAccountId: string | null = null;
  let createdCardId: string | null = null;
  try {
    await db.$transaction(async (tx) => {
      const claimed = await tx.productApplication.updateMany({
        where: { id: application.id, status: "PENDING_APPROVAL" },
        data: { status: "APPROVED", reviewedById: admin.id, reviewedAt: now },
      });
      if (claimed.count !== 1) throw new Error("ALREADY_REVIEWED");

      if (product.kind === "DEBIT_CARD") {
        const linked = await tx.account.findFirst({
          where: { id: application.linkedAccountId ?? "", userId: application.userId, status: "ACTIVE" },
        });
        if (!linked || !isCheckingLikeType(linked.type)) throw new Error("ACCOUNT_UNAVAILABLE");
        const existing = await tx.card.findFirst({ where: { accountId: linked.id, kind: "DEBIT", status: { not: "CLOSED" } } });
        if (existing) throw new Error("CARD_EXISTS");
        const card = await tx.card.create({
          data: {
            accountId: linked.id,
            last4: allocateCardLast4(application.user.email, `${product.code}:${linked.id}`),
            brand: "Visa",
            kind: "DEBIT",
            dailyLimit: product.dailyLimit ?? 50_000,
          },
        });
        createdCardId = card.id;
      } else {
        const account = await tx.account.create({
          data: {
            userId: application.userId,
            type: product.accountType ?? "CHECKING",
            name: application.nickname?.trim() || product.name,
            accountNumber: await allocateAccountNumber(tx, application.user.email, `${product.code}:${application.id}`),
            routingNumber: ROUTING_NUMBER,
            balance: 0,
            ...(product.apy ? { apy: product.apy } : {}),
          },
        });
        createdAccountId = account.id;
        if (product.kind === "CREDIT_CARD") {
          const card = await tx.card.create({
            data: {
              accountId: account.id,
              last4: allocateCardLast4(application.user.email, `${product.code}:${account.id}`),
              brand: "Visa",
              kind: "CREDIT",
              dailyLimit: product.dailyLimit ?? 200_000,
              creditLimit: product.creditLimit ?? 1_000_000,
            },
          });
          createdCardId = card.id;
        }
      }
    });
  } catch (error) {
    if (error instanceof Error && error.message === "ALREADY_REVIEWED") return "product-unavailable";
    if (error instanceof Error && error.message === "ACCOUNT_UNAVAILABLE") return "account";
    if (error instanceof Error && error.message === "CARD_EXISTS") return "product-card-exists";
    console.error("Product application approval failed", error);
    return "error";
  }

  if (createdAccountId || createdCardId) {
    await db.productApplication.update({
      where: { id: application.id },
      data: { createdAccountId, createdCardId },
    });
  }

  let historyFailed = false;
  if (needsHistoryChoice && historyChoice === "include" && createdAccountId) {
    const account = await db.account.findUnique({ where: { id: createdAccountId } });
    if (account) {
      try {
        await applyProductHistory(db, { id: application.userId, email: application.user.email }, account, product.code);
      } catch (error) {
        historyFailed = true;
        console.error("Failed to provision product history", application.id, error);
      }
    }
  }

  if (historyFailed) return "product-history-error";
  return historyChoice === "include" ? "product-approved-history" : "product-approved";
}
