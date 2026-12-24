<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';

/**
 * Live Telegram policy (baseline hotfixes, kept by every later package):
 *  - the live webhook acknowledges updates and never calls the action handler (Webhook::handle);
 *  - outgoing messages carry only the dashboard link, never Approve/Reject callback buttons;
 *  - the real sender uses the cURL client and does not use URL wrappers, because the host disables allow_url_fopen.
 *    As supplied by the host, HttpTransport.php is a loader (it requires Transport.php), and the sender class is in
 *    Transport.php next to the Transport interface. The two files are replaced together.
 *  - the four live Telegram files in the release equal the supplied hotfix bytes (php/tests/fixtures/live-telegram).
 * Source checks read the release files directly. No network and no database.
 */
final class TelegramNotificationsOnlyTest
{
    private static function source(string $relative): string
    {
        $text = file_get_contents(__DIR__ . '/../../app/' . $relative);
        if ($text === false) {
            throw new \RuntimeException('cannot read ' . $relative);
        }
        return $text;
    }

    public function testTheLiveWebhookNeverCallsTheActionHandler(): void
    {
        $controller = self::source('src/Fmb/Controllers/TelegramController.php');
        $start = strpos($controller, 'public static function webhook(): void');
        $end = strpos($controller, '/** Administrator screen');
        Assert::true($start !== false && $end !== false && $end > $start, 'webhook method located');
        $webhook = substr($controller, (int) $start, (int) $end - (int) $start);
        Assert::false(str_contains($webhook, 'Webhook::handle'), 'the live webhook does not run Telegram actions');
        Assert::true(str_contains($webhook, "\$result = ['ok' => true];"), 'the live webhook acknowledges updates');
        Assert::true(str_contains($webhook, 'x-telegram-bot-api-secret-token') || str_contains($webhook, 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'), 'the secret header is still checked');
        Assert::true(str_contains($webhook, 'Config::webhookSecretValid'), 'the secret is still compared');
    }

    public function testOutgoingMessagesHaveNoCallbackButtons(): void
    {
        $outbox = self::source('src/Fmb/Telegram/Outbox.php');
        Assert::false(str_contains($outbox, 'Callbacks::button('), 'no approve/reject callback buttons are built into messages');
        Assert::true(str_contains($outbox, 'Callbacks::link('), 'the dashboard link is kept');
    }

    public function testTheRealSenderUsesCurlAndNoUrlWrappers(): void
    {
        $sender = self::source('src/Fmb/Telegram/Transport.php');
        Assert::true(str_contains($sender, 'new CurlBotApi('), 'delivery goes through the cURL client');
        Assert::false(str_contains($sender, 'file_get_contents'), 'no file_get_contents (allow_url_fopen is off on the host)');
        Assert::false(str_contains($sender, 'stream_context'), 'no stream contexts');
        Assert::false(str_contains($sender, 'fopen('), 'no fopen URL access');
        $curl = self::source('src/Fmb/Telegram/CurlBotApi.php');
        Assert::true(str_contains($curl, 'CURLOPT_SSL_VERIFYPEER => true'), 'certificate verification stays on');
        Assert::true(str_contains($curl, 'CURLOPT_SSL_VERIFYHOST => 2'), 'host verification stays on');
    }

    public function testHttpTransportFileIsTheLoaderForTheSupplyPair(): void
    {
        $loader = self::source('src/Fmb/Telegram/HttpTransport.php');
        Assert::true(str_contains($loader, "require_once __DIR__ . '/Transport.php';"), 'the loader requires Transport.php');
        Assert::false(str_contains($loader, 'class HttpTransport'), 'the loader does not redefine the class');
        $pair = self::source('src/Fmb/Telegram/Transport.php');
        Assert::true(str_contains($pair, 'interface Transport'), 'Transport.php declares the interface');
        Assert::true(str_contains($pair, 'final class HttpTransport implements Transport'), 'Transport.php declares the sender class');
    }

    public function testTheReleaseCarriesTheSuppliedHotfixBytes(): void
    {
        $fixtures = __DIR__ . '/../fixtures/live-telegram/';
        $pairs = [
            'TelegramController.php' => 'src/Fmb/Controllers/TelegramController.php',
            'Outbox.php' => 'src/Fmb/Telegram/Outbox.php',
            'Transport.php' => 'src/Fmb/Telegram/Transport.php',
            'HttpTransport.php' => 'src/Fmb/Telegram/HttpTransport.php',
        ];
        foreach ($pairs as $supplied => $release) {
            Assert::same(hash_file('sha256', $fixtures . $supplied), hash_file('sha256', __DIR__ . '/../../app/' . $release), "{$release} equals the supplied {$supplied}");
        }
    }

    public function testTheSenderClassLoadsFromItsOwnFileWithUrlWrappersOff(): void
    {
        // Clean bootstrap in a child process, the way the host runs: allow_url_fopen off, autoload by class name.
        $script = 'require ' . var_export(__DIR__ . '/../../app/bootstrap.php', true)
            . '; echo class_exists(\'Fmb\\\\Telegram\\\\HttpTransport\') ? "LOADED" : "MISSING";';
        $cmd = escapeshellarg(PHP_BINARY) . ' -d allow_url_fopen=0 -r ' . escapeshellarg($script);
        $output = [];
        exec($cmd . ' 2>&1', $output, $code);
        Assert::same(0, $code, 'child process exits cleanly');
        Assert::same('LOADED', trim(implode("\n", $output)), 'HttpTransport autoloads from HttpTransport.php');
    }
}
