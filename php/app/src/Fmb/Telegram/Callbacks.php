<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use DateTimeImmutable;
use DateTimeZone;
use Fmb\BusinessCalendar;
use Fmb\Db;
use Fmb\Enrollment;
use Fmb\Payments;
use Fmb\PaymentException;
use Fmb\ProductApplications;
use Fmb\Products;
use RuntimeException;

/**
 * Telegram approval buttons (port of src/lib/telegram.ts: token, notificationMessage, handleTelegramCallback).
 *
 * - A button's callback id is 43 random URL-safe characters. It names a row in telegram_actions that holds the
 *   kind, target, action and payload; nothing sensitive travels in the button.
 * - A press claims the row once (used_at). Expired or used ids do nothing.
 * - Every press re-checks that the configured administrator is still an active, approved administrator.
 * - Approvals go through the same functions as the dashboard, so the same rules apply.
 */
final class Callbacks
{
    public const TTL_SECONDS = 86_400;

    /** @return array{text:string,callback_data:string} */
    public static function button(string $text, string $kind, string $target, string $action, DateTimeImmutable $now, array $payload = []): array
    {
        $id = self::newId();
        Db::run(
            'INSERT INTO telegram_actions (id, kind, target, action, payload, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $kind, $target, $action, json_encode($payload, JSON_THROW_ON_ERROR), $now->modify('+' . self::TTL_SECONDS . ' seconds')->format('Y-m-d H:i:s.u')]
        );
        return ['text' => $text, 'callback_data' => $id];
    }

    /** @return array{text:string,url:string} */
    public static function link(string $text, string $url): array
    {
        return ['text' => $text, 'url' => $url];
    }

    public static function newId(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** True when the configured Telegram administrator is still an active, approved administrator. */
    public static function actorActive(): bool
    {
        $actor = Db::one('SELECT id, role, access_locked, enrollment_status FROM users WHERE id = ?', [Config::adminDbUserId()]);
        return $actor !== null
            && $actor['role'] === 'ADMIN'
            && (int) $actor['access_locked'] === 0
            && $actor['enrollment_status'] === 'APPROVED';
    }

    /**
     * Handles one button press from the configured administrator.
     *
     * @return array{text:string,buttons:list<list<array<string,mixed>>>}
     * @throws RuntimeException when the configured administrator is not active (nothing is changed)
     */
    public static function handle(string $id, DateTimeImmutable $now): array
    {
        if (!self::actorActive()) {
            throw new RuntimeException('unauthorized');
        }
        $actorId = Config::adminDbUserId();
        $command = Db::transaction(function () use ($id, $now): ?array {
            $row = Db::one('SELECT * FROM telegram_actions WHERE id = ? FOR UPDATE', [$id]);
            if ($row === null || Db::ts((string) $row['expires_at']) <= $now->getTimestamp() || $row['used_at'] !== null) {
                return null;
            }
            $claimed = Db::run('UPDATE telegram_actions SET used_at = ? WHERE id = ? AND used_at IS NULL', [$now->format('Y-m-d H:i:s.u'), $id])->rowCount();
            return $claimed === 1 ? $row : null;
        });
        $link = [self::link('Open admin dashboard', Config::dashboardUrl())];
        if ($command === null) {
            return self::msg('This button has expired or was already used. Open the dashboard for current status.', [$link]);
        }
        $kind = (string) $command['kind'];
        $target = (string) $command['target'];
        $action = (string) $command['action'];
        $payload = json_decode((string) $command['payload'], true);
        $payload = is_array($payload) ? $payload : [];

        if (self::pending($kind, $target) === []) {
            return self::msg('This request has already been reviewed. No action was taken.', [$link]);
        }
        if ($action === 'reject-review') {
            return self::msg('Reject this request? No funds will be posted.', [
                [self::button('Confirm rejection', $kind, $target, 'reject', $now)], $link,
            ]);
        }
        if ($action === 'choose') {
            return self::choose($kind, $target, $now, $link);
        }
        if ($action === 'mode' && $kind === 'payment') {
            return self::mode($target, $payload, $now, $link);
        }
        if ($action === 'date' && $kind === 'payment') {
            return self::date($target, $payload, $now, $link);
        }
        if (!in_array($action, ['approve', 'reject'], true)) {
            return self::msg('Unsupported action. No change made.', [$link]);
        }
        return self::apply($kind, $target, $action, $payload, $actorId, $now, $link);
    }

    /** @return array<string,mixed>|array{} the pending item, or [] when the request is no longer pending */
    public static function pending(string $kind, string $target): array
    {
        if ($kind === 'payment') {
            $row = self::paymentRows($target, true);
            return $row === [] ? [] : $row[0];
        }
        if ($kind === 'enrollment') {
            return Db::one("SELECT id FROM users WHERE id = ? AND role = 'CUSTOMER' AND enrollment_status = 'PENDING_APPROVAL'", [(int) $target]) ?? [];
        }
        if ($kind === 'product') {
            return Db::one("SELECT * FROM product_applications WHERE id = ? AND status = 'PENDING_APPROVAL'", [(int) $target]) ?? [];
        }
        return [];
    }

    /**
     * Rows of one payment group. Target is "ref:<reference>" or "id:<transaction id>".
     *
     * @return list<array<string,mixed>>
     */
    public static function paymentRows(string $target, bool $pendingOnly): array
    {
        $status = $pendingOnly ? " AND status = 'PENDING_APPROVAL'" : '';
        if (str_starts_with($target, 'ref:')) {
            return Db::all('SELECT * FROM transactions WHERE reference = ?' . $status . ' ORDER BY id', [substr($target, 4)]);
        }
        if (str_starts_with($target, 'id:') && ctype_digit(substr($target, 3))) {
            return Db::all('SELECT * FROM transactions WHERE id = ?' . $status, [(int) substr($target, 3)]);
        }
        return [];
    }

    /** @return array{text:string,buttons:list<list<array<string,mixed>>>} */
    private static function choose(string $kind, string $target, DateTimeImmutable $now, array $link): array
    {
        if ($kind === 'payment') {
            return self::msg(
                'Choose the approval mode for this payment. Normal posts immediately; Real-life schedules a posting date. This does not change your dashboard mode or any existing schedule.',
                [
                    [self::button('Normal mode · Post now', $kind, $target, 'mode', $now, ['mode' => 'NORMAL'])],
                    [self::button('Real-life mode · Review timing', $kind, $target, 'mode', $now, ['mode' => 'REAL_LIFE'])],
                    $link,
                ]
            );
        }
        if ($kind === 'enrollment') {
            return self::msg('Approve this enrollment? Choose whether to add standard history. The approval takes effect immediately.', [
                [self::button('Approve without generated history', $kind, $target, 'approve', $now, ['historyChoice' => 'none'])],
                [self::button('Approve with standard history', $kind, $target, 'approve', $now, ['historyChoice' => 'include'])],
                $link,
            ]);
        }
        $application = self::pending('product', $target);
        $product = Products::byCode((string) ($application['product_code'] ?? ''));
        if ($product !== null && in_array($product['kind'], ['ACCOUNT', 'CREDIT_CARD'], true)) {
            return self::msg('Approve this application? Choose whether to add generated history to the new account. The approval takes effect immediately.', [
                [self::button('Approve without generated history', $kind, $target, 'approve', $now, ['historyChoice' => 'none'])],
                [self::button('Approve with generated history', $kind, $target, 'approve', $now, ['historyChoice' => 'include'])],
                $link,
            ]);
        }
        return self::msg('Approve this application? Its card or account is created immediately.', [
            [self::button('Approve', $kind, $target, 'approve', $now, ['historyChoice' => 'none'])], $link,
        ]);
    }

    /** @return array{text:string,buttons:list<list<array<string,mixed>>>} */
    private static function mode(string $target, array $payload, DateTimeImmutable $now, array $link): array
    {
        $mode = (string) ($payload['mode'] ?? '');
        if (!in_array($mode, Payments::MODES, true)) {
            return self::msg('Choose a valid approval mode in the dashboard. No change was made.', [$link]);
        }
        $rows = self::paymentRows($target, true);
        if ($rows === []) {
            return self::msg('This request has already been reviewed. No action was taken.', [$link]);
        }
        $method = (string) ($rows[0]['payment_method'] ?? 'ACH');
        if ($mode === 'NORMAL' || !Payments::needsSchedule($rows[0])) {
            $label = $mode === 'NORMAL' ? 'Normal mode' : 'This payment';
            return self::msg($label . ': approve and post this payment now? The account balance will change immediately.', [
                [self::button('Confirm: approve and post now', 'payment', $target, 'approve', $now, ['mode' => $mode])], $link,
            ]);
        }
        $window = BusinessCalendar::postingWindow($method, $now);
        if ($window === null) {
            return self::msg('This payment has no posting calendar. Review it in the dashboard.', [$link]);
        }
        $buttons = [];
        for ($date = $window['earliest'], $i = 0; $date <= $window['typicalLatest'] && $i < 5; $date = BusinessCalendar::addBusinessDays($date, 1), $i++) {
            $buttons[] = [self::button($date, 'payment', $target, 'date', $now, ['mode' => 'REAL_LIFE', 'date' => $date])];
        }
        $buttons[] = $link;
        return self::msg('Real-life mode: choose a posting date. Later dates and written reasons are available in the dashboard.', $buttons);
    }

    /** @return array{text:string,buttons:list<list<array<string,mixed>>>} */
    private static function date(string $target, array $payload, DateTimeImmutable $now, array $link): array
    {
        if (($payload['mode'] ?? '') !== 'REAL_LIFE' || !is_string($payload['date'] ?? null)) {
            return self::msg('Invalid scheduling mode. No change made.', [$link]);
        }
        $rows = self::paymentRows($target, true);
        if ($rows === []) {
            return self::msg('This request has already been reviewed. No action was taken.', [$link]);
        }
        try {
            $instant = BusinessCalendar::validatePostingDate((string) $rows[0]['payment_method'], $payload['date'], '', $now);
        } catch (RuntimeException) {
            return self::msg('The cutoff or eligible dates changed. Review the current dates in the dashboard.', [$link]);
        }
        return self::msg('Real-life mode: approve this payment and schedule posting for ' . BusinessCalendar::formatEastern($instant) . '? The balance will not change until posting.', [
            [self::button('Confirm scheduled approval', 'payment', $target, 'approve', $now, ['mode' => 'REAL_LIFE', 'date' => $payload['date']])], $link,
        ]);
    }

    /** @return array{text:string,buttons:list<list<array<string,mixed>>>} */
    private static function apply(string $kind, string $target, string $action, array $payload, int $actorId, DateTimeImmutable $now, array $link): array
    {
        try {
            if ($kind === 'payment') {
                if ($action === 'reject') {
                    Payments::reject($actorId, $target, $now);
                    return self::msg('Payment rejected. No balance change was made.', [$link]);
                }
                $mode = (string) ($payload['mode'] ?? '');
                if (!in_array($mode, Payments::MODES, true)) {
                    return self::msg('This approval is outdated. Choose an explicit mode from the dashboard. No change made.', [$link]);
                }
                $result = Payments::approve($actorId, $target, (string) ($payload['date'] ?? ''), '', $now, $mode);
                if (!empty($result['scheduled_for'])) {
                    $instant = new DateTimeImmutable((string) $result['scheduled_for'], new DateTimeZone('UTC'));
                    return self::msg('Real-life mode: approved. Processing; expected to post ' . BusinessCalendar::formatEastern($instant) . '.', [$link]);
                }
                $label = $mode === 'NORMAL' ? 'Normal mode' : 'Real-life mode';
                return self::msg($label . ': approved and posted. The account balance has been updated.', [$link]);
            }
            $historyChoice = (string) ($payload['historyChoice'] ?? 'none');
            $code = $kind === 'enrollment'
                ? Enrollment::review($actorId, (int) $target, $action, $historyChoice, $now)
                : ProductApplications::review($actorId, (int) $target, $action, $historyChoice, $now);
            return self::msg('Review result: ' . str_replace('-', ' ', $code) . '. Check the dashboard for details.', [$link]);
        } catch (PaymentException $e) {
            return self::msg('The request could not be applied. It may already be reviewed, or its account or funds may be unavailable. Check the dashboard.', [$link]);
        }
    }

    /**
     * @param list<list<array<string,mixed>>> $buttons
     * @return array{text:string,buttons:list<list<array<string,mixed>>>}
     */
    private static function msg(string $text, array $buttons): array
    {
        return ['text' => $text, 'buttons' => $buttons];
    }
}
