<?php
declare(strict_types=1);

namespace FmbTest;

/**
 * POST /session/touch (the keep-alive from shell.js): 200 {"ok":true} only for a signed-in session with its CSRF token;
 * anything else answers 401 {"ok":false}, which makes the page sign the visitor out. Run as real sessions in a child
 * process (admin-guard-child.php), so the JSON body is what the browser would receive.
 */
final class SessionEndpointsTest
{
    /** @param array<string,mixed> $spec */
    private static function touch(array $spec): string
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/admin-guard-child.php') . ' ' . escapeshellarg(json_encode($spec + ['action' => 'sessionTouch', 'post' => []], JSON_THROW_ON_ERROR));
        $out = (string) shell_exec($cmd . ' 2>&1');
        if (!str_contains($out, 'CHILD-END')) {
            throw new \RuntimeException('touch child did not finish: ' . substr($out, 0, 400));
        }
        return $out;
    }

    public function testSignedInCustomerWithItsTokenIsKeptAlive(): void
    {
        Support::reset();
        $customer = Support::user('CUSTOMER', 'APPROVED', true);
        $out = self::touch(['actorId' => $customer, 'csrf' => 'use-session']);
        Assert::true(str_contains($out, '{"ok":true}'), 'touch with a session and its token answers ok: ' . substr($out, 0, 200));
    }

    public function testWrongTokenIsRefused(): void
    {
        Support::reset();
        $customer = Support::user('CUSTOMER', 'APPROVED', true);
        $out = self::touch(['actorId' => $customer, 'csrf' => 'bogus']);
        Assert::true(str_contains($out, '{"ok":false}'), 'touch with a wrong token answers not ok');
    }

    public function testNoSessionIsRefused(): void
    {
        Support::reset();
        $out = self::touch(['actorId' => 0, 'session' => false, 'csrf' => 'bogus']);
        Assert::true(str_contains($out, '{"ok":false}'), 'touch without a session answers not ok');
    }
}
