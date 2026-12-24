<?php
declare(strict_types=1);

namespace Fmb\Controllers;

use Fmb\Guard;
use Fmb\View;

/** The public homepage (src/app/page.tsx). Signed-in visitors see "My account" in place of Log in / Enroll. */
final class HomeController
{
    public static function landing(): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo View::render('home/landing', ['signedIn' => Guard::user() !== null]);
    }
}
