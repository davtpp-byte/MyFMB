-- FMB PHP schema, version 4: the Telegram outbox statuses the notifier writes.
-- Forward-only and additive: only the allowed status list grows. Requires MariaDB 10.4+ or MySQL 8.0.19+
-- (DROP CONSTRAINT). No data is changed.
--   SENDING     a worker has claimed the row for delivery
--   MOCK_SENT   simulated delivery (TELEGRAM_MODE=mock): recorded, never sent to Telegram
--   OBSOLETE    the request was already reviewed before delivery, so nothing is sent

ALTER TABLE admin_notifications DROP CONSTRAINT admin_notifications_status_chk;

ALTER TABLE admin_notifications
  ADD CONSTRAINT admin_notifications_status_chk
  CHECK (status IN ('PENDING', 'SENDING', 'SENT', 'MOCK_SENT', 'FAILED', 'SKIPPED', 'OBSOLETE'));
