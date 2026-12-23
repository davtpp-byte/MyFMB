<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use Fmb\History\Service as HistoryService;
use Throwable;

/**
 * Administrator customer operations, ported from src/lib/admin-actions.ts:
 * adminEnrollCustomerAction, adminResetAuthenticatorAction and adminDeleteActivityAction.
 * Each returns a fixed notice code (never free text). Callers check the administrator, CSRF and confirmation first.
 */
final class AdminOps
{
    /** Same rule as the original validateUsername: 3–32 letters, numbers, periods, underscores or hyphens; no @. */
    public static function usernameError(string $raw): ?string
    {
        $username = trim($raw);
        $len = strlen($username);
        if ($username === '' || str_contains($username, '@') || $len < 3 || $len > 32) {
            return 'enroll-invalid-username';
        }
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$/', $username)) {
            return 'enroll-invalid-username';
        }
        if (in_array(strtolower($username), Settings::RESERVED_USERNAMES, true)) {
            return 'enroll-username-exists';
        }
        return null;
    }

    /**
     * Creates an approved customer with two starter accounts, optionally with generated history.
     * @param array{firstName:string,lastName:string,email:string,username:string,phone:string,password:string,historyChoice:string} $in
     */
    public static function enrollCustomer(int $adminId, array $in, DateTimeImmutable $now): string
    {
        $first = trim($in['firstName']);
        $last = trim($in['lastName']);
        $email = strtolower(trim($in['email']));
        $phone = trim($in['phone']);
        if ($first === '' || $last === '' || $email === '' || !preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email)) {
            return 'enroll-error';
        }
        $usernameError = self::usernameError($in['username']);
        if ($usernameError !== null) {
            return $usernameError;
        }
        if (strlen($in['password']) < 8) {
            return 'enroll-error';
        }
        if (!in_array($in['historyChoice'], ['include', 'none'], true)) {
            return 'enrollment-history-choice';
        }
        if (Db::one('SELECT id FROM users WHERE email = ?', [$email]) !== null) {
            return 'enroll-email-exists';
        }
        $username = trim($in['username']);
        if (Db::one('SELECT id FROM users WHERE username_normalized = ?', [strtolower($username)]) !== null) {
            return 'enroll-username-exists';
        }

        $when = $now->format('Y-m-d H:i:s.u');
        try {
            $userId = Db::transaction(function () use ($adminId, $first, $last, $email, $phone, $username, $in, $when): int {
                Db::run(
                    "INSERT INTO users (email, username, username_normalized, password_hash, first_name, last_name, phone, role,
                                        enrollment_status, enrollment_reviewed_by_id, enrollment_reviewed_at, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'CUSTOMER', 'APPROVED', ?, ?, ?)",
                    [$email, $username, strtolower($username), password_hash($in['password'], PASSWORD_DEFAULT),
                     $first, $last, $phone === '' ? null : $phone, $adminId, $when, $when]
                );
                $id = (int) Db::pdo()->lastInsertId();
                $suffix = random_int(100000, 999999);
                Db::run(
                    'INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status, apy_bps, created_at)
                     VALUES (?, ?, ?, ?, ?, 0, ?, NULL, ?)',
                    [$id, 'CHECKING', 'Everyday Checking', '1847' . $suffix . '14', Products::ROUTING_NUMBER, 'ACTIVE', $when]
                );
                Db::run(
                    'INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status, apy_bps, created_at)
                     VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)',
                    [$id, 'SAVINGS', 'High-Yield Savings', '1847' . $suffix . '22', Products::ROUTING_NUMBER, 'ACTIVE', 425, $when]
                );
                return $id;
            });
        } catch (Throwable $e) {
            Logger::error('admin enrollment failed', ['admin_id' => $adminId]);
            return 'enroll-error';
        }

        if ($in['historyChoice'] === 'include') {
            try {
                HistoryService::includeHistory($userId);
            } catch (Throwable $e) {
                Logger::error('history provisioning failed for admin-enrolled customer', ['user_id' => $userId]);
                return 'enrollment-history-error';
            }
            return 'enrollment-approved-history';
        }
        return 'enrollment-approved';
    }

    /** Clears the authenticator of an approved, enrolled customer so they set up a new one at next sign-in. */
    public static function resetAuthenticator(int $userId): string
    {
        $updated = Db::run(
            "UPDATE users SET mfa_enabled = 0, totp_secret_encrypted = NULL, totp_last_used_step = NULL,
                    mfa_pending_secret_encrypted = NULL, mfa_pending_expires_at = NULL, mfa_failed_attempts = 0, mfa_locked_until = NULL
             WHERE id = ? AND role = 'CUSTOMER' AND enrollment_status = 'APPROVED' AND mfa_enabled = 1",
            [$userId]
        )->rowCount();
        return $updated === 1 ? 'authenticator-reset' : 'authenticator-unavailable';
    }

    /** Largest number of entries one bulk delete may remove (the list shows at most 75 rows). */
    public const ACTIVITY_BATCH_LIMIT = 100;

    /**
     * Validates a posted selection: a nonempty list of 1..100 distinct positive integer IDs, each a plain decimal string.
     *
     * @return list<int>|null null when the selection is malformed
     */
    public static function parseActivitySelection(mixed $raw): ?array
    {
        if (!is_array($raw) || $raw === [] || count($raw) > self::ACTIVITY_BATCH_LIMIT) {
            return null;
        }
        $ids = [];
        foreach ($raw as $value) {
            if (!is_string($value) || preg_match('/^[1-9][0-9]{0,17}$/', $value) !== 1) {
                return null;
            }
            $ids[] = (int) $value;
        }
        return count(array_unique($ids)) === count($ids) ? $ids : null;
    }

    /**
     * Only references produced by the transfer, Quick Pay, money request and bill pay generators link entries:
     * trf_ and pay_ and req_ followed by 16 hex characters, and BP_ followed by 12 hex characters.
     */
    public static function isLinkedReference(?string $reference): bool
    {
        return $reference !== null
            && preg_match('/^(trf_[0-9a-f]{16}|pay_[0-9a-f]{16}|req_[0-9a-f]{16}|BP_[0-9A-F]{12})$/i', $reference) === 1;
    }

    /**
     * Deletes the selected entries of one account as a single all-or-nothing operation.
     *
     * Any selected entry that is missing, belongs to another account, or whose linked counterpart changed while the
     * operation waited for locks refuses the whole batch and changes nothing. Linked counterparts (same legitimate
     * reference) are removed with their selected entry. Accounts are locked in ascending ID order, every affected
     * account's balances are rebuilt once, and one audit event records the batch in the same transaction.
     *
     * @param list<int> $ids
     */
    public static function deleteActivities(int $actorId, int $customerId, int $accountId, array $ids): string
    {
        if ($ids === [] || count($ids) > self::ACTIVITY_BATCH_LIMIT || $accountId <= 0 || $customerId <= 0) {
            return 'activity-unavailable';
        }
        try {
            Db::transaction(function () use ($actorId, $customerId, $accountId, $ids): void {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $probe = Db::all("SELECT id, account_id, reference FROM transactions WHERE id IN ({$marks})", $ids);
                if (count($probe) !== count($ids)) {
                    throw new \RuntimeException('activity-unavailable');
                }
                $refs = self::linkedRefs($probe);
                $accountIds = [$accountId];
                foreach ($probe as $row) {
                    $accountIds[] = (int) $row['account_id'];
                }
                foreach (self::closureRows($refs, false) as $row) {
                    $accountIds[] = (int) $row['account_id'];
                }
                $accountIds = array_values(array_unique($accountIds));
                sort($accountIds);
                foreach ($accountIds as $lockId) {
                    Db::run('SELECT id FROM accounts WHERE id = ? FOR UPDATE', [$lockId])->fetchAll();
                }

                // The account must belong to the customer whose page the administrator is working on. Checked under
                // the account lock, so the ownership cannot change between the check and the delete.
                $owner = Db::one('SELECT user_id FROM accounts WHERE id = ? FOR UPDATE', [$accountId]);
                if ($owner === null || (int) $owner['user_id'] !== $customerId) {
                    throw new \RuntimeException('activity-unavailable');
                }

                // Re-read under the locks. A row that changed since the probe makes the whole batch stale.
                $selected = Db::all("SELECT id, account_id, reference FROM transactions WHERE id IN ({$marks}) ORDER BY id FOR UPDATE", $ids);
                if (count($selected) !== count($ids)) {
                    throw new \RuntimeException('activity-unavailable');
                }
                foreach ($selected as $row) {
                    if ((int) $row['account_id'] !== $accountId) {
                        throw new \RuntimeException('activity-unavailable');
                    }
                }
                $refs = self::linkedRefs($selected);
                $rows = self::closureRows($refs, true);
                $closureAccounts = array_map(static fn (array $r): int => (int) $r['account_id'], $rows);
                $closureAccounts[] = $accountId;
                foreach ($selected as $row) {
                    $closureAccounts[] = (int) $row['account_id'];
                }
                if (array_diff($closureAccounts, $accountIds) !== []) {
                    // The linked set now reaches an account that was not locked: refuse rather than lock out of order.
                    throw new \RuntimeException('activity-unavailable');
                }

                $deleteIds = array_values(array_unique(array_merge($ids, array_map(static fn (array $r): int => (int) $r['id'], $rows))));
                sort($deleteIds);
                $deleteMarks = implode(',', array_fill(0, count($deleteIds), '?'));
                Db::run("DELETE FROM transactions WHERE id IN ({$deleteMarks})", $deleteIds);

                $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s.u');
                foreach ($refs as $reference) {
                    Db::run("UPDATE bill_payments SET status = 'CANCELED' WHERE confirmation_number = ? AND status <> 'COMPLETED'", [$reference]);
                    Db::run("UPDATE money_requests SET status = 'CANCELED', updated_at = ? WHERE reference = ? AND status IN ('OPEN', 'PENDING_APPROVAL')", [$now, $reference]);
                }
                $rebuilt = array_values(array_unique(array_merge(
                    array_map(static fn (array $r): int => (int) $r['account_id'], $selected),
                    array_map(static fn (array $r): int => (int) $r['account_id'], $rows)
                )));
                sort($rebuilt);
                foreach ($rebuilt as $rebuildId) {
                    self::rebuildLedger($rebuildId);
                }
                self::auditBatch($actorId, $accountId, $ids, $deleteIds, $rebuilt);
            });
        } catch (\RuntimeException $e) {
            return 'activity-unavailable';
        } catch (Throwable $e) {
            Logger::error('admin activity delete failed', ['account_id' => $accountId, 'count' => count($ids)]);
            return 'error';
        }
        return 'activity-deleted';
    }

    /** @param list<array{id:mixed,account_id:mixed,reference:mixed}> $rows @return list<string> distinct legitimate references */
    private static function linkedRefs(array $rows): array
    {
        $refs = [];
        foreach ($rows as $row) {
            $reference = $row['reference'] === null ? null : (string) $row['reference'];
            if (self::isLinkedReference($reference)) {
                $refs[$reference] = $reference;
            }
        }
        return array_values($refs);
    }

    /** @param list<string> $refs @return list<array{id:int,account_id:int}> */
    private static function closureRows(array $refs, bool $lock): array
    {
        $rows = [];
        foreach ($refs as $reference) {
            $sql = 'SELECT id, account_id FROM transactions WHERE reference = ? ORDER BY id' . ($lock ? ' FOR UPDATE' : '');
            foreach (Db::all($sql, [$reference]) as $row) {
                $rows[(int) $row['id']] = ['id' => (int) $row['id'], 'account_id' => (int) $row['account_id']];
            }
        }
        return array_values($rows);
    }

    /**
     * One audit event per line, written in the same transaction. Each list is split so no row exceeds the
     * 500-character detail column of admin_audit_events.
     *
     * @param list<int> $selectedIds
     * @param list<int> $deleteIds
     * @param list<int> $accountIds
     */
    private static function auditBatch(int $actorId, int $accountId, array $selectedIds, array $deleteIds, array $accountIds): void
    {
        $linked = array_values(array_diff($deleteIds, $selectedIds));
        $lines = ['bulk delete account=' . $accountId . ' selected=' . count($selectedIds) . ' deleted=' . count($deleteIds)];
        foreach ([['accounts', $accountIds], ['selected', $selectedIds], ['linked', $linked]] as [$label, $list]) {
            foreach (self::auditChunks((string) $label, $list) as $line) {
                $lines[] = $line;
            }
        }
        $target = substr('account:' . $accountId, 0, 190);
        foreach ($lines as $line) {
            Db::run(
                'INSERT INTO admin_audit_events (actor_id, action, target, detail) VALUES (?, ?, ?, ?)',
                [$actorId, 'activity.delete', $target, substr($line, 0, 500)]
            );
        }
    }

    /** @param list<int> $values @return list<string> */
    private static function auditChunks(string $label, array $values): array
    {
        if ($values === []) {
            return [];
        }
        $lines = [];
        $current = $label . ': ';
        $empty = true;
        foreach ($values as $value) {
            $piece = ($empty ? '' : ',') . $value;
            if (!$empty && strlen($current) + strlen($piece) > 400) {
                $lines[] = $current;
                $current = $label . ': ' . $value;
            } else {
                $current .= $piece;
            }
            $empty = false;
        }
        $lines[] = $current;
        return $lines;
    }

    /** Original rebuildAccountLedger: running balance over completed entries in date order, then the account balance. */
    private static function rebuildLedger(int $accountId): void
    {
        $rows = Db::all(
            "SELECT id, amount FROM transactions WHERE account_id = ? AND status = 'COMPLETED' ORDER BY created_at ASC, id ASC",
            [$accountId]
        );
        $balance = 0;
        foreach ($rows as $row) {
            $balance += (int) $row['amount'];
            Db::run('UPDATE transactions SET balance_after = ? WHERE id = ?', [$balance, $row['id']]);
        }
        Db::run('UPDATE accounts SET balance = ? WHERE id = ?', [$balance, $accountId]);
    }
}
