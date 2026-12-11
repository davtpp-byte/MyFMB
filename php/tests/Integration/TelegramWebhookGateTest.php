<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Db;

require_once __DIR__ . '/Support.php';

/**
 * The webhook header gate. Telegram sends the header X-Telegram-Bot-Api-Secret-Token (the value set with secret_token at
 * setWebhook). The endpoint must refuse a missing or different header before it reads the body, and record nothing.
 * The controller runs in a child process, so its real refusals (not a copy of them) are tested.
 */
final class TelegramWebhookGateTest
{
    private const SECRET = 'WEBHOOK-GATE-SECRET-0123456789abcdef';

    /** @return array{0: string, 1: int} the child's output and the number of Telegram events recorded */
    private function post(?string $header): array
    {
        $env = [
            'FMB_ENVIRONMENT' => 'production',
            'TELEGRAM_MODE' => 'live',
            'TELEGRAM_BOT_TOKEN' => '123456:GATE-TEST-TOKEN-NOT-REAL',
            'TELEGRAM_ADMIN_USER_ID' => '1',
            'TELEGRAM_ADMIN_CHAT_ID' => '1',
            'TELEGRAM_ADMIN_DB_USER_ID' => '1',
            'TELEGRAM_WEBHOOK_SECRET' => self::SECRET,
            'APP_BASE_URL' => 'https://example.test',
        ];
        $spec = json_encode(['env' => $env, 'header' => $header], JSON_THROW_ON_ERROR);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/telegram-webhook-child.php') . ' ' . escapeshellarg($spec);
        $output = (string) shell_exec($cmd . ' 2>&1');
        if (!str_contains($output, 'CHILD-END')) {
            throw new \RuntimeException('webhook child did not finish: ' . substr($output, 0, 300));
        }
        $recorded = (int) Db::one("SELECT COUNT(*) AS n FROM processor_events WHERE provider = 'telegram'")['n'];
        return [$output, $recorded];
    }

    public function testAMissingHeaderIsRefusedBeforeTheBodyIsRead(): void
    {
        Support::reset();
        [$out, $recorded] = $this->post(null);
        Assert::true(str_contains($out, 'Access denied'), 'missing header: refused with the 403 page');
        Assert::same(0, $recorded, 'missing header: nothing recorded');
    }

    public function testAWrongHeaderIsRefusedWithoutProcessing(): void
    {
        Support::reset();
        [$out, $recorded] = $this->post('WRONG-HEADER-VALUE-0123456789abcdefgh');
        Assert::true(str_contains($out, 'Access denied'), 'wrong header: refused with the 403 page');
        Assert::same(0, $recorded, 'wrong header: nothing recorded');
    }

    public function testAShortOrPrefixHeaderIsRefused(): void
    {
        Support::reset();
        [$out, $recorded] = $this->post(substr(self::SECRET, 0, 20));
        Assert::true(str_contains($out, 'Access denied'), 'a prefix of the secret is refused');
        Assert::same(0, $recorded, 'a prefix records nothing');
        [$out] = $this->post(self::SECRET . 'X');
        Assert::true(str_contains($out, 'Access denied'), 'the secret with extra characters is refused');
    }

    public function testTheCorrectHeaderPassesTheGateAndReachesBodyParsing(): void
    {
        Support::reset();
        [$out, $recorded] = $this->post(self::SECRET);
        Assert::false(str_contains($out, 'Access denied'), 'correct header: the gate passes');
        Assert::true(str_contains($out, 'Something went wrong'), 'correct header with an empty body: refused as a bad request, after the gate');
        Assert::same(0, $recorded, 'an empty body records nothing');
    }
}
