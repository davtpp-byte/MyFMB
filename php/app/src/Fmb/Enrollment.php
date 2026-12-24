<?php
declare(strict_types=1);

namespace Fmb;

use Fmb\History\Service as HistoryService;

/**
 * Port of reviewEnrollment() in src/lib/review-service.ts.
 * Approve sets the enrollment to APPROVED first (guarded by a conditional update so a decision is taken once),
 * then optionally applies the generated history. A history failure is reported without undoing the approval,
 * exactly as the original does. Reject marks the enrollment and its pending customer transactions as rejected.
 */
final class Enrollment
{
    /** @return string a fixed notice code (never free text) */
    public static function review(int $actorId, int $userId, string $decision, string $historyChoice, \DateTimeImmutable $now): string
    {
        if ($userId <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
            return 'enrollment-unavailable';
        }
        if ($decision === 'approve' && !in_array($historyChoice, ['include', 'none'], true)) {
            return 'enrollment-history-choice';
        }
        $when = $now->format('Y-m-d H:i:s.u');
        if ($decision === 'approve') {
            $updated = Db::run(
                "UPDATE users SET enrollment_status = 'APPROVED', enrollment_reviewed_by_id = ?, enrollment_reviewed_at = ? WHERE id = ? AND role = 'CUSTOMER' AND enrollment_status = 'PENDING_APPROVAL'",
                [$actorId, $when, $userId]
            )->rowCount();
            if ($updated !== 1) {
                return 'enrollment-unavailable';
            }
            if ($historyChoice === 'include') {
                try {
                    HistoryService::includeHistory($userId);
                } catch (\Throwable $e) {
                    Logger::error('history provisioning failed for approved enrollment', ['user_id' => $userId]);
                    return 'enrollment-history-error';
                }
                return 'enrollment-approved-history';
            }
            return 'enrollment-approved';
        }

        return Db::transaction(function () use ($actorId, $userId, $when): string {
            $updated = Db::run(
                "UPDATE users SET enrollment_status = 'REJECTED', enrollment_reviewed_by_id = ?, enrollment_reviewed_at = ? WHERE id = ? AND role = 'CUSTOMER' AND enrollment_status = 'PENDING_APPROVAL'",
                [$actorId, $when, $userId]
            )->rowCount();
            if ($updated !== 1) {
                return 'enrollment-unavailable';
            }
            Db::run(
                "UPDATE transactions t JOIN accounts a ON a.id = t.account_id SET t.status = 'REJECTED', t.reviewed_by_id = ?, t.reviewed_at = ?
                 WHERE a.user_id = ? AND t.status = 'PENDING_APPROVAL'",
                [$actorId, $when, $userId]
            );
            return 'enrollment-rejected';
        });
    }
}
