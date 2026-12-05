<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';

use Fmb\Telegram\Config;

/** Telegram mode selection: default off, explicit environments, no silent fallback. No network, no database. */
final class TelegramConfigTest
{
    private const KEYS = [
        'FMB_ENVIRONMENT', 'TELEGRAM_MODE', 'TELEGRAM_ADMIN_USER_ID', 'TELEGRAM_ADMIN_CHAT_ID',
        'TELEGRAM_ADMIN_DB_USER_ID', 'TELEGRAM_WEBHOOK_SECRET', 'TELEGRAM_BOT_TOKEN', 'APP_BASE_URL',
    ];
    private const SECRET = '0123456789abcdef0123456789abcdef';

    public function setUp(): void
    {
        $this->set([]);
    }

    public function tearDown(): void
    {
        $this->set([]);
    }

    /** @param array<string,string> $values unset keys are cleared */
    private function set(array $values): void
    {
        foreach (self::KEYS as $key) {
            putenv($key . '=' . ($values[$key] ?? ''));
        }
    }

    /** @return array<string,string> */
    private function admin(): array
    {
        return [
            'TELEGRAM_ADMIN_USER_ID' => '424242', 'TELEGRAM_ADMIN_CHAT_ID' => '424242',
            'TELEGRAM_ADMIN_DB_USER_ID' => '7', 'TELEGRAM_WEBHOOK_SECRET' => self::SECRET,
        ];
    }

    public function testDefaultsAreOffAndProduction(): void
    {
        Assert::same('off', Config::mode());
        Assert::same('production', Config::environment());
        Assert::false(Config::ready(), 'nothing may be queued for delivery by default');
        Assert::same([], Config::problems());
    }

    public function testUnknownEnvironmentIsTreatedAsProduction(): void
    {
        $this->set(array_merge($this->admin(), ['FMB_ENVIRONMENT' => 'staging-ish', 'TELEGRAM_MODE' => 'mock']));
        Assert::same('production', Config::environment());
        Assert::same('invalid', Config::mode(), 'mock is refused outside development and test');
    }

    public function testUnknownModeIsInvalidNotOff(): void
    {
        $this->set(array_merge($this->admin(), ['TELEGRAM_MODE' => 'netlify']));
        Assert::same('invalid', Config::mode());
        Assert::false(Config::ready());
        Assert::same(['mode-unknown'], Config::problems());
    }

    public function testMockOnlyInDevelopmentOrTest(): void
    {
        $this->set(array_merge($this->admin(), ['FMB_ENVIRONMENT' => 'production', 'TELEGRAM_MODE' => 'mock']));
        Assert::same('invalid', Config::mode(), 'production rejects mock');
        $this->set(array_merge($this->admin(), ['FMB_ENVIRONMENT' => 'development', 'TELEGRAM_MODE' => 'mock']));
        Assert::same('mock', Config::mode());
        Assert::true(Config::ready());
        $this->set(array_merge($this->admin(), ['FMB_ENVIRONMENT' => 'test', 'TELEGRAM_MODE' => 'mock']));
        Assert::same('mock', Config::mode());
    }

    public function testMockWithIncompleteSettingsIsInvalidNeverMock(): void
    {
        $this->set(['FMB_ENVIRONMENT' => 'test', 'TELEGRAM_MODE' => 'mock']);
        Assert::same('invalid', Config::mode());
        Assert::true(in_array('admin-user-missing', Config::problems(), true));
        Assert::true(in_array('webhook-secret-too-short', Config::problems(), true));
    }

    public function testLiveRequiresEverySettingAndNeverDowngrades(): void
    {
        $full = array_merge($this->admin(), [
            'FMB_ENVIRONMENT' => 'production', 'TELEGRAM_MODE' => 'live',
            'TELEGRAM_BOT_TOKEN' => '123456:fake-token', 'APP_BASE_URL' => 'https://bank.example.test',
        ]);
        $this->set($full);
        Assert::same('live', Config::mode(), 'complete live configuration');
        Assert::true(Config::ready());

        foreach (['TELEGRAM_BOT_TOKEN', 'APP_BASE_URL', 'TELEGRAM_ADMIN_CHAT_ID'] as $missing) {
            $partial = $full;
            $partial[$missing] = '';
            $this->set($partial);
            Assert::same('invalid', Config::mode(), "missing {$missing} blocks live");
            Assert::false(Config::ready(), "missing {$missing} is not ready");
        }
        $plainHttp = array_merge($full, ['APP_BASE_URL' => 'http://bank.example.test']);
        $this->set($plainHttp);
        Assert::true(in_array('base-url-not-https', Config::problems(), true), 'live needs https');
    }

    public function testProblemsNameCodesOnly(): void
    {
        $this->set(['FMB_ENVIRONMENT' => 'production', 'TELEGRAM_MODE' => 'live', 'TELEGRAM_BOT_TOKEN' => 'SECRET-TOKEN-VALUE']);
        foreach (Config::problems() as $code) {
            Assert::false(str_contains($code, 'SECRET-TOKEN-VALUE'), 'problem codes never echo values');
        }
    }

    public function testWebhookSecretMustMatchExactly(): void
    {
        $this->set($this->admin());
        Assert::false(Config::webhookSecretValid(null), 'no header');
        Assert::false(Config::webhookSecretValid(''), 'empty header');
        Assert::false(Config::webhookSecretValid(substr(self::SECRET, 0, 31)), 'prefix');
        Assert::false(Config::webhookSecretValid(self::SECRET . 'x'), 'extended value');
        Assert::true(Config::webhookSecretValid(self::SECRET), 'exact match');
        $this->set(['TELEGRAM_WEBHOOK_SECRET' => 'too-short']);
        Assert::false(Config::webhookSecretValid('too-short'), 'short secrets are never accepted');
    }

    public function testOnlyTheConfiguredAdministratorIsTrusted(): void
    {
        $this->set(array_merge($this->admin(), ['FMB_ENVIRONMENT' => 'test', 'TELEGRAM_MODE' => 'mock']));
        Assert::true(Config::senderAuthorized('424242', '424242', 'private'), 'configured admin, private chat');
        Assert::false(Config::senderAuthorized('999', '424242', 'private'), 'other user');
        Assert::false(Config::senderAuthorized('424242', '555', 'private'), 'other chat');
        Assert::false(Config::senderAuthorized('424242', '424242', 'group'), 'group chat');
        $this->set([]);
        Assert::false(Config::senderAuthorized('424242', '424242', 'private'), 'nothing is trusted while off');
    }
}
