<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Admin approval, rejection and due-posting for customer payments.
 *
 * Port of src/lib/payment-workflow.ts with the same state machine:
 *   PENDING_APPROVAL -> PROCESSING_APPROVAL -> (COMPLETED | PROCESSING)
 *   PROCESSING -> PROCESSING_APPROVAL -> COMPLETED                  (cron, when due)
 *
 * Concurrency: every mutation first locks the affected accounts in ascending id order
 * (SELECT ... FOR UPDATE), then re-reads and claims rows with status-guarded UPDATEs whose
 * affected-row counts must match. A second approval or a second worker therefore sees
 * no matching rows and changes nothing.
 */
final class Payments
{
    public const MODES = ['NORMAL', 'REAL_LIFE'];

    /** Reference prefixes for admin credits, which post on approval in both modes. */
    public static function isAdminCreditReference(?string $reference): bool
    {
        return $reference !== null && (bool) preg_match('/^admin(?:ach|wire)_/i', $reference);
    }

    /** Whether an approved row is scheduled (Real-life mode) rather than posted immediately. */
    public static function needsSchedule(array $row): bool
    {
        return !self::isAdminCreditReference($row['reference'] ?? null)
            && BusinessCalendar::timingPolicy($row['payment_method'] ?? null) !== null;
    }

    /**
     * Approve one payment group (by "ref:<reference>" or "id:<transaction id>").
     *
     * @return array{status:string,scheduled_for:?string}
     */
    public static function approve(int $actorId, string $key, string $date, string $reason, DateTimeImmutable $now, string $mode): array
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new PaymentException('invalid-mode');
        }
        return self::guarded(fn () => Db::transaction(function () use ($actorId, $key, $date, $reason, $now, $mode) {
            self::assertAdmin($actorId);
            [$where, $params] = self::groupWhere($key);
            $rows = self::lockGroup($where, $params, 'PENDING_APPROVAL');
            if ($rows === []) {
                throw new PaymentException('unavailable');
            }
            $scheduled = $mode === 'REAL_LIFE' && self::needsSchedule($rows[0]);
            $scheduledFor = null;
            if ($scheduled) {
                try {
                    $scheduledFor = BusinessCalendar::validatePostingDate($rows[0]['payment_method'], $date, $reason, $now);
                } catch (RuntimeException $e) {
                    throw new PaymentException('schedule', $e->getMessage());
                }
            }
            $claimed = Db::run(
                "UPDATE transactions SET status = 'PROCESSING_APPROVAL', reviewed_by_id = ?, reviewed_at = ?, approval_mode = ?
                 WHERE ({$where}) AND status = 'PENDING_APPROVAL'",
                [$actorId, self::sqlTime($now), $mode, ...$params]
            )->rowCount();
            if ($claimed !== count($rows)) {
                throw new PaymentException('unavailable');
            }
            if ($scheduledFor !== null) {
                self::validateAccounts($rows, true);
                Db::run(
                    "UPDATE transactions SET status = 'PROCESSING', scheduled_for = ?, schedule_reason = ?, posting_error = NULL
                     WHERE ({$where}) AND status = 'PROCESSING_APPROVAL'",
                    [self::sqlTime($scheduledFor), trim($reason) !== '' ? trim($reason) : null, ...$params]
                );
                if (($rows[0]['reference'] ?? null) !== null) {
                    // Original approvePayment: the bill payment moves to PROCESSING when it is scheduled.
                    Db::run("UPDATE bill_payments SET status = 'PROCESSING' WHERE confirmation_number = ? AND status = 'PENDING_APPROVAL'", [$rows[0]['reference']]);
                }
                return ['status' => 'scheduled', 'scheduled_for' => self::sqlTime($scheduledFor)];
            }
            self::applyPosting($rows, $now, true);
            return ['status' => 'approved', 'scheduled_for' => null];
        }));
    }

    /** Reject a pending group. Declines the whole group atomically. */
    public static function reject(int $actorId, string $key, DateTimeImmutable $now): string
    {
        return (string) self::guarded(fn () => Db::transaction(function () use ($actorId, $key, $now) {
            self::assertAdmin($actorId);
            [$where, $params] = self::groupWhere($key);
            $rows = self::lockGroup($where, $params, 'PENDING_APPROVAL');
            if ($rows === []) {
                throw new PaymentException('unavailable');
            }
            Db::run(
                "UPDATE transactions SET status = 'REJECTED', reviewed_by_id = ?, reviewed_at = ? WHERE ({$where}) AND status = 'PENDING_APPROVAL'",
                [$actorId, self::sqlTime($now), ...$params]
            );
            if (str_starts_with($key, 'ref:')) {
                // Original rejectPayment: the bill payment with this confirmation is CANCELED.
                Db::run("UPDATE bill_payments SET status = 'CANCELED' WHERE confirmation_number = ? AND status = 'PENDING_APPROVAL'", [substr($key, 4)]);
            }
            return 'rejected';
        }));
    }

    /**
     * Post every scheduled group whose posting time has arrived. Safe to run repeatedly and
     * concurrently: rows are claimed under account locks before any balance changes.
     *
     * @return list<array{key:string,status:string}>
     */
    public static function postDue(DateTimeImmutable $now): array
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $due = Db::all("SELECT id, reference FROM transactions WHERE status = 'PROCESSING' AND scheduled_for <= ? ORDER BY scheduled_for, id", [self::sqlTime($now)]);
        $keys = [];
        foreach ($due as $row) {
            $keys[$row['reference'] ? 'ref:' . $row['reference'] : 'id:' . $row['id']] = true;
        }
        $results = [];
        foreach (array_keys($keys) as $key) {
            $results[] = ['key' => $key, 'status' => self::postOneDue($key, $now)];
        }
        return $results;
    }

    private static function postOneDue(string $key, DateTimeImmutable $now): string
    {
        [$where, $params] = self::groupWhere($key);
        $dueWhere = "{$where} AND scheduled_for <= ?";
        $dueParams = [...$params, self::sqlTime($now)];
        for ($attempt = 1; ; $attempt++) {
            try {
                $posted = Db::transaction(function () use ($dueWhere, $dueParams, $now) {
                    $rows = self::lockGroup($dueWhere, $dueParams, 'PROCESSING');
                    if ($rows === []) {
                        return false;
                    }
                    $claimed = Db::run(
                        "UPDATE transactions SET status = 'PROCESSING_APPROVAL' WHERE ({$dueWhere}) AND status = 'PROCESSING'",
                        $dueParams
                    )->rowCount();
                    if ($claimed !== count($rows)) {
                        throw new PaymentException('unavailable');
                    }
                    self::applyPosting($rows, $now, false);
                    return true;
                });
                return $posted ? 'posted' : 'skipped';
            } catch (Throwable $e) {
                if (self::isDeadlock($e) && $attempt < 3) {
                    usleep(50_000 * $attempt);
                    continue;
                }
                $code = $e instanceof PaymentException && in_array($e->codeName, PaymentException::CODES, true) ? $e->codeName : 'posting-failed';
                if ($code === 'posting-failed') {
                    Logger::error('posting failed', ['key' => $key, 'error' => get_class($e)]);
                }
                Db::run("UPDATE transactions SET posting_error = ? WHERE ({$dueWhere}) AND status = 'PROCESSING'", [$code, ...$dueParams]);
                return $code;
            }
        }
    }

    /**
     * Locks the group's accounts (sorted), re-reads the group under those locks, and returns
     * rows whose status matches. Callers must run inside a transaction.
     *
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    private static function lockGroup(string $where, array $params, string $status): array
    {
        $candidates = Db::all("SELECT DISTINCT account_id FROM transactions WHERE ({$where}) AND status = ?", [...$params, $status]);
        $accountIds = array_map(static fn (array $r) => (int) $r['account_id'], $candidates);
        sort($accountIds);
        foreach ($accountIds as $accountId) {
            Db::run('SELECT id FROM accounts WHERE id = ? FOR UPDATE', [$accountId])->fetchAll();
        }
        return Db::all("SELECT * FROM transactions WHERE ({$where}) AND status = ? ORDER BY id FOR UPDATE", [...$params, $status]);
    }

    /**
     * Checks account status, enrollment, available funds (optionally net of reservations) and
     * balance bounds for the whole group. Returns the net delta per account.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<int,int>
     */
    private static function validateAccounts(array $rows, bool $reserve): array
    {
        $deltas = [];
        foreach ($rows as $row) {
            $deltas[(int) $row['account_id']] = ($deltas[(int) $row['account_id']] ?? 0) + (int) $row['amount'];
        }
        ksort($deltas);
        foreach ($deltas as $accountId => $delta) {
            $account = Db::one('SELECT a.id, a.balance, a.status, u.enrollment_status FROM accounts a
                JOIN users u ON u.id = a.user_id WHERE a.id = ?', [$accountId]);
            if ($account === null || $account['status'] !== 'ACTIVE') {
                throw new PaymentException('account');
            }
            if ($account['enrollment_status'] !== 'APPROVED') {
                throw new PaymentException('enrollment-pending');
            }
            if ($delta < 0) {
                // Outgoing-funds hold: every debit, immediate or scheduled, is refused. Credits are still accepted.
                AccountHolds::assertNotHeld($accountId);
            }
            $balance = (int) $account['balance'];
            $held = $reserve ? self::reservedCents($accountId) : 0;
            if ($delta < 0 && $balance - $held < -$delta) {
                throw new PaymentException('insufficient');
            }
            if (!Money::fitsBalance($balance + $delta)) {
                throw new PaymentException('balance-capacity');
            }
        }
        return $deltas;
    }

    /** Sum of outstanding debits held in PROCESSING (scheduled) status for an account, in cents. */
    public static function reservedCents(int $accountId): int
    {
        $row = Db::one("SELECT COALESCE(SUM(-amount), 0) AS held FROM transactions WHERE account_id = ? AND status = 'PROCESSING' AND amount < 0", [$accountId]);
        return (int) $row['held'];
    }

    /** Available balance = posted balance minus scheduled debits still held. */
    public static function availableCents(int $accountId): int
    {
        $row = Db::one('SELECT balance FROM accounts WHERE id = ?', [$accountId]);
        if ($row === null) {
            throw new RuntimeException('Account not found.');
        }
        return (int) $row['balance'] - self::reservedCents($accountId);
    }

    /** @param list<array<string,mixed>> $rows */
    private static function applyPosting(array $rows, DateTimeImmutable $now, bool $checkReservations): void
    {
        $deltas = self::validateAccounts($rows, $checkReservations);
        $postedAt = self::sqlTime($now);
        foreach ($deltas as $accountId => $delta) {
            Db::run('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$delta, $accountId]);
            $balanceAfter = (int) Db::one('SELECT balance FROM accounts WHERE id = ?', [$accountId])['balance'];
            foreach ($rows as $row) {
                if ((int) $row['account_id'] !== $accountId) {
                    continue;
                }
                Db::run("UPDATE transactions SET status = 'COMPLETED', balance_after = ?, posted_at = ?, posting_error = NULL WHERE id = ?", [
                    $balanceAfter, $postedAt, $row['id'],
                ]);
            }
        }
        $reference = $rows[0]['reference'] ?? null;
        if ($reference !== null && $reference !== '') {
            // Original applyPosting: a posted bill payment is COMPLETED.
            Db::run("UPDATE bill_payments SET status = 'COMPLETED' WHERE confirmation_number = ? AND status IN ('PENDING_APPROVAL', 'PROCESSING')", [$reference]);
        }
    }

    /** @return array{0:string,1:list<mixed>} */
    private static function groupWhere(string $key): array
    {
        if (str_starts_with($key, 'ref:') && strlen($key) > 4) {
            return ['reference = ?', [substr($key, 4)]];
        }
        if (str_starts_with($key, 'id:') && ctype_digit(substr($key, 3)) && strlen($key) > 3) {
            return ['id = ?', [(int) substr($key, 3)]];
        }
        throw new PaymentException('unavailable');
    }

    private static function assertAdmin(int $actorId): void
    {
        $actor = Db::one('SELECT role, enrollment_status, access_locked FROM users WHERE id = ?', [$actorId]);
        if ($actor === null || $actor['role'] !== 'ADMIN' || $actor['enrollment_status'] !== 'APPROVED' || (bool) $actor['access_locked']) {
            throw new PaymentException('unauthorized');
        }
    }

    private static function sqlTime(DateTimeImmutable $t): string
    {
        return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private static function isDeadlock(Throwable $e): bool
    {
        return $e instanceof PDOException && isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1213;
    }

    /** Converts PaymentException to a result code; rethrows anything unexpected. */
    private static function guarded(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PaymentException $e) {
            throw $e;
        } catch (Throwable $e) {
            Logger::error('payment operation failed', ['error' => get_class($e)]);
            throw new PaymentException('posting-failed');
        }
    }
}
