<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Env;

final class EnvTest
{
    public function testParsesQuotesCommentsAndIgnoresLowercaseKeys(): void
    {
        $parsed = Env::parse("# comment\n\nFMB_TEST_A=plain value\nFMB_TEST_B=\"quoted\"\nFMB_TEST_C='single'\nlowercase=ignored\nFMB_TEST_D=a=b\r\n");
        Assert::same(['FMB_TEST_A' => 'plain value', 'FMB_TEST_B' => 'quoted', 'FMB_TEST_C' => 'single', 'FMB_TEST_D' => 'a=b'], $parsed);
    }

    public function testMissingFileIsNotFatal(): void
    {
        Env::load('/nonexistent/path/.env');
        Assert::null(Env::get('FMB_DEFINITELY_NOT_SET_XYZ'));
    }
}
