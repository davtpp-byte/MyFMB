<?php
declare(strict_types=1);

namespace Fmb;

/** SVG charts with the same geometry as AreaChart and DonutChart in src/components/ui.tsx. */
final class Charts
{
    /** @param list<array{label:string,balance:int}> $points */
    public static function area(array $points, int $h = 190): string
    {
        $w = 720;
        $padTop = 16;
        $padRight = 26;
        $padBottom = 28;
        $padLeft = 26;
        $values = array_map(static fn (array $p): int => $p['balance'], $points);
        $min = min($values);
        $max = max($values);
        $range = ($max - $min) ?: 1;
        $n = count($points);
        $x = static fn (int $i): float => $padLeft + ($i * ($w - $padLeft - $padRight)) / max($n - 1, 1);
        $y = static fn (int $balance): float => $padTop + (1 - ($balance - $min) / $range) * ($h - $padTop - $padBottom);

        $line = '';
        foreach ($points as $i => $p) {
            $line .= ($i === 0 ? 'M' : ' L') . ' ' . sprintf('%.1f', $x($i)) . ' ' . sprintf('%.1f', $y($p['balance']));
        }
        $area = $line . ' L ' . sprintf('%.1f', $x($n - 1)) . ' ' . ($h - $padBottom)
            . ' L ' . sprintf('%.1f', $x(0)) . ' ' . ($h - $padBottom) . ' Z';

        $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="w-full" style="height: auto" role="img" aria-label="Balance over time">'
            . '<defs><linearGradient id="fmbAreaFill" x1="0" y1="0" x2="0" y2="1">'
            . '<stop offset="0%" stop-color="#0057B8" stop-opacity="0.18"/><stop offset="100%" stop-color="#0057B8" stop-opacity="0.01"/>'
            . '</linearGradient></defs>';
        foreach ([0, 0.25, 0.5, 0.75, 1] as $t) {
            $gy = $padTop + $t * ($h - $padTop - $padBottom);
            $svg .= '<line x1="' . $padLeft . '" x2="' . ($w - $padRight) . '" y1="' . self::f($gy) . '" y2="' . self::f($gy) . '" stroke="#D9DDE1" stroke-dasharray="2 4"/>';
        }
        $svg .= '<path d="' . $area . '" fill="url(#fmbAreaFill)"/>';
        $svg .= '<path d="' . $line . '" fill="none" stroke="#002855" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>';
        foreach ($points as $i => $p) {
            $last = $i === $n - 1;
            $svg .= '<g><circle cx="' . self::f($x($i)) . '" cy="' . self::f($y($p['balance'])) . '" r="' . ($last ? '4.5' : '0')
                . '" fill="#D8232A" stroke="white" stroke-width="1.5"/>';
            if ($i % 2 === 0) {
                $svg .= '<text x="' . self::f($x($i)) . '" y="' . ($h - 8) . '" text-anchor="middle" class="fill-gray-500" style="font-size: 11px">' . e($p['label']) . '</text>';
            }
            $svg .= '</g>';
        }
        return $svg . '</svg>';
    }

    /** @param list<array{category:string,label:string,total:int,color:string}> $data */
    public static function donut(array $data, int $size = 150): string
    {
        $total = array_sum(array_map(static fn (array $d): int => $d['total'], $data)) ?: 1;
        $r = 56;
        $c = 2 * M_PI * $r;
        $acc = 0.0;
        $svg = '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 140 140" role="img" aria-label="Spending by category">'
            . '<circle cx="70" cy="70" r="' . $r . '" fill="none" stroke="#E8EDF2" stroke-width="20"/>';
        foreach ($data as $d) {
            $frac = $d['total'] / $total;
            $dash = sprintf('%.2f', $frac * $c) . ' ' . sprintf('%.2f', $c);
            $offset = -$acc * $c;
            $acc += $frac;
            $svg .= '<circle cx="70" cy="70" r="' . $r . '" fill="none" stroke="' . e($d['color']) . '" stroke-width="20"'
                . ' stroke-dasharray="' . $dash . '" stroke-dashoffset="' . sprintf('%.2f', $offset) . '" transform="rotate(-90 70 70)"/>';
        }
        return $svg . '</svg>';
    }

    /** Whole numbers print without a decimal point, as JavaScript prints them. */
    private static function f(float $v): string
    {
        return rtrim(rtrim(sprintf('%.1f', $v), '0'), '.');
    }
}
