<?php
declare(strict_types=1);

namespace FmbTest;

use Fmb\Http;

/** Redirect targets must stay on this site: no protocol-relative hosts, no schemes, and a single optional fragment. */
final class HttpRedirectTest
{
    public function testSameSitePathsAreKept(): void
    {
        Assert::same('/admin?notice=credit-submitted&count=1', Http::safePath('/admin?notice=credit-submitted&count=1'));
        Assert::same('/admin?notice=bulk#payments', Http::safePath('/admin?notice=bulk#payments'), 'one fragment is allowed');
        Assert::same('/admin#credit', Http::safePath('/admin#credit'));
        Assert::same('/dashboard', Http::safePath('/dashboard'));
    }

    public function testProtocolRelativeAndAbsoluteTargetsFallBackToRoot(): void
    {
        Assert::same('/', Http::safePath('//evil.example/steal'), 'protocol-relative host');
        Assert::same('/', Http::safePath('https://evil.example/'), 'absolute URL');
        Assert::same('/', Http::safePath('/admin#a#b'), 'two fragments');
        Assert::same('/', Http::safePath('javascript:alert(1)'), 'scheme');
        Assert::same('/', Http::safePath('/admin<script>'), 'markup');
    }
}
