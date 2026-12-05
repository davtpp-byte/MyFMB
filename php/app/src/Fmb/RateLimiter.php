<?php
declare(strict_types=1);

namespace Fmb;

/**
 * Fixed-window rate limiter backed by the rate_limits table. Keys are hashed so raw IPs and
 * login identifiers never reach the database. The row is locked with SELECT ... FOR UPDATE,
 * so concurrent attempts cannot slip past the limit.
 */
final class RateLimiter
{
    /** Records one hit and returns true while the bucket is within its limit. */
    public static function hit(string $scope, string $identifier, int $limit, int $windowSeconds): bool
    {
        $key = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
        return (bool) Db::transaction(function () use ($key, $limit, $windowSeconds) {
            $row = Db::one('SELECT hits, TIMESTAMPDIFF(SECOND, window_start, UTC_TIMESTAMP(6)) AS age
                FROM rate_limits WHERE bucket_key = ? FOR UPDATE', [$key]);
            if ($row === null || (int) $row['age'] >= $windowSeconds) {
                Db::run('REPLACE INTO rate_limits (bucket_key, window_start, hits) VALUES (?, UTC_TIMESTAMP(6), 1)', [$key]);
                return $limit >= 1;
            }
            $hits = (int) $row['hits'] + 1;
            Db::run('UPDATE rate_limits SET hits = ? WHERE bucket_key = ?', [$hits, $key]);
            return $hits <= $limit;
        });
    }

    public static function clear(string $scope, string $identifier): void
    {
        $key = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
        Db::run('DELETE FROM rate_limits WHERE bucket_key = ?', [$key]);
    }
}
