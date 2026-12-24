<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use DateTimeImmutable;
use DateTimeZone;
use Fmb\Db;
use Fmb\Payments;
use RuntimeException;

/**
 * Proves the cron entry point (bin/worker.php, run every minute by cPanel) is what posts scheduled payments:
 * the test runs the real script in a separate PHP process against the test database.
 */
final class CronWorkerTest
{
    private int $admin;
    private int $customer;
    private int $account;

    public function setUp(): void
    {
        Support::reset();
        $this->admin = Support::user('ADMIN');
        $this->customer = Support::user();
        $this->account = Support::account($this->customer, 1_000_000);
        $this->telegram([]);
    }

    public function tearDown(): void
    {
        $this->telegram([]);
    }

    /** @param array<string,string> $values */
    private function telegram(array $values): void
    {
        foreach (['TELEGRAM_MODE', 'FMB_ENVIRONMENT', 'TELEGRAM_ADMIN_USER_ID', 'TELEGRAM_ADMIN_CHAT_ID', 'TELEGRAM_ADMIN_DB_USER_ID', 'TELEGRAM_WEBHOOK_SECRET'] as $key) {
            putenv($key . '=' . ($values[$key] ?? ''));
        }
    }

    /** Runs bin/worker.php exactly as cron would, in a separate process. Returns [exit code, stdout, stderr]. */
    private function runWorker(): array
    {
        $script = dirname(__DIR__, 2) . '/bin/worker.php';
        $env = array_merge(getenv(), [
            'FMB_ENV_FILE' => '/nonexistent/fmb-test.env',
            'DB_DSN' => (string) getenv('FMB_TEST_DSN'),
            'DB_USER' => (string) getenv('FMB_TEST_USER'),
            'DB_PASSWORD' => (string) getenv('FMB_TEST_PASSWORD'),
            'APP_ENCRYPTION_KEY' => (string) getenv('APP_ENCRYPTION_KEY'),
        ]);
        $pipes = [];
        $proc = proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('could not start the worker');
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        return [proc_close($proc), (string) $out, (string) $err];
    }

    /** One REAL_LIFE approval scheduled for 8 December; then the stored posting instant is moved for the test. */
    private function scheduled(string $ref, string $scheduledFor, int $amount): void
    {
        $now = new DateTimeImmutable('2026-12-04 15:00:00', new DateTimeZone('America/New_York'));
        Support::pending($this->account, -$amount, $ref);
        Payments::approve($this->admin, 'ref:' . $ref, '2026-12-08', '', $now, 'REAL_LIFE');
        Db::run('UPDATE transactions SET scheduled_for = ? WHERE reference = ?', [$scheduledFor, $ref]);
    }

    public function testWorkerPostsOnlyDuePaymentsAndNeverEarly(): void
    {
        $this->scheduled('cron-due', '2000-01-01 00:00:00.000000', 10_000);
        $this->scheduled('cron-later', '2999-01-01 00:00:00.000000', 20_000);
        Assert::same(1_000_000, Support::balance($this->account), 'nothing moves at approval');

        [$code, $out, $err] = $this->runWorker();
        Assert::same(0, $code, "worker exit code (stderr: {$err})");
        Assert::true(str_contains($out, 'Worker finished'), 'cron command reports its run');
        Assert::same('COMPLETED', Support::status('cron-due'), 'due payment posted by the cron command');
        Assert::same('PROCESSING', Support::status('cron-later'), 'future payment left alone');
        Assert::same(1_000_000 - 10_000, Support::balance($this->account), 'balance moved by exactly the due amount');

        [$code2] = $this->runWorker();
        Assert::same(0, $code2, 'second run succeeds');
        Assert::same(1_000_000 - 10_000, Support::balance($this->account), 'a second run posts nothing twice');
    }

    public function testWorkerSendsNoNotificationWhileTelegramIsOff(): void
    {
        Support::pending($this->account, -5_000, 'cron-note-off');
        [$code, $out] = $this->runWorker();
        Assert::same(0, $code, 'worker runs');
        Assert::true(str_contains($out, 'processed 0'), 'nothing processed while off: ' . trim($out));
        Assert::same(0, (int) Db::one("SELECT COUNT(*) AS n FROM admin_notifications WHERE status <> 'PENDING'")['n'], 'nothing sent or simulated');
    }

    public function testWorkerRecordsSimulatedNotificationsOnlyInMockMode(): void
    {
        $this->telegram([
            'FMB_ENVIRONMENT' => 'test', 'TELEGRAM_MODE' => 'mock',
            'TELEGRAM_ADMIN_USER_ID' => '424242', 'TELEGRAM_ADMIN_CHAT_ID' => '424242',
            'TELEGRAM_ADMIN_DB_USER_ID' => (string) $this->admin,
            'TELEGRAM_WEBHOOK_SECRET' => '0123456789abcdef0123456789abcdef',
        ]);
        Support::pending($this->account, -5_000, 'cron-note-mock');
        [$code, $out] = $this->runWorker();
        Assert::same(0, $code, 'worker runs');
        Assert::true(str_contains($out, 'processed 1'), 'the cron run processed the notification: ' . trim($out));
        $status = (string) Db::one("SELECT status FROM admin_notifications WHERE kind = 'payment'")['status'];
        Assert::same('MOCK_SENT', $status, 'recorded as simulated, not sent');
    }
}
