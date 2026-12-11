-- Additive. An administrator's explicit choice to sign in with a password only, set by that administrator for their own
-- account (see AdminAccountMfa). Default 0 for every existing account, so existing MFA behaviour is unchanged.
-- Customers never have this set. Incomplete enrollment (mfa_enabled = 0 with this flag 0) is never treated as an opt-out.
ALTER TABLE users ADD COLUMN admin_mfa_optout TINYINT(1) NOT NULL DEFAULT 0 AFTER mfa_enabled;
