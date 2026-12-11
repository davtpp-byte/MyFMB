<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';

use Fmb\Telegram\BotApi;
use Fmb\Telegram\WebhookRegistration;
use RuntimeException;

/**
 * The webhook registration helper. No network and no database: the Bot API is replaced by a fake, and the CLI is only
 * run on refusal paths that never reach the network.
 */
final class TelegramRegistrationTest
{
    private const TOKEN = '123456:TOKEN-SENTINEL-abcdefghijklmnop';
    private const SECRET = 'SECRET-SENTINEL-0123456789abcdefghijk';
    private const ENDPOINT = 'https://acctfolder.click/fmb.com/telegram/webhook';
    private const KEYS = ['APP_BASE_URL', 'FMB_BASE_PATH', 'TELEGRAM_BOT_TOKEN', 'TELEGRAM_WEBHOOK_SECRET'];

    public function setUp(): void
    {
        $this->set(['APP_BASE_URL' => 'https://acctfolder.click', 'FMB_BASE_PATH' => '/fmb.com',
            'TELEGRAM_BOT_TOKEN' => self::TOKEN, 'TELEGRAM_WEBHOOK_SECRET' => self::SECRET]);
    }

    public function tearDown(): void
    {
        $this->set([]);
    }

    /** @param array<string,string> $values */
    private function set(array $values): void
    {
        foreach (self::KEYS as $key) {
            putenv($key . '=' . ($values[$key] ?? ''));
        }
    }

    /** A Bot API that records calls. $behaviour decides each response. */
    private function fake(callable $behaviour): BotApi
    {
        return new class ($behaviour) implements BotApi {
            /** @var list<array{0:string,1:array<string,string>}> */
            public array $calls = [];

            public function __construct(private $behaviour)
            {
            }

            public function call(string $method, array $params): array
            {
                $this->calls[] = [$method, $params];
                return ($this->behaviour)($method, $params);
            }
        };
    }

    private function acceptingBehaviour(string $url, int $pending = 4): callable
    {
        return static function (string $method) use ($url, $pending): array {
            if ($method === 'setWebhook') {
                return ['http_status' => 200, 'ok' => true, 'result' => true];
            }
            return ['http_status' => 200, 'ok' => true, 'result' => [
                'url' => $url, 'has_custom_certificate' => false, 'pending_update_count' => $pending,
                'allowed_updates' => ['callback_query'], 'last_error_date' => 1700000000,
                'last_error_message' => 'Wrong response: contains ' . self::TOKEN,
            ]];
        };
    }

    public function testEndpointIsDerivedFromTheInstalledConfiguration(): void
    {
        Assert::same(self::ENDPOINT, WebhookRegistration::endpoint(), 'origin plus folder plus route');
        $this->set(['APP_BASE_URL' => 'https://acctfolder.click/', 'FMB_BASE_PATH' => '/fmb.com']);
        Assert::same(self::ENDPOINT, WebhookRegistration::endpoint(), 'a trailing slash on the origin is tolerated');
        $this->set(['APP_BASE_URL' => 'https://acctfolder.click', 'FMB_BASE_PATH' => '']);
        Assert::same('https://acctfolder.click/telegram/webhook', WebhookRegistration::endpoint(), 'no folder at the domain root');
    }

    public function testEndpointRefusesFolderInOriginInsecureOriginAndBadFolder(): void
    {
        $cases = [
            ['APP_BASE_URL' => 'https://acctfolder.click/fmb.com', 'FMB_BASE_PATH' => '/fmb.com', 'code' => 'origin-invalid'],
            ['APP_BASE_URL' => 'http://acctfolder.click', 'FMB_BASE_PATH' => '/fmb.com', 'code' => 'origin-invalid'],
            ['APP_BASE_URL' => 'https://acctfolder.click?x=1', 'FMB_BASE_PATH' => '/fmb.com', 'code' => 'origin-invalid'],
            ['APP_BASE_URL' => 'https://acctfolder.click', 'FMB_BASE_PATH' => '/fmb.com/', 'code' => 'base-path-invalid'],
            ['APP_BASE_URL' => 'https://acctfolder.click', 'FMB_BASE_PATH' => '/../etc', 'code' => 'base-path-invalid'],
        ];
        foreach ($cases as $case) {
            $this->set(['APP_BASE_URL' => $case['APP_BASE_URL'], 'FMB_BASE_PATH' => $case['FMB_BASE_PATH']]);
            $thrown = null;
            try {
                WebhookRegistration::endpoint();
            } catch (RuntimeException $e) {
                $thrown = $e->getMessage();
            }
            Assert::same($case['code'], $thrown, 'refused: ' . $case['APP_BASE_URL'] . ' ' . $case['FMB_BASE_PATH']);
        }
    }

    public function testPreflightNamesCodesAndNeverValues(): void
    {
        $this->set(['APP_BASE_URL' => 'https://acctfolder.click', 'FMB_BASE_PATH' => '/fmb.com']);
        Assert::same(['bot-token-missing', 'webhook-secret-too-short'], WebhookRegistration::preflight(), 'missing token and short secret');
        $this->setUp();
        Assert::same([], WebhookRegistration::preflight(), 'complete configuration has no problems');
    }

    public function testQueuedUpdatesArePreservedUnlessDroppedExplicitly(): void
    {
        $params = WebhookRegistration::setWebhookParams(self::ENDPOINT, self::SECRET, false);
        Assert::same('false', $params['drop_pending_updates'], 'default keeps queued updates');
        Assert::same('["callback_query"]', $params['allowed_updates'], 'only callback queries are requested');
        Assert::same(self::ENDPOINT, $params['url']);
        Assert::same('true', WebhookRegistration::setWebhookParams(self::ENDPOINT, self::SECRET, true)['drop_pending_updates']);
    }

    public function testVerifiedRegistrationReportsStatusWithoutTokenOrSecret(): void
    {
        $api = $this->fake($this->acceptingBehaviour(self::ENDPOINT, 4));
        $report = WebhookRegistration::run($api, self::ENDPOINT, self::SECRET, false);
        Assert::same('verified', $report['outcome']);
        Assert::same(4, $report['pending_update_count']);
        Assert::same('present', $report['last_error'], 'Telegram reported an error; only its presence is shown');
        Assert::same(['setWebhook', 'getWebhookInfo'], array_column($api->calls, 0), 'set, then verify');
        Assert::same(self::SECRET, $api->calls[0][1]['secret_token'], 'the secret is sent to Telegram, not printed');
        Assert::same('preserved', $report['queued_updates']);
        $text = WebhookRegistration::lines($report);
        Assert::false(str_contains($text, self::TOKEN), 'token never printed');
        Assert::false(str_contains($text, self::SECRET), 'secret never printed');
        Assert::false(str_contains($text, 'Wrong response'), 'Telegram error text never printed');
    }

    public function testAnotherUrlIsNotVerified(): void
    {
        $api = $this->fake($this->acceptingBehaviour('https://other.example/telegram/webhook'));
        $report = WebhookRegistration::run($api, self::ENDPOINT, self::SECRET, false);
        Assert::same('unverified', $report['outcome'], 'verification requires the expected URL');
    }

    public function testRejectedRegistrationStopsBeforeVerification(): void
    {
        $api = $this->fake(static fn (string $m): array => ['http_status' => 400, 'ok' => false, 'result' => null]);
        $report = WebhookRegistration::run($api, self::ENDPOINT, self::SECRET, false);
        Assert::same('failed', $report['outcome']);
        Assert::same(['setWebhook'], array_column($api->calls, 0), 'no getWebhookInfo after a rejection');
    }

    public function testTransportErrorsCannotLeakTokenOrBody(): void
    {
        $leaky = $this->fake(static function (): array {
            throw new RuntimeException('https://api.telegram.org/bot' . self::TOKEN . '/setWebhook returned: ' . self::SECRET);
        });
        $report = WebhookRegistration::run($leaky, self::ENDPOINT, self::SECRET, false);
        Assert::same('error', $report['outcome']);
        Assert::same('api-error', $report['error'], 'unrecognised text is replaced by a fixed category');
        $text = WebhookRegistration::lines($report);
        Assert::false(str_contains($text, self::TOKEN), 'token not in the failure report');
        Assert::false(str_contains($text, self::SECRET), 'secret not in the failure report');

        $categorised = $this->fake(static function (): array {
            throw new RuntimeException('network-error curl-errno=28');
        });
        Assert::same('network-error curl-errno=28', WebhookRegistration::run($categorised, self::ENDPOINT, self::SECRET, false)['error']);
    }

    public function testDroppingQueuedUpdatesIsReportedAndOnlyWhenRequested(): void
    {
        $api = $this->fake($this->acceptingBehaviour(self::ENDPOINT));
        $report = WebhookRegistration::run($api, self::ENDPOINT, self::SECRET, true);
        Assert::same('dropped-by-request', $report['queued_updates']);
        Assert::same('true', $api->calls[0][1]['drop_pending_updates']);
    }

    public function testTheCliRefusesWithoutNetworkAccess(): void
    {
        $script = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../bin/telegram-register-webhook.php');
        $run = static function (string $args) use ($script): array {
            exec($script . ' ' . $args . ' 2>&1', $out, $rc);
            return [$rc, implode("\n", $out)];
        };

        [$rc] = $run('');
        Assert::same(2, $rc, 'no --confirm: refused, nothing contacted');

        [$rc, $out] = $run('--confirm ' . escapeshellarg('--token=LEAK-ME-VALUE'));
        Assert::same(2, $rc, 'values on the command line are refused');
        Assert::false(str_contains($out, 'LEAK-ME-VALUE'), 'the refused argument is not echoed');

        $this->set(['APP_BASE_URL' => 'https://acctfolder.click', 'FMB_BASE_PATH' => '/fmb.com']);
        [$rc, $out] = $run('--confirm');
        Assert::same(1, $rc, 'incomplete configuration: refused before any request');
        Assert::true(str_contains($out, 'bot-token-missing'), 'the problem is named by code');
        $this->setUp();
    }

    public function testRegistrationIsNeverWiredIntoInstallOrMigration(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(
            glob($root . '/bin/*.php') ?: [],
            glob($root . '/app/src/Fmb/*.php') ?: [],
            glob($root . '/tests/setup/*') ?: [],
            glob($root . '/tests/rehearsal/*') ?: [],
            [$root . '/app/bootstrap.php', $root . '/app/routes.php']
        );
        foreach ($files as $file) {
            if (basename($file) === 'telegram-register-webhook.php') {
                continue;
            }
            $text = (string) file_get_contents($file);
            Assert::false(str_contains($text, 'telegram-register-webhook'), basename($file) . ' must not run the registration helper');
            Assert::false(str_contains($text, 'WebhookRegistration'), basename($file) . ' must not use the registration');
        }
        $bin = (string) file_get_contents($root . '/bin/telegram-register-webhook.php');
        Assert::true(str_contains($bin, "PHP_SAPI !== 'cli'"), 'CLI-only guard present');
    }
}
