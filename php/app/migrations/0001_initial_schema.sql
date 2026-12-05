-- FMB PHP schema, version 1 (fresh installation only).
-- Target: MariaDB 10.4+ or MySQL 8.0.16+ (CHECK constraints are enforced).
-- Money: signed integer cents (BIGINT). Timestamps: UTC DATETIME(6).
-- Ported from the original Prisma/PostgreSQL model. No data is imported from the original database.

CREATE TABLE users (
  id                          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email                       VARCHAR(190)    NOT NULL,
  username                    VARCHAR(32)     NULL,
  username_normalized         VARCHAR(32)     NULL,
  password_hash               VARCHAR(255)    NOT NULL,
  first_name                  VARCHAR(100)    NOT NULL,
  last_name                   VARCHAR(100)    NOT NULL,
  phone                       VARCHAR(32)     NULL,
  role                        VARCHAR(16)     NOT NULL DEFAULT 'CUSTOMER',
  enrollment_status           VARCHAR(24)     NOT NULL DEFAULT 'PENDING_APPROVAL',
  enrollment_reviewed_at      DATETIME(6)     NULL,
  mfa_enabled                 TINYINT(1)      NOT NULL DEFAULT 0,
  totp_secret_encrypted       TEXT            NULL,
  totp_last_used_step         BIGINT          NULL,
  mfa_pending_secret_encrypted TEXT           NULL,
  mfa_pending_expires_at      DATETIME(6)     NULL,
  mfa_failed_attempts         INT             NOT NULL DEFAULT 0,
  mfa_locked_until            DATETIME(6)     NULL,
  access_locked               TINYINT(1)      NOT NULL DEFAULT 0,
  lock_reason                 VARCHAR(500)    NULL,
  history_paused              TINYINT(1)      NOT NULL DEFAULT 0,
  created_at                  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at                  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY users_email_uq (email),
  UNIQUE KEY users_username_normalized_uq (username_normalized),
  KEY users_enrollment_idx (enrollment_status, created_at),
  CONSTRAINT users_role_chk CHECK (role IN ('CUSTOMER', 'ADMIN')),
  CONSTRAINT users_enrollment_chk CHECK (enrollment_status IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED')),
  CONSTRAINT users_mfa_chk CHECK (mfa_failed_attempts >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE accounts (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id         BIGINT UNSIGNED NOT NULL,
  type            VARCHAR(32)     NOT NULL,
  name            VARCHAR(120)    NOT NULL,
  account_number  VARCHAR(32)     NOT NULL,
  routing_number  VARCHAR(9)      NOT NULL,
  balance         BIGINT          NOT NULL DEFAULT 0, -- cents, signed
  status          VARCHAR(16)     NOT NULL DEFAULT 'ACTIVE',
  apy_bps         INT             NULL,               -- basis points, e.g. 425 = 4.25%
  created_at      DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY accounts_number_uq (account_number),
  KEY accounts_user_idx (user_id, created_at),
  CONSTRAINT accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT accounts_status_chk CHECK (status IN ('ACTIVE', 'FROZEN', 'CLOSED')),
  CONSTRAINT accounts_balance_chk CHECK (balance BETWEEN -2147483648 AND 2147483647)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE transactions (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id        BIGINT UNSIGNED NOT NULL,
  amount            BIGINT          NOT NULL, -- cents, signed: positive credit, negative debit
  type              VARCHAR(24)     NOT NULL,
  category          VARCHAR(24)     NOT NULL,
  description       VARCHAR(255)    NOT NULL,
  counterparty      VARCHAR(190)    NULL,
  payment_method    VARCHAR(24)     NULL,
  status            VARCHAR(24)     NOT NULL DEFAULT 'COMPLETED',
  reference         VARCHAR(64)     NULL,     -- groups legs of one payment or transfer
  scheduled_for     DATETIME(6)     NULL,     -- UTC instant at which a scheduled payment posts
  approval_mode     VARCHAR(16)     NULL,     -- NORMAL | REAL_LIFE (historical rows may be NULL)
  schedule_reason   VARCHAR(500)    NULL,
  posting_error     VARCHAR(64)     NULL,
  posted_at         DATETIME(6)     NULL,
  balance_after     BIGINT          NULL,
  reviewed_by_id    BIGINT UNSIGNED NULL,
  reviewed_at       DATETIME(6)     NULL,
  is_history        TINYINT(1)      NOT NULL DEFAULT 0, -- generated demo activity (fictional)
  created_at        DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY transactions_account_idx (account_id, created_at),
  KEY transactions_reference_idx (reference),
  KEY transactions_status_idx (status, created_at),
  KEY transactions_due_idx (status, scheduled_for),
  CONSTRAINT transactions_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
  CONSTRAINT transactions_status_chk CHECK (status IN ('PENDING_APPROVAL', 'PROCESSING_APPROVAL', 'PROCESSING', 'COMPLETED', 'REJECTED', 'PENDING', 'FAILED')),
  CONSTRAINT transactions_mode_chk CHECK (approval_mode IS NULL OR approval_mode IN ('NORMAL', 'REAL_LIFE'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Server-side sessions. Only a SHA-256 hash of the cookie token is stored.
CREATE TABLE user_sessions (
  token_hash          CHAR(64)        NOT NULL,
  user_id             BIGINT UNSIGNED NOT NULL,
  admin_mode          VARCHAR(16)     NOT NULL DEFAULT 'NORMAL',
  csrf_token          CHAR(64)        NOT NULL,
  created_at          DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  last_activity_at    DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  absolute_expires_at DATETIME(6)     NOT NULL,
  PRIMARY KEY (token_hash),
  KEY user_sessions_user_idx (user_id),
  KEY user_sessions_expiry_idx (absolute_expires_at),
  CONSTRAINT user_sessions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT user_sessions_mode_chk CHECK (admin_mode IN ('NORMAL', 'REAL_LIFE'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Short-lived MFA challenge between password check and authenticator code.
CREATE TABLE auth_challenges (
  token_hash  CHAR(64)        NOT NULL,
  user_id     BIGINT UNSIGNED NOT NULL,
  stage       VARCHAR(8)      NOT NULL,
  expires_at  DATETIME(6)     NOT NULL,
  PRIMARY KEY (token_hash),
  KEY auth_challenges_expiry_idx (expires_at),
  CONSTRAINT auth_challenges_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT auth_challenges_stage_chk CHECK (stage IN ('setup', 'verify'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fixed-window rate limiter buckets (login and MFA). Keys are hashes; no raw IPs or identifiers.
CREATE TABLE rate_limits (
  bucket_key    CHAR(64)    NOT NULL,
  window_start  DATETIME(6) NOT NULL,
  hits          INT         NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only record of administrator actions (no secrets, no full account numbers).
CREATE TABLE admin_audit_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_id    BIGINT UNSIGNED NULL,
  action      VARCHAR(64)     NOT NULL,
  target      VARCHAR(190)    NULL,
  detail      VARCHAR(500)    NULL,
  created_at  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY admin_audit_created_idx (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
