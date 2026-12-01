<?php
declare(strict_types=1);

namespace Fmb;

use DateTimeImmutable;
use Fmb\History\Generator;
use Fmb\History\ProductHistory;
use PDOException;
use RuntimeException;

/**
 * Product applications: port of applyProductAction (src/lib/actions.ts) and reviewProductApplication
 * (src/lib/review-service.ts).
 *
 * Cards are issued here: an approved debit-card application creates a DEBIT card on the chosen checking
 * account, and an approved credit-card application creates a CREDIT account with its card. There is no other
 * card issuance path in the original application.
 *
 * Approval is guarded so a decision is taken once. Generated product history is applied only when the
 * administrator chooses it, and a history failure is reported without undoing the approval (as in the original).
 */
final class ProductApplications
{
    /** @return array{id:int} */
    public static function apply(int $userId, string $productCode, string $nickname, string $linkedAccountId): array
    {
        $product = Products::byCode($productCode);
        if ($product === null) {
            throw new PaymentException('product-unavailable');
        }
        $nickname = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $nickname)), 0, 40);
        $nickname = $nickname === '' ? null : $nickname;
        $linked = null;
        if ($product['kind'] === 'DEBIT_CARD') {
            if (!ctype_digit($linkedAccountId)) {
                throw new PaymentException('debit-account-required');
            }
            $linked = Db::one(
                "SELECT id, type FROM accounts WHERE id = ? AND user_id = ? AND status = 'ACTIVE'",
                [(int) $linkedAccountId, $userId]
            );
            if ($linked === null || !Products::isCheckingLikeType((string) $linked['type'])) {
                throw new PaymentException('debit-account');
            }
            $existing = Db::one(
                "SELECT id FROM cards WHERE account_id = ? AND kind = 'DEBIT' AND status <> 'CLOSED' LIMIT 1",
                [(int) $linked['id']]
            );
            if ($existing !== null) {
                throw new PaymentException('debit-exists');
            }
        }
        $pendingSql = "SELECT id FROM product_applications WHERE user_id = ? AND product_code = ? AND status = 'PENDING_APPROVAL'";
        $pendingParams = [$userId, $product['code']];
        if ($product['kind'] === 'DEBIT_CARD') {
            $pendingSql .= ' AND linked_account_id = ?';
            $pendingParams[] = (int) $linked['id'];
        }
        if (Db::one($pendingSql . ' LIMIT 1', $pendingParams) !== null) {
            throw new PaymentException('product-pending');
        }
        Db::run(
            "INSERT INTO product_applications (user_id, kind, product_code, status, linked_account_id, nickname) VALUES (?, ?, ?, 'PENDING_APPROVAL', ?, ?)",
            [$userId, $product['kind'], $product['code'], $linked !== null ? (int) $linked['id'] : null, $nickname]
        );
        return ['id' => (int) Db::pdo()->lastInsertId()];
    }

    /**
     * Approve or reject one application.
     *
     * @return string notice code
     */
    public static function review(int $actorId, int $applicationId, string $decision, string $historyChoice, DateTimeImmutable $now): string
    {
        if ($applicationId <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
            return 'product-unavailable';
        }
        $application = Db::one(
            "SELECT pa.*, u.email, u.enrollment_status FROM product_applications pa JOIN users u ON u.id = pa.user_id
             WHERE pa.id = ? AND pa.status = 'PENDING_APPROVAL'",
            [$applicationId]
        );
        if ($application === null) {
            return 'product-unavailable';
        }
        if ($application['enrollment_status'] !== 'APPROVED') {
            return 'enrollment-pending';
        }
        $product = Products::byCode((string) $application['product_code']);
        if ($product === null) {
            return 'product-unavailable';
        }
        $when = $now->format('Y-m-d H:i:s.u');
        if ($decision === 'reject') {
            $updated = Db::run(
                "UPDATE product_applications SET status = 'REJECTED', reviewed_by_id = ?, reviewed_at = ? WHERE id = ? AND status = 'PENDING_APPROVAL'",
                [$actorId, $when, $applicationId]
            )->rowCount();
            return $updated === 1 ? 'product-rejected' : 'product-unavailable';
        }
        $needsChoice = $product['kind'] === 'ACCOUNT' || $product['kind'] === 'CREDIT_CARD';
        if ($needsChoice && !in_array($historyChoice, ['include', 'none'], true)) {
            return 'product-history-choice';
        }

        try {
            $ids = Db::transaction(function () use ($actorId, $application, $product, $when, $now): array {
                $claimed = Db::run(
                    "UPDATE product_applications SET status = 'APPROVED', reviewed_by_id = ?, reviewed_at = ? WHERE id = ? AND status = 'PENDING_APPROVAL'",
                    [$actorId, $when, (int) $application['id']]
                )->rowCount();
                if ($claimed !== 1) {
                    throw new RuntimeException('ALREADY_REVIEWED');
                }
                if ($product['kind'] === 'DEBIT_CARD') {
                    $linked = Db::one(
                        "SELECT id, type FROM accounts WHERE id = ? AND user_id = ? AND status = 'ACTIVE' FOR UPDATE",
                        [(int) $application['linked_account_id'], (int) $application['user_id']]
                    );
                    if ($linked === null || !Products::isCheckingLikeType((string) $linked['type'])) {
                        throw new RuntimeException('ACCOUNT_UNAVAILABLE');
                    }
                    if (Db::one("SELECT id FROM cards WHERE account_id = ? AND kind = 'DEBIT' AND status <> 'CLOSED' LIMIT 1", [(int) $linked['id']]) !== null) {
                        throw new RuntimeException('CARD_EXISTS');
                    }
                    Db::run(
                        "INSERT INTO cards (account_id, last4, brand, kind, status, daily_limit) VALUES (?, ?, 'Visa', 'DEBIT', 'ACTIVE', ?)",
                        [(int) $linked['id'], Products::cardLast4((string) $application['email'], $product['code'] . ':' . $linked['id']), (int) ($product['dailyLimit'] ?? 50_000)]
                    );
                    return ['account' => null, 'card' => (int) Db::pdo()->lastInsertId()];
                }

                $accountId = self::createAccount($application, $product, $now);
                $cardId = null;
                if ($product['kind'] === 'CREDIT_CARD') {
                    Db::run(
                        "INSERT INTO cards (account_id, last4, brand, kind, status, daily_limit, credit_limit) VALUES (?, ?, 'Visa', 'CREDIT', 'ACTIVE', ?, ?)",
                        [$accountId, Products::cardLast4((string) $application['email'], $product['code'] . ':' . $accountId), (int) ($product['dailyLimit'] ?? 200_000), (int) ($product['creditLimit'] ?? 1_000_000)]
                    );
                    $cardId = (int) Db::pdo()->lastInsertId();
                }
                return ['account' => $accountId, 'card' => $cardId];
            });
        } catch (RuntimeException $e) {
            return match ($e->getMessage()) {
                'ALREADY_REVIEWED' => 'product-unavailable',
                'ACCOUNT_UNAVAILABLE' => 'account',
                'CARD_EXISTS' => 'product-card-exists',
                default => self::failed($application),
            };
        } catch (PDOException) {
            return self::failed($application);
        }

        if ($ids['account'] !== null || $ids['card'] !== null) {
            Db::run(
                'UPDATE product_applications SET created_account_id = ?, created_card_id = ? WHERE id = ?',
                [$ids['account'], $ids['card'], (int) $application['id']]
            );
        }

        if ($needsChoice && $historyChoice === 'include' && $ids['account'] !== null) {
            try {
                self::applyHistory((int) $ids['account'], (string) $application['email'], (string) $product['code'], $now);
            } catch (\Throwable) {
                Logger::error('product history provisioning failed', ['application_id' => (int) $application['id']]);
                return 'product-history-error';
            }
            return 'product-approved-history';
        }
        return 'product-approved';
    }

    /** @return list<array<string,mixed>> */
    public static function pendingFor(int $userId): array
    {
        return Db::all(
            "SELECT pa.id, pa.product_code, pa.kind, pa.status, pa.nickname, pa.created_at, a.name AS linked_name, a.account_number AS linked_number
             FROM product_applications pa LEFT JOIN accounts a ON a.id = pa.linked_account_id
             WHERE pa.user_id = ? ORDER BY pa.created_at DESC, pa.id DESC LIMIT 50",
            [$userId]
        );
    }

    /** @param array<string,mixed> $application */
    private static function createAccount(array $application, array $product, DateTimeImmutable $now): int
    {
        $number = null;
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $candidate = Products::accountNumberCandidate((string) $application['email'], $product['code'] . ':' . $application['id'], $attempt);
            if (Db::one('SELECT id FROM accounts WHERE account_number = ?', [$candidate]) === null) {
                $number = $candidate;
                break;
            }
        }
        if ($number === null) {
            throw new RuntimeException('NUMBER_UNAVAILABLE');
        }
        $name = $application['nickname'] !== null && trim((string) $application['nickname']) !== ''
            ? trim((string) $application['nickname'])
            : (string) $product['name'];
        $type = (string) ($product['accountType'] ?? 'CHECKING');
        $apyBps = isset($product['apy']) ? (int) round(((float) $product['apy']) * 100) : null;
        Db::run(
            "INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status, apy_bps, created_at)
             VALUES (?, ?, ?, ?, ?, 0, 'ACTIVE', ?, ?)",
            [(int) $application['user_id'], $type, $name, $number, Products::ROUTING_NUMBER, $apyBps, $now->format('Y-m-d H:i:s.u')]
        );
        return (int) Db::pdo()->lastInsertId();
    }

    /**
     * Generated product history for a new account. Simulated: rows are marked is_history = 1 so every screen
     * labels them as fictional. Idempotent: an account that already has completed activity is left alone.
     */
    private static function applyHistory(int $accountId, string $email, string $productCode, DateTimeImmutable $now): void
    {
        Db::transaction(function () use ($accountId, $email, $productCode, $now): void {
            if (Db::one("SELECT id FROM transactions WHERE account_id = ? AND status = 'COMPLETED' LIMIT 1", [$accountId]) !== null) {
                return;
            }
            $events = ProductHistory::generate($email, $productCode, $now->getTimestamp());
            $balance = 0;
            Db::run('UPDATE accounts SET created_at = ?, balance = 0 WHERE id = ?', [gmdate('Y-m-d H:i:s', Generator::HISTORY_START) . '.000000', $accountId]);
            foreach ($events as $e) {
                $balance += (int) $e['amount'];
                Db::run(
                    "INSERT INTO transactions (account_id, amount, type, category, description, counterparty, payment_method,
                            status, reference, balance_after, is_history, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'COMPLETED', NULL, ?, 1, ?)",
                    [$accountId, (int) $e['amount'], $e['type'], $e['category'], $e['description'], $e['counterparty'], $e['paymentMethod'],
                        $balance, gmdate('Y-m-d H:i:s', (int) $e['ts']) . '.000000']
                );
            }
            Db::run('UPDATE accounts SET balance = ? WHERE id = ?', [$balance, $accountId]);
        });
    }

    /** @param array<string,mixed> $application */
    private static function failed(array $application): string
    {
        Logger::error('product application approval failed', ['application_id' => (int) $application['id']]);
        return 'error';
    }
}
