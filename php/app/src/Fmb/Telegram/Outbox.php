<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use DateTimeImmutable;
use Fmb\Db;
use Fmb\Logger;
use Fmb\Money;
use PDOException;
use Throwable;

/**
 * Durable Telegram outbox (port of collectNotifications, dispatchNotifications and notificationMessage in
 * src/lib/telegram.ts).
 *
 * - Collection is a scan of the database, so it survives restarts. Each notification has a deterministic id,
 *   so a request is queued once.
 * - Messages never contain customer details, account numbers or microdeposit amounts. Customers are identified
 *   only by "Sign in to the dashboard" wording.
 * - Failed deliveries retry with exponential backoff (15 s doubling, capped at one hour).
 * - Requests reviewed before delivery are marked OBSOLETE and are not sent.
 * - Mode off sends nothing; mode mock records MOCK_SENT (simulated); mode live really sends; an invalid
 *   configuration sends nothing at all.
 */
final class Outbox
{
    public const ACTIONABLE = ['payment', 'enrollment', 'product'];
    public const BATCH = 25;
    /** After this many failed deliveries the row stops retrying and is marked FAILED for review. */
    public const MAX_ATTEMPTS = 12;

    public static function id(string $kind, string $target): string
    {
        return substr(hash('sha256', $kind . ':' . $target), 0, 40);
    }

    public static function enqueue(string $kind, string $target, string $text, DateTimeImmutable $now): void
    {
        $id = self::id($kind, $target);
        if (Db::one('SELECT id FROM admin_notifications WHERE id = ?', [$id]) !== null) {
            return;
        }
        try {
            Db::run(
                "INSERT INTO admin_notifications (id, kind, target, text, status, attempts, next_attempt_at) VALUES (?, ?, ?, ?, 'PENDING', 0, ?)",
                [$id, $kind, substr($target, 0, 64), $text, $now->format('Y-m-d H:i:s.u')]
            );
        } catch (PDOException $e) {
            // A concurrent collector may have inserted the same id first; anything else is a real error.
            if (Db::one('SELECT id FROM admin_notifications WHERE id = ?', [$id]) === null) {
                throw $e;
            }
        }
    }

    /** Scans for work that needs an administrator and queues one notification per item. @return int queued scans */
    public static function collect(DateTimeImmutable $now): int
    {
        $count = 0;
        $groups = [];
        foreach (Db::all("SELECT id, reference, amount, payment_method FROM transactions WHERE status = 'PENDING_APPROVAL' ORDER BY id") as $row) {
            $key = self::groupKey($row);
            $groups[$key][] = $row;
        }
        foreach ($groups as $key => $rows) {
            $positive = 0;
            foreach ($rows as $row) {
                $positive += max(0, (int) $row['amount']);
            }
            $amount = $positive !== 0 ? $positive : abs((int) $rows[0]['amount']);
            $method = (string) ($rows[0]['payment_method'] ?? 'ACH');
            self::enqueue('payment', $key, sprintf(
                'Payment needs review · %s · %s · %d account entries. Review recipient details securely in the dashboard.',
                $method, Money::format($amount), count($rows)
            ), $now);
            $count++;
        }
        foreach (Db::all("SELECT id FROM users WHERE role = 'CUSTOMER' AND enrollment_status = 'PENDING_APPROVAL'") as $row) {
            self::enqueue('enrollment', (string) $row['id'], 'Customer enrollment needs review. Sign in to the dashboard for customer details.', $now);
            $count++;
        }
        foreach (Db::all("SELECT id FROM product_applications WHERE status = 'PENDING_APPROVAL'") as $row) {
            self::enqueue('product', (string) $row['id'], 'Account or card application needs review. Sign in to the dashboard for details.', $now);
            $count++;
        }
        foreach (Db::all("SELECT id, status FROM external_accounts WHERE status IN ('PENDING_APPROVAL', 'CHALLENGE_ACTIVE')") as $row) {
            $text = $row['status'] === 'CHALLENGE_ACTIVE'
                ? 'A linked-account verification is waiting for the customer. The amounts are shown in the dashboard only.'
                : 'A linked external account needs review. Open Linked Accounts in the dashboard.';
            self::enqueue('external-' . $row['status'], (string) $row['id'], $text, $now);
            $count++;
        }
        foreach (Db::all("SELECT id, reference FROM transactions WHERE status = 'PROCESSING' AND posting_error IS NOT NULL ORDER BY id") as $row) {
            self::enqueue('posting-error', self::groupKey($row), 'A scheduled payment could not post. It remains Processing; review it in the dashboard.', $now);
            $count++;
        }
        return $count;
    }

    /**
     * Sends due notifications. Returns the number of rows processed.
     *
     * An invalid configuration sends nothing and records nothing as sent. It never falls back to mock.
     *
     * @param Transport|null $transport required for live mode; tests pass a fake
     */
    public static function dispatch(DateTimeImmutable $now, ?Transport $transport = null): int
    {
        $mode = Config::mode();
        if ($mode === 'invalid') {
            Logger::error('telegram delivery blocked: configuration is invalid', ['problems' => implode(',', Config::problems())]);
            return 0;
        }
        if ($mode === 'off' || !Callbacks::actorActive()) {
            return 0;
        }
        if ($mode === 'live' && $transport === null) {
            $transport = new HttpTransport(Config::botToken());
        }
        $due = Db::all(
            "SELECT * FROM admin_notifications WHERE status IN ('PENDING', 'SENDING') AND next_attempt_at <= ? ORDER BY created_at, id LIMIT " . self::BATCH,
            [$now->format('Y-m-d H:i:s.u')]
        );
        $processed = 0;
        foreach ($due as $n) {
            $claimed = Db::run(
                "UPDATE admin_notifications SET status = 'SENDING', attempts = attempts + 1, next_attempt_at = ?
                 WHERE id = ? AND status IN ('PENDING', 'SENDING') AND next_attempt_at <= ?",
                [$now->modify('+60 seconds')->format('Y-m-d H:i:s.u'), $n['id'], $now->format('Y-m-d H:i:s.u')]
            )->rowCount();
            if ($claimed !== 1) {
                continue;
            }
            $processed++;
            $attempts = (int) $n['attempts'] + 1;
            try {
                if (in_array($n['kind'], self::ACTIONABLE, true) && self::stillPending((string) $n['kind'], (string) $n['target']) === false) {
                    Db::run("UPDATE admin_notifications SET status = 'OBSOLETE' WHERE id = ?", [$n['id']]);
                    continue;
                }
                $message = self::message((string) $n['kind'], (string) $n['target'], (string) $n['text'], $now);
                if ($mode === 'mock') {
                    // Simulated: the message and its buttons are built exactly as for live, then recorded only.
                    Db::run(
                        "UPDATE admin_notifications SET status = 'MOCK_SENT', sent_at = ?, last_error = NULL WHERE id = ?",
                        [$now->format('Y-m-d H:i:s.u'), $n['id']]
                    );
                    continue;
                }
                $transport->send(Config::adminChatId(), $message['text'], $message['buttons']);
                Db::run("UPDATE admin_notifications SET status = 'SENT', sent_at = ?, last_error = NULL WHERE id = ?", [$now->format('Y-m-d H:i:s.u'), $n['id']]);
            } catch (Throwable) {
                // The error text is generic on purpose: transport errors can contain the bot token.
                if ($attempts >= self::MAX_ATTEMPTS) {
                    Db::run(
                        "UPDATE admin_notifications SET status = 'FAILED', last_error = 'Delivery failed; stopped after retries' WHERE id = ?",
                        [$n['id']]
                    );
                    Logger::error('telegram delivery stopped after retries', ['kind' => (string) $n['kind']]);
                    continue;
                }
                $delay = min(3600, 15 * (2 ** min($attempts, 8)));
                Db::run(
                    "UPDATE admin_notifications SET status = 'PENDING', last_error = 'Delivery failed; retry scheduled', next_attempt_at = ? WHERE id = ?",
                    [$now->modify('+' . $delay . ' seconds')->format('Y-m-d H:i:s.u'), $n['id']]
                );
                Logger::error('telegram delivery failed', ['kind' => (string) $n['kind']]);
            }
        }
        return $processed;
    }

    /**
     * The message and its buttons. Buttons are created when the message is built, so an old message stops
     * working after 24 hours.
     *
     * @return array{text:string,buttons:list<list<array<string,string>>>}
     */
    public static function message(string $kind, string $target, string $text, DateTimeImmutable $now): array
    {
        $buttons = [];
        if (in_array($kind, self::ACTIONABLE, true)) {
            $buttons[] = [
                Callbacks::button('Approve', $kind, $target, 'choose', $now),
                Callbacks::button('Reject', $kind, $target, 'reject-review', $now),
            ];
        }
        $buttons[] = [Callbacks::link('Open admin dashboard', Config::dashboardUrl($kind === 'posting-error' ? 'scheduled' : 'approvals'))];
        return ['text' => $text, 'buttons' => $buttons];
    }

    /** @return list<array<string,mixed>> the latest outbox rows for the administrator's screen */
    public static function recent(int $limit = 100): array
    {
        return Db::all(
            'SELECT id, kind, status, attempts, last_error, sent_at, created_at FROM admin_notifications ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(200, $limit))
        );
    }

    private static function stillPending(string $kind, string $target): bool
    {
        if ($kind === 'payment') {
            return Callbacks::paymentRows($target, true) !== [];
        }
        return Callbacks::pending($kind, $target) !== [];
    }

    /** @param array<string,mixed> $row */
    private static function groupKey(array $row): string
    {
        return !empty($row['reference']) ? 'ref:' . $row['reference'] : 'id:' . $row['id'];
    }
}
