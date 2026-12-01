<?php
declare(strict_types=1);

namespace Fmb\History;

/**
 * Deterministic randomness and integer helpers that reproduce the original JavaScript exactly:
 * FNV-1a hash of UTF-16 code units, mulberry32 PRNG with 32-bit wrap-around (Math.imul, |0, >>>),
 * and the largest-remainder split used by `distribute()`.
 */
final class Rng
{
    private int $seed;

    public function __construct(int $seed)
    {
        $this->seed = self::i32($seed);
    }

    /** Signed 32-bit wrap (x | 0). */
    public static function i32(int $x): int
    {
        $x &= 0xFFFFFFFF;
        return $x >= 0x80000000 ? $x - 0x100000000 : $x;
    }

    /** Unsigned right shift on the 32-bit representation (x >>> n). */
    public static function ushr(int $x, int $n): int
    {
        return ($x & 0xFFFFFFFF) >> $n;
    }

    /** Math.imul: low 32 bits of the product, signed. */
    public static function imul(int $a, int $b): int
    {
        return self::i32($a * $b);
    }

    /** FNV-1a over UTF-16 code units, as `hashSeed` in history.ts. Returns an unsigned 32-bit value. */
    public static function hashSeed(string $key): int
    {
        $h = self::i32(2166136261);
        foreach (self::utf16Units($key) as $unit) {
            $h = self::i32($h ^ $unit);
            $h = self::imul($h, 16777619);
        }
        return $h & 0xFFFFFFFF;
    }

    /** @return list<int> UTF-16 code units of a UTF-8 string (matches JavaScript charCodeAt). */
    public static function utf16Units(string $text): array
    {
        $units = [];
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp === false) {
                continue;
            }
            if ($cp > 0xFFFF) {
                $cp -= 0x10000;
                $units[] = 0xD800 + ($cp >> 10);
                $units[] = 0xDC00 + ($cp & 0x3FF);
            } else {
                $units[] = $cp;
            }
        }
        return $units;
    }

    /** One step of mulberry32; returns a float in [0, 1). */
    public function next(): float
    {
        $this->seed = self::i32($this->seed + 0x6d2b79f5);
        $seed = $this->seed;
        $t = self::imul($seed ^ self::ushr($seed, 15), 1 | $seed);
        $t = self::i32(self::i32($t + self::imul($t ^ self::ushr($t, 7), 61 | $t)) ^ $t);
        return self::ushr($t ^ self::ushr($t, 14), 0) / 4294967296.0;
    }

    /**
     * Pick one element with the same index rule as the original: arr[floor(rand() * length)].
     *
     * @template T
     * @param list<T> $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        return $items[(int) floor($this->next() * count($items))];
    }

    /**
     * Split `$total` cents across `$weights` exactly (largest remainder), each share at least `$minEach`.
     *
     * @param list<float|int> $weights
     * @return list<int>
     */
    public static function distribute(int $total, array $weights, int $minEach = 0): array
    {
        $n = count($weights);
        if ($n === 0) {
            return [];
        }
        $rest = $total - $minEach * $n;
        if ($rest < 0) {
            throw new \RuntimeException('distribute: total below minimum');
        }
        $sumW = array_sum($weights);
        if ($sumW == 0) {
            $sumW = 1;
        }
        $raw = [];
        foreach ($weights as $w) {
            $raw[] = ($rest * $w) / $sumW;
        }
        $out = [];
        foreach ($raw as $v) {
            $out[] = (int) floor($v) + $minEach;
        }
        $remainder = $total - array_sum($out);
        $order = [];
        foreach ($raw as $i => $v) {
            $order[] = ['i' => $i, 'frac' => $v - floor($v)];
        }
        usort($order, static fn (array $a, array $b) => $b['frac'] <=> $a['frac']); // stable (PHP 8+)
        for ($k = 0; $remainder > 0; $k = ($k + 1) % $n) {
            $out[$order[$k]['i']] += 1;
            $remainder -= 1;
        }
        return $out;
    }
}
