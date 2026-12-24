<?php
declare(strict_types=1);

namespace Fmb;

/** Renders PHP templates from app/views. All output must pass through e() (HTML escaping). */
final class View
{
    /** @param array<string,mixed> $data */
    public static function render(string $template, array $data = []): string
    {
        $file = dirname(__DIR__, 2) . '/views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Missing view: ' . $template);
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;
        return (string) ob_get_clean();
    }

    /**
     * Full HTML document: layout + content template.
     *
     * @param array<string,mixed> $data
     * @param array{user?:array<string,mixed>|null,mode?:string,admin?:bool,flash?:string|null,csrf?:string} $chrome
     */
    public static function page(string $title, string $template, array $data = [], array $chrome = []): string
    {
        $content = self::render($template, $data + ['csrf' => $chrome['csrf'] ?? Csrf::token()]);
        return self::render('layout', [
            'title' => $title,
            'content' => $content,
            'user' => $chrome['user'] ?? null,
            'mode' => $chrome['mode'] ?? 'NORMAL',
            'isAdmin' => $chrome['admin'] ?? false,
            'flash' => $chrome['flash'] ?? null,
        ]);
    }
}
