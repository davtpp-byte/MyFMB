-- FMB PHP schema, version 2: remaining product tables and history administration.
-- Forward-only and additive. Ported from prisma/schema.postgresql.prisma. No data is inserted here.

ALTER TABLE users
  ADD COLUMN history_paused_at DATETIME(6) NULL,
  ADD COLUMN history_paused_by_id BIGINT UNSIGNED NULL,
  ADD COLUMN enrollment_reviewed_by_id BIGINT UNSIGNED NULL;

-- Generated activity marker: rows created by the history generator (fictional demo data) carry is_history = 1.
-- Column already exists in 0001 (transactions.is_history); the continuation logic relies on it.

CREATE TABLE cards (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id    BIGINT UNSIGNED NOT NULL,
  last4         CHAR(4)         NOT NULL,
  brand         VARCHAR(16)     NOT NULL DEFAULT 'Visa',
  kind          VARCHAR(8)      NOT NULL DEFAULT 'DEBIT',
  status        VARCHAR(8)      NOT NULL DEFAULT 'ACTIVE',
  daily_limit   BIGINT          NOT NULL DEFAULT 50000,
  spent_today   BIGINT          NOT NULL DEFAULT 0,
  credit_limit  BIGINT          NULL,
  created_at    DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY cards_account_idx (account_id),
  CONSTRAINT cards_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
  CONSTRAINT cards_kind_chk CHECK (kind IN ('DEBIT', 'CREDIT')),
  CONSTRAINT cards_status_chk CHECK (status IN ('ACTIVE', 'FROZEN', 'CLOSED')),
  CONSTRAINT cards_limit_chk CHECK (daily_limit >= 0 AND spent_today >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payees (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     BIGINT UNSIGNED NOT NULL,
  name        VARCHAR(120)    NOT NULL,
  email       VARCHAR(190)    NOT NULL,
  created_at  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY payees_user_idx (user_id, created_at),
  CONSTRAINT payees_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bill_payees (
  id                        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id                   BIGINT UNSIGNED NOT NULL,
  name                      VARCHAR(120)    NOT NULL,
  category                  VARCHAR(24)     NOT NULL DEFAULT 'OTHER',
  account_mask              VARCHAR(32)     NULL,
  encrypted_account_number  TEXT            NULL,
  created_at                DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY bill_payees_user_idx (user_id, created_at),
  CONSTRAINT bill_payees_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_applications (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id             BIGINT UNSIGNED NOT NULL,
  kind                VARCHAR(16)     NOT NULL,
  product_code        VARCHAR(40)     NOT NULL,
  status              VARCHAR(24)     NOT NULL DEFAULT 'PENDING_APPROVAL',
  linked_account_id   BIGINT UNSIGNED NULL,
  nickname            VARCHAR(80)     NULL,
  reviewed_by_id      BIGINT UNSIGNED NULL,
  reviewed_at         DATETIME(6)     NULL,
  created_account_id  BIGINT UNSIGNED NULL,
  created_card_id     BIGINT UNSIGNED NULL,
  created_at          DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY product_applications_user_idx (user_id, created_at),
  KEY product_applications_status_idx (status, created_at),
  CONSTRAINT product_applications_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT product_applications_status_chk CHECK (status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Linked external accounts. Only the last four digits are stored; routing and account numbers are never stored.
CREATE TABLE external_accounts (
  id                         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id                    BIGINT UNSIGNED NOT NULL,
  institution_name           VARCHAR(120)    NOT NULL,
  nickname                   VARCHAR(80)     NOT NULL,
  account_type               VARCHAR(8)      NOT NULL,
  account_mask               CHAR(4)         NOT NULL,
  status                     VARCHAR(24)     NOT NULL DEFAULT 'PENDING_APPROVAL',
  microdeposit_amount1       INT             NULL,
  microdeposit_amount2       INT             NULL,
  microdeposit_expires_at    DATETIME(6)     NULL,
  microdeposit_attempts      INT             NOT NULL DEFAULT 0,
  reviewed_by_id             BIGINT UNSIGNED NULL,
  reviewed_at                DATETIME(6)     NULL,
  verified_at                DATETIME(6)     NULL,
  created_at                 DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY external_accounts_user_idx (user_id, status, created_at),
  CONSTRAINT external_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT external_accounts_type_chk CHECK (account_type IN ('CHECKING', 'SAVINGS')),
  CONSTRAINT external_accounts_status_chk CHECK (status IN ('PENDING_APPROVAL', 'CHALLENGE_ACTIVE', 'VERIFIED', 'REJECTED')),
  CONSTRAINT external_accounts_attempts_chk CHECK (microdeposit_attempts >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE money_requests (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  requester_id     BIGINT UNSIGNED NOT NULL,
  recipient_id     BIGINT UNSIGNED NOT NULL,
  recipient_email  VARCHAR(190)    NOT NULL,
  account_id       BIGINT UNSIGNED NOT NULL,
  amount           BIGINT          NOT NULL,
  memo             VARCHAR(255)    NULL,
  status           VARCHAR(24)     NOT NULL DEFAULT 'OPEN',
  reference        VARCHAR(64)     NOT NULL,
  created_at       DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at       DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  paid_at          DATETIME(6)     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY money_requests_reference_uq (reference),
  KEY money_requests_requester_idx (requester_id, status, created_at),
  KEY money_requests_recipient_idx (recipient_id, status, created_at),
  CONSTRAINT money_requests_requester_fk FOREIGN KEY (requester_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT money_requests_recipient_fk FOREIGN KEY (recipient_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT money_requests_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
  CONSTRAINT money_requests_status_chk CHECK (status IN ('OPEN', 'PENDING_APPROVAL', 'PAID', 'DECLINED', 'CANCELED')),
  CONSTRAINT money_requests_amount_chk CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Webhook delivery idempotency (provider event id is the primary key).
CREATE TABLE processor_events (
  id          VARCHAR(190)    NOT NULL,
  provider    VARCHAR(32)     NOT NULL,
  type        VARCHAR(64)     NOT NULL,
  created_at  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Durable Telegram outbox. No bot tokens, customer secrets or microdeposit amounts are stored here.
CREATE TABLE admin_notifications (
  id               VARCHAR(64)     NOT NULL,
  kind             VARCHAR(32)     NOT NULL,
  target           VARCHAR(64)     NOT NULL,
  text             TEXT            NOT NULL,
  status           VARCHAR(16)     NOT NULL DEFAULT 'PENDING',
  attempts         INT             NOT NULL DEFAULT 0,
  next_attempt_at  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  sent_at          DATETIME(6)     NULL,
  last_error       VARCHAR(255)    NULL,
  created_at       DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY admin_notifications_status_idx (status, next_attempt_at),
  CONSTRAINT admin_notifications_status_chk CHECK (status IN ('PENDING', 'SENT', 'FAILED', 'SKIPPED'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Opaque, expiring callback tokens for Telegram buttons. Identities and parameters stay on the server.
CREATE TABLE telegram_actions (
  id          CHAR(43)        NOT NULL,
  kind        VARCHAR(32)     NOT NULL,
  target      VARCHAR(64)     NOT NULL,
  action      VARCHAR(32)     NOT NULL,
  payload     TEXT            NULL,
  expires_at  DATETIME(6)     NOT NULL,
  used_at     DATETIME(6)     NULL,
  created_at  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY telegram_actions_expiry_idx (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
