<?php

declare(strict_types=1);

namespace Fmb;

/**
 * Outgoing-funds holds. While an account has an active hold, every debit is refused at submission and again at final
 * approval or posting. Deposits and credits are still accepted, and the customer can still sign in.
 *
 * Callers check holds while they hold the account row lock (FOR UPDATE), so a hold placed concurrently is serialised
 * against the debit it would block.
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

    /** Customer-visible reason when any of the customer's accounts is held, otherwise null. */
    public static function customerNotice(int $userId): ?string
    {
        $row = Db::one(
            'SELECT h.reason FROM account_outgoing_holds h JOIN accounts a ON a.id = h.account_id
             WHERE a.user_id = ? AND h.released_at IS NULL ORDER BY h.id LIMIT 1',
            [$userId]
        );
        return $row === null ? null : (string) $row['reason'];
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
     * Places a hold on one account or on every existing account of the customer. Accounts that already have a hold are
     * left as they are. Requires the sensitive-admin step-up (password, plus a code when MFA is enabled).
     */
    public static function place(int $adminId, int $customerId, string $scope, int $accountId, string $reason, string $password, string $code): string
    {
        $reason = self::cleanText($reason);
        $length = mb_strlen($reason);
        if ($length < 1 || $length > self::REASON_MAX) {
            return 'hold-reason';
        }
        if ($scope !== 'single' && $scope !== 'all') {
            return 'hold-account';
        }
        $stepUp = AdminAdministrators::stepUp($adminId, $password, $code);
        if ($stepUp !== null) {
            return $stepUp;
        }
        return Db::transaction(function () use ($adminId, $customerId, $scope, $accountId, $reason): string {
            $ids = $scope === 'all'
                ? Db::all('SELECT id FROM accounts WHERE user_id = ? ORDER BY id FOR UPDATE', [$customerId])
                : Db::all('SELECT id FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE', [$accountId, $customerId]);
            if ($ids === []) {
                return 'hold-account';
            }
            $placed = [];
            foreach ($ids as $row) {
                $id = (int) $row['id'];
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

    /** Releases the active hold on one account. A remark is required. Requires the sensitive-admin step-up. */
    public static function release(int $adminId, int $customerId, int $accountId, string $remark, string $password, string $code): string
    {
        $remark = self::cleanText($remark);
        $length = mb_strlen($remark);
        if ($length < 1 || $length > self::REMARK_MAX) {
            return 'hold-remark';
        }
        $stepUp = AdminAdministrators::stepUp($adminId, $password, $code);
        if ($stepUp !== null) {
            return $stepUp;
        }
        return Db::transaction(function () use ($adminId, $customerId, $accountId, $remark): string {
            $owned = Db::one('SELECT id FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE', [$accountId, $customerId]);
            if ($owned === null) {
                return 'hold-account';
            }
            $released = Db::run(
                'UPDATE account_outgoing_holds SET released_by = ?, released_at = CURRENT_TIMESTAMP(6), release_remark = ?
                 WHERE account_id = ? AND released_at IS NULL',
                [$adminId, $remark, $accountId]
            )->rowCount();
            if ($released < 1) {
                return 'hold-unavailable';
            }
            self::audit($adminId, 'account.release', 'account:' . $accountId, 'released=' . $released . ' remark_length=' . mb_strlen($remark));
            return 'hold-released';
        });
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
