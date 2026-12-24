-- Additive. Outgoing-funds holds: an administrator can stop debits from an account while the customer can still
-- sign in and receive credits. Separate from the login lock (users.access_locked). No automatic expiry.
-- A hold is active while released_at IS NULL. Existing accounts have no holds, so existing behaviour is unchanged.
CREATE TABLE account_outgoing_holds (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id      BIGINT UNSIGNED NOT NULL,
  reason          VARCHAR(1000)   NOT NULL,            -- customer-visible reason, 1-1000 characters
  placed_by       BIGINT UNSIGNED NOT NULL,            -- administrator who placed the hold
  placed_at       DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  released_by     BIGINT UNSIGNED NULL,
  released_at     DATETIME(6)     NULL,
  release_remark  VARCHAR(1000)   NULL,                -- required when released
  PRIMARY KEY (id),
  KEY account_holds_active_idx (account_id, released_at),
  CONSTRAINT account_holds_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
