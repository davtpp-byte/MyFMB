<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Guard;
use Fmb\View;

/** Pages ported from the original app's help, services and enrollment routes. */
final class PagesController
{
    public static function help(): void
    {
        $user = Guard::requireUser();
        self::send('pages/help', 'Help & Support — FMB', $user);
    }

    public static function services(): void
    {
        $user = Guard::requireUser();
        self::send('pages/services', 'Services — FMB', $user);
    }

    public static function enrollmentPending(): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page('Enrollment received — FMB', 'pages/enrollment_pending', [], ['user' => null, 'mode' => 'NORMAL', 'admin' => false]);
    }

    /** @param array<string,mixed> $user */
    private static function send(string $template, string $title, array $user): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::page($title, $template, ['user' => $user], [
            'user' => $user,
            'mode' => 'NORMAL',
            'admin' => $user['role'] === 'ADMIN',
        ]);
    }
}
