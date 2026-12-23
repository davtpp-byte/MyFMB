<?php

declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Outgoing-funds holds. While an account has an active hold, every debit is refused at submission and again at final
 * approval or posting. Deposits and credits are still accepted, and the customer can still sign in.
 *
 * Callers check holds while they hold the account row lock (FOR UPDATE), so a hold placed concurrently is serialised
 * against the debit it would block. Every change to a hold also locks the acting administrator's row and re-checks
 * eligibility and any temporary MFA lockout inside the same transaction.
 */
final class AccountHolds
{
    public const REASON_MAX = 1000;
    public const REMARK_MAX = 1000;

    /** Posting error recorded on a scheduled debit that is not paid while held. Fixed text; no customer detail. */
    public const POSTING_ERROR = 'account-held';

    /** @return array{id:int,reason:string}|null the active hold of this account, if any */
    public static function activeHold(int $accountId): ?array
    {
        $row = Db::one(
            'SELECT id, reason FROM account_outgoing_holds WHERE account_id = ? AND released_at IS NULL ORDER BY id LIMIT 1',
            [$accountId]
        );
        return $row === null ? null : ['id' => (int) $row['id'], 'reason' => (string) $row['reason']];
    }

    /** Refuses a debit from a held account. Callers hold the account lock. */
    public static function assertNotHeld(int $accountId): void
    {
        if (self::activeHold($accountId) !== null) {
            throw new PaymentException('account-held');
        }
    }

    /**
     * Every active hold on the customer's accounts, each with the account it applies to and its own reason. A customer
     * with two held accounts sees both reasons.
     *
     * @return list<array{account_id:int,name:string,last4:string,reason:string}>
     */
    public static function customerNotices(int $userId): array
    {
        $rows = Db::all(
            'SELECT a.id, a.name, a.account_number, h.reason FROM account_outgoing_holds h JOIN accounts a ON a.id = h.account_id
             WHERE a.user_id = ? AND h.released_at IS NULL ORDER BY a.id, h.id',
            [$userId]
        );
        return array_map(static fn (array $r): array => [
            'account_id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'last4' => substr((string) $r['account_number'], -4),
            'reason' => (string) $r['reason'],
        ], $rows);
    }

    /**
     * Existing accounts of a customer with their active hold, for the admin preview.
     *
     * @return list<array{id:int,name:string,account_number:string,held:bool}>
     */
    public static function accountsFor(int $customerId): array
    {
        $rows = Db::all(
            'SELECT a.id, a.name, a.account_number,
                    EXISTS (SELECT 1 FROM account_outgoing_holds h WHERE h.account_id = a.id AND h.released_at IS NULL) AS held
             FROM accounts a WHERE a.user_id = ? ORDER BY a.id',
            [$customerId]
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'account_number' => (string) $r['account_number'],
            'held' => (bool) $r['held'],
        ], $rows);
    }

    /**
     * Scheduled debits on the account whose posting time has already passed and that are still held in PROCESSING.
     * Releasing the hold lets them post at the next posting run, so the administrator must acknowledge them.
     *
     * @return list<array{id:int,amount:int,scheduled_for:string}>
     */
    public static function overdueDebits(int $accountId, ?DateTimeImmutable $now = null): array
    {
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        $rows = Db::all(
            "SELECT id, amount, scheduled_for FROM transactions
             WHERE account_id = ? AND status = 'PROCESSING' AND amount < 0 AND scheduled_for <= ? ORDER BY id",
            [$accountId, $now->format('Y-m-d H:i:s.u')]
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'amount' => (int) $r['amount'],
            'scheduled_for' => (string) $r['scheduled_for'],
        ], $rows);
    }

    /** Canonical text for a set of ids: the same set always gives the same text, in id order. */
    public static function fingerprint(array $ids): string
    {
        $ids = array_map('intval', $ids);
        sort($ids);
        return implode(',', $ids);
    }

    /**
     * Places a hold on one account or on every existing account of the customer. Accounts that already have a hold are
     * left as they are. For the "all" scope, $accountSet must equal the displayed account ids (the fingerprint of the
     * customer's accounts at the time of the preview); otherwise nothing is placed and the preview must be confirmed
     * again. Requires the sensitive-admin step-up (password, plus a code when MFA is enabled).
     */
    public static function place(int $adminId, int $customerId, string $scope, int $accountId, string $reason, string $password, string $code, string $accountSet = ''): string
    {
        $reason = self::cleanText($reason);
        $length = mb_strlen($reason);
        if ($length < 1 || $length > self::REASON_MAX) {
            return 'hold-reason';
        }
        if ($scope !== 'single' && $scope !== 'all') {
            return 'hold-account';
        }
        return Db::transaction(function () use ($adminId, $customerId, $scope, $accountId, $reason, $password, $code, $accountSet): string {
            $gate = self::administratorGate($adminId, $password, $code);
            if ($gate !== null) {
                return $gate;
            }
            $ids = $scope === 'all'
                ? Db::all('SELECT id FROM accounts WHERE user_id = ? ORDER BY id FOR UPDATE', [$customerId])
                : Db::all('SELECT id FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE', [$accountId, $customerId]);
            if ($ids === []) {
                return 'hold-account';
            }
            $current = array_map(static fn (array $r): int => (int) $r['id'], $ids);
            if ($scope === 'all' && self::fingerprint($current) !== self::fingerprint(self::parseIds($accountSet))) {
                self::audit($adminId, 'account.hold.refused', 'user:' . $customerId, 'scope=all reason=account-set-changed');
                return 'hold-accounts-changed';
            }
            $placed = [];
            foreach ($current as $id) {
                if (self::activeHold($id) !== null) {
                    continue;
                }
                Db::run('INSERT INTO account_outgoing_holds (account_id, reason, placed_by) VALUES (?, ?, ?)', [$id, $reason, $adminId]);
                $placed[] = $id;
            }
            self::audit($adminId, 'account.hold', 'user:' . $customerId, 'scope=' . $scope . ' placed=' . implode(',', $placed) . ' reason_length=' . mb_strlen($reason));
            return 'hold-placed';
        });
    }

    /**
     * Releases the active hold on one account. A remark is required. If scheduled debits on the account are overdue,
     * the administrator must acknowledge exactly that set ($overdueSet, the displayed ids, and $overdueAck true);
     * otherwise nothing is released. Requires the sensitive-admin step-up.
     */
    public static function release(int $adminId, int $customerId, int $accountId, string $remark, string $password, string $code, string $overdueSet = '', bool $overdueAck = false, ?DateTimeImmutable $now = null): string
    {
        $remark = self::cleanText($remark);
        $length = mb_strlen($remark);
        if ($length < 1 || $length > self::REMARK_MAX) {
            return 'hold-remark';
        }
        return Db::transaction(function () use ($adminId, $customerId, $accountId, $remark, $password, $code, $overdueSet, $overdueAck, $now): string {
            $gate = self::administratorGate($adminId, $password, $code);
            if ($gate !== null) {
                return $gate;
            }
            $owned = Db::one('SELECT id FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE', [$accountId, $customerId]);
            if ($owned === null) {
                return 'hold-account';
            }
            $overdue = self::overdueDebits($accountId, $now);
            if ($overdue !== []) {
                $displayed = self::fingerprint(self::parseIds($overdueSet));
                if (!$overdueAck || $displayed !== self::fingerprint(array_column($overdue, 'id'))) {
                    self::audit($adminId, 'account.release.refused', 'account:' . $accountId, 'reason=overdue-not-acknowledged count=' . count($overdue));
                    return 'hold-overdue-ack';
                }
            }
            $released = Db::run(
                'UPDATE account_outgoing_holds SET released_by = ?, released_at = CURRENT_TIMESTAMP(6), release_remark = ?
                 WHERE account_id = ? AND released_at IS NULL',
                [$adminId, $remark, $accountId]
            )->rowCount();
            if ($released < 1) {
                return 'hold-unavailable';
            }
            self::audit($adminId, 'account.release', 'account:' . $accountId, 'released=' . $released . ' overdue_acknowledged=' . count($overdue) . ' remark_length=' . mb_strlen($remark));
            return 'hold-released';
        });
    }

    /**
     * Locks the acting administrator's row and re-checks, inside the caller's transaction, that the administrator is
     * still an approved, unlocked administrator with MFA enrolled or explicitly opted out, is not under a temporary MFA
     * lockout, and passes the sensitive-admin step-up. Returns a notice code, or null when the change may proceed.
     */
    private static function administratorGate(int $adminId, string $password, string $code): ?string
    {
        $row = Db::one(
            'SELECT id, role, enrollment_status, access_locked, mfa_enabled, admin_mfa_optout, mfa_locked_until
             FROM users WHERE id = ? FOR UPDATE',
            [$adminId]
        );
        if ($row === null || !AdminAdministrators::isUsable($row)) {
            return 'hold-admin-ineligible';
        }
        if ($row['mfa_locked_until'] !== null && Db::ts((string) $row['mfa_locked_until']) > time()) {
            return 'hold-admin-locked';
        }
        return AdminAdministrators::stepUp($adminId, $password, $code);
    }

    /** @return list<int> positive integer ids from a comma-separated list; anything else is ignored */
    private static function parseIds(string $text): array
    {
        $ids = [];
        foreach (explode(',', $text) as $part) {
            $part = trim($part);
            if (preg_match('/^[1-9][0-9]{0,17}$/', $part) === 1) {
                $ids[] = (int) $part;
            }
        }
        return $ids;
    }

    /** Trims and collapses whitespace. Output is escaped where it is rendered. */
    public static function cleanText(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function audit(int $actorId, string $action, string $target, string $detail): void
    {
        Db::run(
            'INSERT INTO admin_audit_events (actor_id, action, target, detail) VALUES (?, ?, ?, ?)',
            [$actorId, $action, substr($target, 0, 190), substr($detail, 0, 500)]
        );
    }
}
