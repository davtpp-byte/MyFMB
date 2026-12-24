<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Append-only JSON-lines logger outside the web root. Context values whose keys look secret
 * are replaced with "[redacted]". Never log request bodies, cookies, SQL parameters or codes.
 */
final class Logger
{
    private const SECRET_KEY = '/pass|secret|token|cookie|key|code|hash|cipher|authorization/i';

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        $dir = Env::get('FMB_LOG_DIR', dirname(__DIR__, 3) . '/storage/logs');
        if (!is_dir($dir) && !@mkdir($dir, 0o750, true) && !is_dir($dir)) {
            // Fallback when the log directory is unavailable. Context is already redacted by key name.
            $detail = [];
            foreach ($context as $k => $v) {
                $detail[] = $k . '=' . (preg_match(self::SECRET_KEY, (string) $k) ? '[redacted]' : (is_scalar($v) || $v === null ? (string) $v : gettype($v)));
            }
            error_log("[fmb] {$level}: {$message}" . ($detail !== [] ? ' ' . implode(' ', $detail) : ''));
            return;
        }
        $safe = [];
        foreach ($context as $k => $v) {
            $safe[$k] = preg_match(self::SECRET_KEY, (string) $k) ? '[redacted]' : (is_scalar($v) || $v === null ? $v : gettype($v));
        }
        $line = json_encode([
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'message' => $message,
            'context' => $safe,
        ], JSON_UNESCAPED_SLASHES) . "\n";
        @file_put_contents($dir . '/app.log', $line, FILE_APPEND | LOCK_EX);
    }
}
