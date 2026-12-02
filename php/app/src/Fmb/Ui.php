<?php
declare(strict_types=1);

namespace Fmb;

/** Markup helpers that mirror src/components/ui.tsx (Panel, SeeAllLink). */
final class Ui
{
    /** Mirrors Panel: title header (optional action) and a body wrapper. */
    public static function panel(?string $title, string $bodyHtml, string $actionHtml = '', string $bodyClass = 'p-5', string $className = ''): string
    {
        $header = '';
        if ($title !== null && $title !== '') {
            $header = '<header class="flex items-center justify-between border-b border-gray-200 bg-gray-50 px-5 py-3">'
                . '<h2 class="text-[15px] font-bold text-bank-navy">' . e($title) . '</h2>' . $actionHtml . '</header>';
        }
        return '<section class="border border-gray-300 bg-white shadow-panel ' . e($className) . '">'
            . $header . '<div class="' . e($bodyClass) . '">' . $bodyHtml . '</div></section>';
    }

    /** Mirrors SeeAllLink. */
    public static function seeAll(string $href, string $label = 'View all'): string
    {
        return '<a href="' . e(url($href)) . '" class="text-[11.5px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark">'
            . e($label) . ' &gt;</a>';
    }
}
