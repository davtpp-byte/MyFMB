ALTER TABLE "Transaction" ADD COLUMN "approvalMode" TEXT;
-- Apply before deploying workflow code. No existing ledger rows are changed.
ALTER TABLE "Transaction" ADD COLUMN "scheduledFor" TIMESTAMP(3);
ALTER TABLE "Transaction" ADD COLUMN "scheduleReason" TEXT;
ALTER TABLE "Transaction" ADD COLUMN "postingError" TEXT;
ALTER TABLE "Transaction" ADD COLUMN "postedAt" TIMESTAMP(3);
CREATE INDEX IF NOT EXISTS "Transaction_status_scheduledFor_idx" ON "Transaction"("status", "scheduledFor");
CREATE TABLE IF NOT EXISTS "AdminNotification" (
  "id" TEXT PRIMARY KEY NOT NULL, "kind" TEXT NOT NULL, "target" TEXT NOT NULL,
  "text" TEXT NOT NULL, "status" TEXT NOT NULL DEFAULT 'PENDING', "attempts" INTEGER NOT NULL DEFAULT 0,
  "nextAttemptAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP, "sentAt" TIMESTAMP(3), "lastError" TEXT, "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS "AdminNotification_status_nextAttemptAt_idx" ON "AdminNotification"("status", "nextAttemptAt");
CREATE TABLE IF NOT EXISTS "TelegramAction" (
  "id" TEXT PRIMARY KEY NOT NULL, "kind" TEXT NOT NULL, "target" TEXT NOT NULL, "action" TEXT NOT NULL,
  "payload" TEXT NOT NULL DEFAULT '{}', "expiresAt" TIMESTAMP(3) NOT NULL, "usedAt" TIMESTAMP(3), "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP
);
-- Server-only tables: no public/anonymous or authenticated Data API policies.
-- The trusted Prisma database owner can still access them directly.
ALTER TABLE "AdminNotification" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "TelegramAction" ENABLE ROW LEVEL SECURITY;
