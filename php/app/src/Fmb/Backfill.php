<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use Fmb\History\Generator;
use Fmb\History\Service as HistoryService;
use Fmb\Logger;

/**
 * Backfill for existing customers (port of scripts/backfill-history.ts).
 *
 * Deliberate difference from the original: the original script REPLACED every user's transaction history.
 * This port never deletes activity. A customer who already has completed activity (including payments and
 * transfers they made) is reported and left unchanged. Only customers with no completed activity receive the
 * generated standard history, then the continuation to the present day. This makes the tool safe to re-run.
 *
 * Everything it adds is simulated and labelled as such (is_history = 1).
 */
final class Backfill
{
    /**
     * Dry run: what would happen, nothing written.
     *
     * @return list<array{email:string,role:string,status:string,summary:?array<string,mixed>}>
     */
    public static function plan(?string $emailFilter = null): array
    {
        $rows = [];
        foreach (self::users($emailFilter) as $user) {
            $hasActivity = self::hasActivity((int) $user['id']);
            $summary = null;
            if (!$hasActivity) {
                $summary = Generator::userHistory((string) $user['email'])['summary'];
            }
            $rows[] = [
                'email' => (string) $user['email'],
                'role' => (string) $user['role'],
                'status' => $hasActivity ? 'SKIP_HAS_ACTIVITY' : 'WOULD_ADD',
                'summary' => $summary,
            ];
        }
        return $rows;
    }

    /**
     * Applies the plan, one customer at a time. Each customer's opening history AND continuation run in one
     * transaction, so a customer's ledger is either complete or untouched. A failure is recorded for that
     * customer only (status FAILED, no details) and the run continues with the next customer.
     *
     * @return list<array{email:string,role:string,status:string,summary:?array<string,mixed>,continued:int}>
     */
    public static function apply(DateTimeImmutable $now, ?string $emailFilter = null): array
    {
        $rows = [];
        foreach (self::users($emailFilter) as $user) {
            $id = (int) $user['id'];
            $row = ['email' => (string) $user['email'], 'role' => (string) $user['role'], 'status' => 'NOT_ADDED', 'summary' => null, 'continued' => 0];
            try {
                Db::transaction(function () use ($id, $user, $now, &$row): void {
                    if (self::hasActivity($id)) {
                        $row['status'] = 'SKIP_HAS_ACTIVITY';
                        return;
                    }
                    if (HistoryService::includeHistory($id)) {
                        $row['status'] = 'ADDED';
                        $row['summary'] = Generator::userHistory((string) $user['email'])['summary'];
                        $row['continued'] = HistoryService::continueUser($id, $now->getTimestamp())['added'];
                    }
                });
            } catch (\Throwable) {
                // Generic on purpose: no customer data or SQL text in the report or the log.
                $row['status'] = 'FAILED';
                $row['summary'] = null;
                $row['continued'] = 0;
                Logger::error('history backfill failed for one customer', ['user_id' => $id]);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private static function users(?string $emailFilter): array
    {
        if ($emailFilter !== null && $emailFilter !== '') {
            return Db::all("SELECT id, email, role FROM users WHERE email = ? AND role = 'CUSTOMER' ORDER BY created_at, id", [strtolower($emailFilter)]);
        }
        return Db::all("SELECT id, email, role FROM users WHERE role = 'CUSTOMER' ORDER BY created_at, id");
    }

    private static function hasActivity(int $userId): bool
    {
        return Db::one(
            "SELECT t.id FROM transactions t JOIN accounts a ON a.id = t.account_id WHERE a.user_id = ? AND t.status = 'COMPLETED' LIMIT 1",
            [$userId]
        ) !== null;
    }
}
