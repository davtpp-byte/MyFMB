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

    /** Mirrors PageHeader (src/components/transactions.tsx). $actionsHtml is optional. */
    public static function pageHeader(string $title, ?string $subtitle = null, string $actionsHtml = ''): string
    {
        $sub = $subtitle !== null && $subtitle !== '' ? '<p class="mt-1 text-[12px] text-gray-500">' . e($subtitle) . '</p>' : '';
        $actions = $actionsHtml !== '' ? '<div class="flex flex-wrap items-center gap-2.5">' . $actionsHtml . '</div>' : '';
        return '<div class="mb-5 border-b border-gray-300 pb-4"><div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">'
            . '<div><h1 class="text-[24px] font-bold leading-tight text-bank-navy">' . e($title) . '</h1>' . $sub . '</div>'
            . $actions . '</div></div>';
    }

    /** Mirrors Input (src/components/ui.tsx). The id is the label lower-cased with spaces as hyphens. */
    public static function input(string $name, string $label, string $value = '', string $placeholder = '', string $iconHtml = ''): string
    {
        $id = strtolower((string) preg_replace('/\s+/', '-', $label));
        $icon = $iconHtml !== '' ? '<div class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-gray-500">' . $iconHtml . '</div>' : '';
        return '<div class="w-full"><label for="' . e($id) . '" class="mb-1 block text-[12px] font-bold text-gray-700">' . e($label) . '</label>'
            . '<div class="relative">' . $icon
            . '<input id="' . e($id) . '" name="' . e($name) . '" type="text" value="' . e($value) . '" placeholder="' . e($placeholder) . '" class="h-10 w-full rounded border bg-white px-3 text-[16px] text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-2 sm:text-[14px] '
            . ($iconHtml !== '' ? 'pl-9 ' : '') . 'border-gray-400 focus:border-bank-blue focus:ring-blue-100">'
            . '</div></div>';
    }

    /** Mirrors Select (src/components/ui.tsx). $options is a list of [value, label]; $selected is the current value. */
    public static function select(string $name, string $label, array $options, string $selected): string
    {
        $id = strtolower((string) preg_replace('/\s+/', '-', $label));
        $opts = '';
        foreach ($options as [$value, $text]) {
            $opts .= '<option value="' . e($value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . e($text) . '</option>';
        }
        return '<div class="w-full"><label for="' . e($id) . '" class="mb-1 block text-[12px] font-bold text-gray-700">' . e($label) . '</label>'
            . '<select id="' . e($id) . '" name="' . e($name) . '" class="h-10 w-full rounded border border-gray-400 bg-white px-2.5 text-[16px] text-gray-900 focus:border-bank-blue focus:outline-none focus:ring-2 focus:ring-blue-100 sm:text-[14px]">'
            . $opts . '</select></div>';
    }

    /** Mirrors Button (src/components/ui.tsx). Only the variants and sizes the ported pages use. */
    public static function button(string $label, string $variant = 'navy', string $size = 'lg', string $className = '', string $type = 'submit'): string
    {
        $variants = [
            'red' => 'bg-bank-red text-white border border-bank-red hover:bg-bank-redDark focus-visible:ring-bank-red',
            'navy' => 'bg-bank-navy text-white border border-bank-navy hover:bg-bank-navyDark focus-visible:ring-bank-navy',
            'outline' => 'border border-gray-400 bg-white text-bank-navy hover:bg-gray-50 focus-visible:ring-gray-400',
        ];
        $sizes = ['sm' => 'h-8 px-3 text-[12px]', 'md' => 'h-10 px-5 text-[13px]', 'lg' => 'h-11 px-7 text-[14px]'];
        return '<button type="' . e($type) . '" class="inline-flex items-center justify-center gap-2 rounded font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-60 '
            . $variants[$variant] . ' ' . $sizes[$size] . ' ' . e($className) . '">' . e($label) . '</button>';
    }
}
