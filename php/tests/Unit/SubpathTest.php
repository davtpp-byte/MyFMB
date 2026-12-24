<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';

use Fmb\Http;
use Fmb\Session;
use Fmb\Telegram\Config;

/**
 * The application can live in a folder of the domain (FMB_BASE_PATH, for example /fmb.com).
 * Every generated URL, redirect and cookie must carry that folder, and invalid values must fail closed.
 * No network and no database.
 */
final class SubpathTest
{
    private const KEYS = ['FMB_BASE_PATH', 'APP_BASE_URL', 'FMB_ENVIRONMENT', 'TELEGRAM_MODE',
        'TELEGRAM_ADMIN_USER_ID', 'TELEGRAM_ADMIN_CHAT_ID', 'TELEGRAM_ADMIN_DB_USER_ID', 'TELEGRAM_WEBHOOK_SECRET'];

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

    public function testRootInstallationHasNoPrefixAndRootCookiePath(): void
    {
        $this->set([]);
        Assert::same('', Http::basePath());
        Assert::same('/login', Http::url('/login'));
        Assert::same('/', Http::cookiePath());
        $this->set(['FMB_BASE_PATH' => '/']);
        Assert::same('', Http::basePath(), 'a lone slash means the root');
    }

    public function testSubfolderPrefixesEveryUrlAndScopesCookies(): void
    {
        $this->set(['FMB_BASE_PATH' => '/fmb.com']);
        Assert::same('/fmb.com', Http::basePath());
        Assert::same('/fmb.com/login', Http::url('/login'));
        Assert::same('/fmb.com/accounts/12', Http::url('/accounts/12'));
        Assert::same('/fmb.com/', Http::url('/'), 'root maps to the folder with a trailing slash');
        Assert::same('/fmb.com/', Http::cookiePath(), 'session cookies are sent only under the folder');
    }

    public function testNestedFolderIsAccepted(): void
    {
        $this->set(['FMB_BASE_PATH' => '/apps/fmb.com']);
        Assert::same('/apps/fmb.com/dashboard', Http::url('/dashboard'));
    }

    public function testInvalidBasePathFailsClosed(): void
    {
        foreach (['/fmb.com/', 'fmb.com', '/a/../b', '/fmb com', '/fmb.com?x=1', 'https://acctfolder.click/fmb.com', '//evil.example'] as $bad) {
            $this->set(['FMB_BASE_PATH' => $bad]);
            Assert::throws(\RuntimeException::class, static fn () => Http::basePath(), "rejects {$bad}");
        }
    }

    public function testUrlRequiresAnApplicationPath(): void
    {
        $this->set(['FMB_BASE_PATH' => '/fmb.com']);
        Assert::throws(\InvalidArgumentException::class, static fn () => Http::url('login'), 'relative path refused');
        Assert::throws(\InvalidArgumentException::class, static fn () => Http::url(''), 'empty path refused');
    }

    public function testSessionCookieNamesAreApplicationSpecific(): void
    {
        // Distinct from the names used by other applications on the same domain.
        Assert::same('fmb_bank_session', Session::COOKIE);
        Assert::same('fmb_bank_csrf', Session::ANON_CSRF_COOKIE);
    }

    public function testTelegramDashboardLinkUsesOriginPlusFolder(): void
    {
        $this->set(['FMB_BASE_PATH' => '/fmb.com', 'APP_BASE_URL' => 'https://acctfolder.click/']);
        Assert::same('https://acctfolder.click/fmb.com/admin?view=approvals', Config::dashboardUrl('approvals'));
    }

    public function testTelegramDashboardLinkAtRoot(): void
    {
        $this->set(['APP_BASE_URL' => 'https://example.test']);
        Assert::same('https://example.test/admin?view=approvals', Config::dashboardUrl('approvals'));
    }

    public function testAppBaseUrlWithAFolderIsReported(): void
    {
        $this->set(['FMB_BASE_PATH' => '/fmb.com', 'APP_BASE_URL' => 'https://acctfolder.click/fmb.com', 'TELEGRAM_MODE' => 'off']);
        Assert::true(in_array('base-url-has-path', Config::problems(), true), 'a folder in APP_BASE_URL is an error');
        $this->set(['APP_BASE_URL' => 'https://acctfolder.click', 'TELEGRAM_MODE' => 'off']);
        Assert::false(in_array('base-url-has-path', Config::problems(), true), 'origin only is fine');
    }

    /** Every link in a view must go through url(): a literal root-relative attribute would ignore the folder. */
    public function testNoViewHasALiteralRootRelativeLink(): void
    {
        $root = __DIR__ . '/../../app/views';
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            if (preg_match('#(href|action|src)="/#', $text) === 1) {
                $offenders[] = $file->getFilename();
            }
        }
        Assert::same([], $offenders, 'views must use e(url(...)) for root-relative links');
    }
}
