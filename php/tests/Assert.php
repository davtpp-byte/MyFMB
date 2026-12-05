<?php
declare(strict_types=1);

namespace FmbTest;

use RuntimeException;

/** Minimal assertion helpers (no PHPUnit: the production tree must run without Composer). */
final class Assert
{
    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(self::fmt($message, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
        }
    }

    public static function true(mixed $value, string $message = ''): void
    {
        if ($value !== true) {
            throw new RuntimeException(self::fmt($message, 'expected true, got ' . var_export($value, true)));
        }
    }

    public static function false(mixed $value, string $message = ''): void
    {
        if ($value !== false) {
            throw new RuntimeException(self::fmt($message, 'expected false, got ' . var_export($value, true)));
        }
    }

    public static function null(mixed $value, string $message = ''): void
    {
        if ($value !== null) {
            throw new RuntimeException(self::fmt($message, 'expected null, got ' . var_export($value, true)));
        }
    }

    /** @param callable():mixed $fn */
    public static function throws(string $class, callable $fn, string $message = ''): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $class) {
                return;
            }
            throw new RuntimeException(self::fmt($message, "expected {$class}, got " . get_class($e) . ': ' . $e->getMessage()));
        }
        throw new RuntimeException(self::fmt($message, "expected {$class}, nothing thrown"));
    }

    private static function fmt(string $message, string $detail): string
    {
        return $message === '' ? $detail : "{$message}: {$detail}";
    }
}
