-- FMB PHP schema, version 3: bill payment requests (port of the BillPayment model).
-- Forward-only and additive. Each request also creates one PENDING_APPROVAL payment transaction that shares
-- its confirmation number as the payment reference, so the existing approval queue reviews and posts it.

CREATE TABLE bill_payments (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id             BIGINT UNSIGNED NOT NULL,
  payee_id            BIGINT UNSIGNED NOT NULL,
  account_id          BIGINT UNSIGNED NOT NULL,
  amount              BIGINT          NOT NULL,           -- cents, positive
  scheduled_for       DATE            NOT NULL,           -- the date the customer asked for (informational)
  frequency           VARCHAR(12)     NOT NULL DEFAULT 'ONCE',
  memo                VARCHAR(500)    NULL,
  status              VARCHAR(24)     NOT NULL DEFAULT 'PENDING_APPROVAL',
  confirmation_number VARCHAR(40)     NOT NULL,
  created_at          DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY bill_payments_confirmation_uq (confirmation_number),
  KEY bill_payments_user_idx (user_id, created_at),
  CONSTRAINT bill_payments_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT bill_payments_payee_fk FOREIGN KEY (payee_id) REFERENCES bill_payees (id) ON DELETE CASCADE,
  CONSTRAINT bill_payments_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
  CONSTRAINT bill_payments_amount_chk CHECK (amount > 0),
  CONSTRAINT bill_payments_frequency_chk CHECK (frequency IN ('ONCE', 'MONTHLY'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
