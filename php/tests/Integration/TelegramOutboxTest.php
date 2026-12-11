<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\Payments;
use Fmb\Telegram\Callbacks;
use Fmb\Telegram\Outbox;
use Fmb\Telegram\Transport;
use Fmb\Telegram\Webhook;
use RuntimeException;

/** Records what would be sent to Telegram; can be told to fail. Never talks to the network. */
final class FakeTelegramTransport implements Transport
{
    public int $sent = 0;
    public bool $fail = false;

    public function send(string $chatId, string $text, array $buttons): void
    {
        if ($this->fail) {
            // The text deliberately looks like a token: delivery errors must never be stored or logged.
            throw new RuntimeException('connect failed for bot 123456:SECRET-TOKEN-VALUE');
        }
        $this->sent++;
    }
}

/**
 * The Telegram outbox, retries, mode selection, webhook identity, callback expiry/replay/staleness,
 * explicit confirmation, and duplicate and concurrent presses.
 */
final class TelegramOutboxTest
{
    private const KEYS = [
        'FMB_ENVIRONMENT', 'TELEGRAM_MODE', 'TELEGRAM_ADMIN_USER_ID', 'TELEGRAM_ADMIN_CHAT_ID',
        'TELEGRAM_ADMIN_DB_USER_ID', 'TELEGRAM_WEBHOOK_SECRET', 'TELEGRAM_BOT_TOKEN', 'APP_BASE_URL',
    ];
    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const CHAT = '424242';

    private int $admin;
    private int $customer;
    private int $account;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        $this->customer = Support::user();
        $this->account = Support::account($this->customer, 100_000);
        $this->configure([]);
    }

    public function tearDown(): void
    {
        $this->configure([]);
    }

    /** @param array<string,string> $values unset keys are cleared */
    private function configure(array $values): void
    {
        foreach (self::KEYS as $key) {
            putenv($key . '=' . ($values[$key] ?? ''));
        }
    }

    /** @return array<string,string> */
    private function test(string $mode = 'mock'): array
    {
        return [
            'FMB_ENVIRONMENT' => 'test', 'TELEGRAM_MODE' => $mode,
            'TELEGRAM_ADMIN_USER_ID' => self::CHAT, 'TELEGRAM_ADMIN_CHAT_ID' => self::CHAT,
            'TELEGRAM_ADMIN_DB_USER_ID' => (string) $this->admin, 'TELEGRAM_WEBHOOK_SECRET' => self::SECRET,
        ];
    }

    /** @return array<string,string> */
    private function live(): array
    {
        return array_merge($this->test('live'), [
            'FMB_ENVIRONMENT' => 'production', 'TELEGRAM_BOT_TOKEN' => '123456:SECRET-TOKEN-VALUE',
            'APP_BASE_URL' => 'https://bank.example.test',
        ]);
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04 15:00:00', new DateTimeZone('UTC'));
    }

    /** One pending payment and its notification row. Returns [transaction reference, outbox id]. */
    private function queuedPayment(string $ref): array
    {
        Support::pending($this->account, -5_000, $ref);
        Outbox::collect($this->now());
        $id = Outbox::id('payment', 'ref:' . $ref);
        return ['ref:' . $ref, $id];
    }

    private function status(string $outboxId): string
    {
        return (string) Db::one('SELECT status FROM admin_notifications WHERE id = ?', [$outboxId])['status'];
    }

    /** Callback id from the first button with callback data in a webhook reply. */
    private function firstCallback(array $result): string
    {
        foreach ($result['reply']['reply_markup']['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                if (isset($button['callback_data'])) {
                    return (string) $button['callback_data'];
                }
            }
        }
        throw new RuntimeException('no callback button in reply');
    }

    private function press(string $callbackId, string $fromId = self::CHAT, string $chatId = self::CHAT, string $chatType = 'private', ?DateTimeImmutable $at = null, ?int $updateId = null): array
    {
        return Webhook::handle([
            'update_id' => $updateId ?? random_int(1, 2_000_000_000),
            'callback_query' => [
                'id' => 'q', 'from' => ['id' => (int) $fromId], 'data' => $callbackId,
                'message' => ['chat' => ['id' => (int) $chatId, 'type' => $chatType]],
            ],
        ], $at ?? $this->now());
    }

    // ---- outbox and mode -------------------------------------------------------------------------------

    public function testOffDeliversNothing(): void
    {
        $this->configure([]);
        [, $id] = $this->queuedPayment('ref-off');
        Assert::same(0, Outbox::dispatch($this->now(), new FakeTelegramTransport()), 'off processes nothing');
        Assert::same('PENDING', $this->status($id), 'waits in the outbox');
    }

    public function testMockRecordsSimulatedDeliveryOnly(): void
    {
        $this->configure($this->test('mock'));
        [, $id] = $this->queuedPayment('ref-mock');
        $transport = new FakeTelegramTransport();
        Assert::same(1, Outbox::dispatch($this->now()), 'mock processes the row');
        Assert::same('MOCK_SENT', $this->status($id), 'recorded as simulated');
        Assert::same(0, $transport->sent, 'the real transport is never used in mock');
    }

    public function testInvalidConfigurationSendsNothingAndNeverFallsBackToMock(): void
    {
        // Mock requested in production: invalid. It must not be recorded as MOCK_SENT, and must not send.
        $this->configure(array_merge($this->test('mock'), ['FMB_ENVIRONMENT' => 'production']));
        [, $id] = $this->queuedPayment('ref-invalid-mock');
        Assert::same(0, Outbox::dispatch($this->now()), 'nothing processed');
        Assert::same('PENDING', $this->status($id), 'not marked as simulated or sent');

        // Live requested without a bot token: invalid. The transport must not be called.
        $partial = $this->live();
        unset($partial['TELEGRAM_BOT_TOKEN']);
        $this->configure($partial);
        $transport = new FakeTelegramTransport();
        Assert::same(0, Outbox::dispatch($this->now(), $transport), 'live without token processes nothing');
        Assert::same(0, $transport->sent, 'no delivery attempted');
        Assert::same('PENDING', $this->status($id), 'still waiting');
    }

    public function testLiveFailureBacksOffThenDelivers(): void
    {
        $this->configure($this->live());
        [, $id] = $this->queuedPayment('ref-live');
        $transport = new FakeTelegramTransport();
        $transport->fail = true;
        $now = $this->now();
        Assert::same(1, Outbox::dispatch($now, $transport), 'attempted once');
        $row = Db::one('SELECT status, attempts, last_error, next_attempt_at FROM admin_notifications WHERE id = ?', [$id]);
        Assert::same('PENDING', $row['status'], 'scheduled for retry');
        Assert::same(1, (int) $row['attempts'], 'attempt counted');
        Assert::same($now->modify('+30 seconds')->format('Y-m-d H:i:s'), substr((string) $row['next_attempt_at'], 0, 19), 'first retry after 30 seconds');
        Assert::false(str_contains((string) $row['last_error'], 'SECRET-TOKEN-VALUE'), 'the stored error never contains the token');

        Assert::same(0, Outbox::dispatch($now->modify('+10 seconds'), $transport), 'not due yet, nothing sent');
        $transport->fail = false;
        Assert::same(1, Outbox::dispatch($now->modify('+1 hour'), $transport), 'due and delivered');
        Assert::same('SENT', $this->status($id), 'sent once');
        Assert::same(1, $transport->sent);
    }

    public function testRetriesStopAfterTheMaximum(): void
    {
        $this->configure($this->live());
        [, $id] = $this->queuedPayment('ref-stuck');
        $transport = new FakeTelegramTransport();
        $transport->fail = true;
        for ($i = 1; $i <= Outbox::MAX_ATTEMPTS; $i++) {
            Outbox::dispatch($this->now()->modify('+' . $i . ' hours'), $transport);
        }
        Assert::same('FAILED', $this->status($id), 'stopped for review');
        Assert::same(Outbox::MAX_ATTEMPTS, (int) Db::one('SELECT attempts FROM admin_notifications WHERE id = ?', [$id])['attempts']);
        Assert::same(0, Outbox::dispatch($this->now()->modify('+100 hours'), $transport), 'no further attempts');
    }

    public function testNotificationTextNamesNoCustomer(): void
    {
        $this->configure($this->test('mock'));
        [, $id] = $this->queuedPayment('ref-private');
        $text = (string) Db::one('SELECT text FROM admin_notifications WHERE id = ?', [$id])['text'];
        Assert::false(str_contains($text, 'user'), 'no customer email fragment');
        Assert::false(str_contains($text, '@'), 'no email address');
        Assert::true(str_contains($text, 'Payment needs review'), 'describes the request');
    }

    // ---- webhook identity ------------------------------------------------------------------------------

    public function testWebhookIgnoresStrangersAndGroups(): void
    {
        $this->configure($this->test('mock'));
        [, $id] = $this->queuedPayment('ref-strangers');
        $callback = Callbacks::button('Approve', 'payment', 'ref:ref-strangers', 'choose', $this->now())['callback_data'];
        foreach ([
            ['999', self::CHAT, 'private', 'other user'],
            [self::CHAT, '555', 'private', 'other chat'],
            [self::CHAT, self::CHAT, 'group', 'group chat'],
        ] as [$from, $chat, $type, $label]) {
            $result = $this->press($callback, $from, $chat, $type);
            Assert::false(isset($result['reply']), "{$label}: no reply");
            Assert::same(['ok' => true, 'ignored' => true], $result, "{$label}: ignored");
        }
        Assert::null(Db::one('SELECT used_at FROM telegram_actions WHERE id = ?', [$callback])['used_at'], 'a stranger does not use up the button');
    }

    public function testWebhookAnswersTheConfiguredAdministrator(): void
    {
        $this->configure($this->test('mock'));
        $this->queuedPayment('ref-admin');
        $callback = Callbacks::button('Approve', 'payment', 'ref:ref-admin', 'choose', $this->now())['callback_data'];
        $result = $this->press($callback);
        Assert::true(str_contains((string) $result['reply']['text'], 'approval mode'), 'the administrator gets the mode choice');
    }

    public function testInvalidCallbackFormatIsIgnored(): void
    {
        $this->configure($this->test('mock'));
        $result = $this->press('not-a-real-token');
        Assert::same(['ok' => true, 'ignored' => true], $result, 'malformed data is ignored');
    }

    public function testDuplicateUpdatesDoNothingTwice(): void
    {
        $this->configure($this->test('mock'));
        $this->queuedPayment('ref-dup');
        $callback = Callbacks::button('Reject', 'payment', 'ref:ref-dup', 'reject-review', $this->now())['callback_data'];
        $first = $this->press($callback, updateId: 555_001);
        Assert::true(isset($first['reply']), 'first delivery answered');
        $again = $this->press($callback, updateId: 555_001);
        Assert::same(['ok' => true, 'duplicate' => true], $again, 'redelivered update is recognised');
    }

    // ---- callbacks: expiry, replay, staleness, explicit confirmation -------------------------------------

    public function testExpiredCallbackDoesNothing(): void
    {
        $this->configure($this->test('mock'));
        [$target] = $this->queuedPayment('ref-expired');
        $callback = Callbacks::button('Reject', 'payment', $target, 'reject', $this->now())['callback_data'];
        $result = $this->press($callback, at: $this->now()->modify('+25 hours'));
        Assert::true(str_contains((string) $result['reply']['text'], 'expired or was already used'), 'expired');
        Assert::same('PENDING_APPROVAL', Db::one("SELECT status FROM transactions WHERE reference = 'ref-expired'")['status'], 'nothing changed');
    }

    public function testReplayedCallbackDoesNothingTheSecondTime(): void
    {
        $this->configure($this->test('mock'));
        [$target] = $this->queuedPayment('ref-replay');
        $callback = Callbacks::button('Reject', 'payment', $target, 'reject', $this->now())['callback_data'];
        $first = $this->press($callback);
        Assert::same('Payment rejected. No balance change was made.', $first['reply']['text'], 'first press rejects');
        $second = $this->press($callback);
        Assert::true(str_contains((string) $second['reply']['text'], 'expired or was already used'), 'replay does nothing');
        Assert::same('REJECTED', Db::one("SELECT status FROM transactions WHERE reference = 'ref-replay'")['status'], 'rejected exactly once');
    }

    public function testStaleCallbackDoesNothing(): void
    {
        $this->configure($this->test('mock'));
        [$target] = $this->queuedPayment('ref-stale');
        $callback = Callbacks::button('Approve', 'payment', $target, 'approve', $this->now(), ['mode' => 'NORMAL'])['callback_data'];
        Payments::reject($this->admin, $target, $this->now()); // reviewed in the dashboard first
        $result = $this->press($callback);
        Assert::true(str_contains((string) $result['reply']['text'], 'already been reviewed'), 'stale request is refused');
        Assert::same(100_000, Support::balance($this->account), 'no money moved');
    }

    public function testApprovalWithoutAnExplicitModeIsRefused(): void
    {
        $this->configure($this->test('mock'));
        [$target] = $this->queuedPayment('ref-nomode');
        $callback = Callbacks::button('Approve', 'payment', $target, 'approve', $this->now(), [])['callback_data'];
        $result = $this->press($callback);
        Assert::true(str_contains((string) $result['reply']['text'], 'outdated'), 'no implicit mode');
        Assert::same(100_000, Support::balance($this->account), 'no money moved');
    }

    public function testModeChoiceNeedsSeparateConfirmation(): void
    {
        $this->configure($this->test('mock'));
        [$target] = $this->queuedPayment('ref-confirm');
        $choose = Callbacks::button('Approve', 'payment', $target, 'choose', $this->now())['callback_data'];
        $mode = $this->press($choose);
        $normal = $this->firstCallback($mode);
        $confirmStep = $this->press($normal);
        Assert::true(str_contains((string) $confirmStep['reply']['text'], 'approve and post this payment now'), 'asks for confirmation');
        Assert::same(100_000, Support::balance($this->account), 'choosing a mode moves no money');
        Assert::same('PENDING_APPROVAL', Db::one("SELECT status FROM transactions WHERE reference = 'ref-confirm'")['status'], 'still pending');
        $done = $this->press($this->firstCallback($confirmStep));
        Assert::true(str_contains((string) $done['reply']['text'], 'approved and posted'), 'confirmed approval posts');
        Assert::same(95_000, Support::balance($this->account), 'posted once');
    }

    /**
     * Two real PHP processes press the same reject button at the same moment. Exactly one may act.
     */
    public function testConcurrentPressesActOnce(): void
    {
        if (getenv('FMB_TEST_CONCURRENCY') !== '1' || PHP_BINARY === '' || !is_executable(PHP_BINARY)) {
            throw new SkipTest('set FMB_TEST_CONCURRENCY=1 with a runnable PHP CLI to exercise this test');
        }
        $this->configure($this->test('mock'));
        [$target] = $this->queuedPayment('ref-race');
        $callback = Callbacks::button('Reject', 'payment', $target, 'reject', $this->now())['callback_data'];
        $child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/telegram-child.php');
        // The children read the same clock as the test that created the button (the TTL is one day; a wall-clock
        // child would see the button as expired once the real date passed the fixed test date).
        $env = array_merge(getenv(), ['FMB_CHILD_CALLBACK' => $callback, 'FMB_CHILD_NOW' => $this->now()->format('Y-m-d H:i:s')]);
        $procs = [];
        $pipes = [];
        for ($i = 0; $i < 3; $i++) {
            $procs[] = proc_open($child, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], null, $env);
        }
        $texts = [];
        foreach ($procs as $i => $proc) {
            $out = stream_get_contents($pipes[$i][1]);
            $err = stream_get_contents($pipes[$i][2]);
            if (proc_close($proc) !== 0) {
                throw new RuntimeException('child failed: ' . trim($err));
            }
            $texts[] = (string) (json_decode(trim($out), true)['text'] ?? '');
        }
        $acted = array_filter($texts, static fn (string $t) => $t === 'Payment rejected. No balance change was made.');
        Assert::same(1, count($acted), 'exactly one press acted: ' . implode(' | ', $texts));
        Assert::same('REJECTED', Db::one("SELECT status FROM transactions WHERE reference = 'ref-race'")['status'], 'rejected once');
        Assert::same(100_000, Support::balance($this->account), 'no balance change');
    }
}
