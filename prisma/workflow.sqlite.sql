ALTER TABLE "Transaction" ADD COLUMN "approvalMode" TEXT;
ALTER TABLE "Transaction" ADD COLUMN "scheduledFor" DATETIME;
ALTER TABLE "Transaction" ADD COLUMN "scheduleReason" TEXT;
ALTER TABLE "Transaction" ADD COLUMN "postingError" TEXT;
ALTER TABLE "Transaction" ADD COLUMN "postedAt" DATETIME;
CREATE INDEX IF NOT EXISTS "Transaction_status_scheduledFor_idx" ON "Transaction"("status", "scheduledFor");
CREATE TABLE IF NOT EXISTS "AdminNotification" (
  "id" TEXT PRIMARY KEY NOT NULL, "kind" TEXT NOT NULL, "target" TEXT NOT NULL,
  "text" TEXT NOT NULL, "status" TEXT NOT NULL DEFAULT 'PENDING', "attempts" INTEGER NOT NULL DEFAULT 0,
  "nextAttemptAt" DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, "sentAt" DATETIME, "lastError" TEXT, "createdAt" DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS "AdminNotification_status_nextAttemptAt_idx" ON "AdminNotification"("status", "nextAttemptAt");
CREATE TABLE IF NOT EXISTS "TelegramAction" (
  "id" TEXT PRIMARY KEY NOT NULL, "kind" TEXT NOT NULL, "target" TEXT NOT NULL, "action" TEXT NOT NULL,
  "payload" TEXT NOT NULL DEFAULT '{}', "expiresAt" DATETIME NOT NULL, "usedAt" DATETIME, "createdAt" DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
