<?php
declare(strict_types=1);

namespace Fmb;

/** Markup helpers that mirror src/components/ui.tsx (Panel, Input, Select, Button, Alert) and MoneyForms (ReviewSummary, ReviewLine). */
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

    /**
     * Mirrors Input (src/components/ui.tsx). The id is the label lower-cased with spaces as hyphens.
     * $o keys: value, placeholder, type, inputmode, required, maxlength, hint, icon (raw svg markup).
     */
    public static function input(string $name, string $label, array $o = []): string
    {
        $id = self::idFor($label);
        $icon = (string) ($o['icon'] ?? '');
        $iconHtml = $icon !== '' ? '<div class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-gray-500">' . $icon . '</div>' : '';
        $attrs = ' type="' . e((string) ($o['type'] ?? 'text')) . '" value="' . e((string) ($o['value'] ?? '')) . '"';
        if (isset($o['placeholder'])) {
            $attrs .= ' placeholder="' . e((string) $o['placeholder']) . '"';
        }
        if (isset($o['inputmode'])) {
            $attrs .= ' inputmode="' . e((string) $o['inputmode']) . '"';
        }
        if (isset($o['maxlength'])) {
            $attrs .= ' maxlength="' . (int) $o['maxlength'] . '"';
        }
        if (isset($o['min'])) {
            $attrs .= ' min="' . e((string) $o['min']) . '"';
        }
        foreach (['autocapitalize', 'autocorrect', 'spellcheck', 'minlength'] as $attr) {
            if (isset($o[$attr])) {
                $attrs .= ' ' . $attr . '=\"' . e((string) $o[$attr]) . '\"';
            }
        }
        foreach (['readonly', 'disabled'] as $flag) {
            if (!empty($o[$flag])) {
                $attrs .= ' ' . $flag;
            }
        }
        if (isset($o['data-testid'])) {
            $attrs .= ' data-testid=\"' . e((string) $o['data-testid']) . '\"';
        }
        if (isset($o['autocomplete'])) {
            $attrs .= ' autocomplete="' . e((string) $o['autocomplete']) . '"';
        }
        if (isset($o['max'])) {
            $attrs .= ' max="' . e((string) $o['max']) . '"';
        }
        if (isset($o['pattern'])) {
            $attrs .= ' pattern="' . e((string) $o['pattern']) . '"';
        }
        if (!empty($o['required'])) {
            $attrs .= ' required';
        }
        $hint = isset($o['hint']) ? '<p class="mt-1 text-[11px] text-gray-500">' . e((string) $o['hint']) . '</p>' : '';
        return '<div class="w-full"><label for="' . e($id) . '" class="mb-1 block text-[12px] font-bold text-gray-700">' . e($label) . '</label>'
            . '<div class="relative">' . $iconHtml
            . '<input id="' . e($id) . '" name="' . e($name) . '"' . $attrs . ' class="h-10 w-full rounded border bg-white px-3 text-[16px] text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-2 sm:text-[14px] '
            . ($icon !== '' ? 'pl-9 ' : '') . 'border-gray-400 focus:border-bank-blue focus:ring-blue-100">'
            . '</div>' . $hint . '</div>';
    }

    /**
     * Mirrors Select (src/components/ui.tsx). $options: list of [value, label] or [value, label, disabled].
     * $selected is the current value; $attrs is extra raw attribute text (e.g. data-* hooks).
     */
    public static function select(string $name, string $label, array $options, string $selected, bool $required = false, string $attrs = ''): string
    {
        $id = self::idFor($label);
        $opts = '';
        foreach ($options as $opt) {
            $value = (string) $opt[0];
            $disabled = !empty($opt[2]) ? ' disabled' : '';
            $opts .= '<option value="' . e($value) . '"' . ((string) $value === $selected ? ' selected' : '') . $disabled . '>' . e((string) $opt[1]) . '</option>';
        }
        return '<div class="w-full"><label for="' . e($id) . '" class="mb-1 block text-[12px] font-bold text-gray-700">' . e($label) . '</label>'
            . '<select id="' . e($id) . '" name="' . e($name) . '"' . ($required ? ' required' : '') . ' ' . $attrs
            . ' class="h-10 w-full rounded border border-gray-400 bg-white px-2.5 text-[16px] text-gray-900 focus:border-bank-blue focus:outline-none focus:ring-2 focus:ring-blue-100 sm:text-[14px]">'
            . $opts . '</select></div>';
    }

    /**
     * Mirrors Button (src/components/ui.tsx). $type submit|button; $extra is raw attribute text (name, value, aria-*).
     * $content is trusted markup (icons) and is not escaped; $label is escaped.
     */
    public static function button(string $label, string $variant = 'navy', string $size = 'lg', string $className = '', string $type = 'submit', string $extra = '', string $contentHtml = ''): string
    {
        $variants = [
            'red' => 'bg-bank-red text-white border border-bank-red hover:bg-bank-redDark focus-visible:ring-bank-red',
            'navy' => 'bg-bank-navy text-white border border-bank-navy hover:bg-bank-navyDark focus-visible:ring-bank-navy',
            'outline' => 'border border-gray-400 bg-white text-bank-navy hover:bg-gray-50 focus-visible:ring-gray-400',
        ];
        $sizes = ['sm' => 'h-8 px-3 text-[12px]', 'md' => 'h-10 px-5 text-[13px]', 'lg' => 'h-11 px-7 text-[14px]'];
        return '<button type="' . e($type) . '"' . ($extra !== '' ? ' ' . $extra : '') . ' class="inline-flex items-center justify-center gap-2 rounded font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-60 '
            . $variants[$variant] . ' ' . $sizes[$size] . ' ' . e($className) . '">' . $contentHtml . e($label) . '</button>';
    }

    /** Mirrors Alert (src/components/ui.tsx). $bodyHtml is escaped by the caller when it holds user text. */
    public static function alert(string $tone, ?string $title, string $bodyHtml): string
    {
        $tones = [
            'error' => 'border-bank-red bg-red-50 text-bank-red',
            'success' => 'border-emerald-600 bg-emerald-50 text-emerald-800',
            'info' => 'border-bank-blue bg-blue-50 text-bank-navy',
            'warn' => 'border-amber-500 bg-amber-50 text-amber-900',
        ];
        $head = $title !== null && $title !== '' ? '<p class="mb-0.5 font-bold">' . e($title) . '</p>' : '';
        return '<div class="flex items-start gap-2.5 border-l-4 border-y border-r px-4 py-2.5 text-[13px] ' . $tones[$tone] . '"><div>' . $head . $bodyHtml . '</div></div>';
    }

    /**
     * Mirrors PasswordInput (src/components/ui.tsx): the input with a Show / Hide toggle. php/public/assets/shell.js
     * flips the type when the toggle is pressed; $toggleLabel names the field in the button's aria-label.
     */
    public static function passwordInput(string $name, string $label, string $toggleLabel, array $o = []): string
    {
        $id = self::idFor($label);
        $attrs = '';
        foreach (['autocomplete' => 'autocomplete', 'placeholder' => 'placeholder'] as $key => $attr) {
            if (isset($o[$key])) {
                $attrs .= ' ' . $attr . '="' . e((string) $o[$key]) . '"';
            }
        }
        if (!empty($o['required'])) {
            $attrs .= ' required';
        }
        return '<div class="w-full"><label for="' . e($id) . '" class="mb-1 block text-[12px] font-bold text-gray-700">' . e($label) . '</label>'
            . '<div class="relative"><input id="' . e($id) . '" name="' . e($name) . '" type="password" autocapitalize="none" autocorrect="off" spellcheck="false" aria-controls="' . e($id) . '"' . $attrs
            . ' class="h-10 w-full rounded border border-gray-400 bg-white px-3 pr-16 text-[16px] text-gray-900 placeholder:text-gray-400 focus:outline-none focus:border-bank-blue focus:ring-2 focus:ring-blue-100 sm:text-[14px]">'
            . '<div class="absolute inset-y-0 right-1 flex items-center"><button type="button" data-password-toggle="' . e($id) . '" data-password-noun="' . e($toggleLabel) . '" aria-label="Show ' . e($toggleLabel) . '" aria-controls="' . e($id) . '"'
            . ' data-testid="password-toggle-' . e($id) . '" class="h-8 rounded px-2 text-[12px] font-semibold text-bank-link underline underline-offset-2 hover:text-bank-blueDark focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-bank-blue focus-visible:ring-offset-1">Show</button></div>'
            . '</div></div>';
    }

    /** Mirrors Badge (src/components/ui.tsx). $tone: gray|green|amber|red|navy. $labelHtml is escaped by the caller. */
    public static function badge(string $tone, string $label): string
    {
        $tones = [
            'gray' => 'bg-gray-200 text-gray-700',
            'green' => 'bg-emerald-100 text-emerald-800',
            'amber' => 'bg-amber-100 text-amber-800',
            'red' => 'bg-red-100 text-bank-red',
            'navy' => 'bg-bank-sand text-bank-navy',
        ];
        return '<span class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ' . $tones[$tone] . '">' . e($label) . '</span>';
    }

    /** Mirrors ReviewSummary (src/components/MoneyForms.tsx). $bodyHtml holds ReviewLine rows. */
    public static function reviewSummary(string $title, string $bodyHtml): string
    {
        return '<div class="border border-gray-300 bg-white"><div class="flex items-center gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3 text-[13px] font-bold text-bank-navy">'
            . Icons::svg('CheckCircle2', 'h-4 w-4 text-bank-red') . ' ' . e($title) . '</div>'
            . '<div class="space-y-3 px-4 py-4">' . $bodyHtml . '</div></div>';
    }

    /** Mirrors ReviewLine (src/components/MoneyForms.tsx). */
    public static function reviewLine(string $label, string $value, bool $strong = false): string
    {
        $cls = $strong ? 'text-[15px] font-bold tabular-nums text-bank-navy' : 'font-semibold text-gray-900';
        return '<div class="flex items-start justify-between gap-4 text-[12px]"><span class="text-gray-500">' . e($label) . '</span>'
            . '<span class="max-w-[65%] text-right ' . $cls . '">' . e($value) . '</span></div>';
    }

    /** The id the original derives from a label (label lower-cased, whitespace to hyphens). */
    private static function idFor(string $label): string
    {
        return strtolower((string) preg_replace('/\s+/', '-', $label));
    }

    /** Mirrors lastFourDigits (src/lib/external-account-display.ts). */
    public static function lastFour(?string $value): string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $value);
        return substr($digits, -4);
    }

    /** Mirrors safeExternalNickname: a cleaned nickname, or a fallback from the account type. */
    public static function externalNickname(?string $value, ?string $accountType): string
    {
        return self::cleanText($value, strtoupper((string) $accountType) === 'SAVINGS' ? 'External savings' : 'External checking');
    }

    /** Mirrors safeInstitutionName. */
    public static function institutionName(?string $value): string
    {
        return self::cleanText($value, 'External bank');
    }

    /** Mirrors clean() in src/lib/external-account-display.ts: legacy brand swap, collapsed spaces, no account-like numbers. */
    private static function cleanText(?string $value, string $fallback, int $max = 60): string
    {
        $text = (string) $value;
        $text = (string) preg_replace('/First\s+Meridian\s+debit\s+card/i', 'FMB debit card', $text);
        $text = (string) preg_replace('/First\s+Meridian\s+Bank/i', 'FMB', $text);
        $text = (string) preg_replace('/First\s+Meridian/i', 'FMB', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($text === '' || preg_match('/\d{7,}/', (string) preg_replace('/[\s-]/', '', $text)) === 1) {
            return $fallback;
        }
        return mb_substr($text, 0, $max);
    }
}
