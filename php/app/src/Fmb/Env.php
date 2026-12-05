<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Loads secrets/configuration from a KEY=VALUE file that lives OUTSIDE the public
 * document root. Real environment variables take precedence over file values.
 */
final class Env
{
    /** @var array<string,string> */
    private static array $values = [];
    private static bool $loaded = false;
    private static bool $permissionWarning = false;

    public static function load(string $path): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        if (!is_file($path)) {
            return; // Reported by callers that require configuration.
        }
        $perms = @fileperms($path);
        if ($perms !== false && ($perms & 0o077) !== 0) {
            // Group/world-accessible secrets file: surfaced by the bootstrap logger.
            self::$permissionWarning = true;
        }
        self::$values = self::parse((string) file_get_contents($path));
    }

    /**
     * Parses KEY=VALUE text. Only upper-case keys are accepted; comments (#) and blank lines are skipped;
     * one pair of matching surrounding quotes is removed from values.
     *
     * @return array<string,string>
     */
    public static function parse(string $text): array
    {
        $values = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $value = trim(substr($line, $eq + 1));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
                $values[$key] = $value;
            }
        }
        return $values;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $env = getenv($key);
        if ($env !== false && $env !== '') {
            return $env;
        }
        return self::$values[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        if ($v === null || $v === '') {
            return $default;
        }
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function permissionWarning(): bool
    {
        return self::$permissionWarning;
    }
}
