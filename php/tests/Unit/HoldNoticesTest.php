<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/../Assert.php';

use Fmb\Controllers\AdminController;
use Fmb\Notices;

/**
 * Every outgoing-funds hold code that the code can return must have a visible notice.
 * Codes are read from the source files, so a new code without text fails this test.
 */
final class HoldNoticesTest
{
    private const SOURCE_DIR = __DIR__ . '/../../app/src/Fmb';

    /** @return list<string> */
    private static function codesIn(string $file): array
    {
        $text = (string) file_get_contents(self::SOURCE_DIR . '/' . $file);
        preg_match_all("/'((?:hold-[a-z-]+)|account-held)'/", $text, $m);
        return array_values(array_unique($m[1]));
    }

    /** @return array{text:string,error:bool}|null */
    private static function adminNotice(string $code): ?array
    {
        $previous = $_GET['notice'] ?? null;
        $_GET['notice'] = $code;
        try {
            $method = new \ReflectionMethod(AdminController::class, 'notice');
            /** @var array{text:string,error:bool}|null $result */
            $result = $method->invoke(null);
            return $result;
        } finally {
            if ($previous === null) {
                unset($_GET['notice']);
            } else {
                $_GET['notice'] = $previous;
            }
        }
    }

    public function testEveryHoldCodeHasANoticeText(): void
    {
        $codes = array_values(array_unique(array_merge(
            self::codesIn('AccountHolds.php'),
            self::codesIn('Controllers/AdminController.php'),
        )));
        Assert::true(count($codes) >= 11, 'the inventory found the hold codes (' . count($codes) . ')');
        foreach ($codes as $code) {
            if ($code === 'account-held') {
                $notice = Notices::get($code, true);
            } else {
                $notice = self::adminNotice($code);
            }
            Assert::true($notice !== null, "notice text exists for {$code}");
            Assert::true(is_string($notice['text'] ?? null) && $notice['text'] !== '', "non-empty text for {$code}");
        }
    }

    public function testSuccessAndErrorNoticesAreMarkedCorrectly(): void
    {
        $placed = self::adminNotice('hold-placed');
        Assert::true($placed !== null && $placed['error'] === false, 'hold-placed is a success notice');
        $released = self::adminNotice('hold-released');
        Assert::true($released !== null && $released['error'] === false, 'hold-released is a success notice');
        $overdue = self::adminNotice('hold-overdue-ack');
        Assert::true($overdue !== null && $overdue['error'] === true, 'hold-overdue-ack is an error notice');
        $locked = self::adminNotice('hold-admin-locked');
        Assert::true($locked !== null && $locked['error'] === true, 'hold-admin-locked is an error notice');
    }

    public function testQueryIsRestoredAfterLookup(): void
    {
        unset($_GET['notice']);
        self::adminNotice('hold-placed');
        Assert::false(isset($_GET['notice']), 'the notice query is restored');
    }
}
