<?php

namespace Kanboard\Plugin\Footfall\Model;

/**
 * The arithmetic behind the dashboard: deltas, axis ticks, SVG paths, movers, shares and the verdict. Pure
 * functions, so the templates stay plain and every number on the page is testable.
 */
final class Display
{
    public const DASH = '–';

    /** @return array{dir: string, pct: ?int, abs: int|float|null} */
    public static function delta(int|float|null $cur, int|float|null $prev): array
    {
        if ($cur === null || $prev === null) {
            return ['dir' => 'none', 'pct' => null, 'abs' => null];
        }
        if ($prev == 0) {
            return $cur == 0 ? ['dir' => 'flat', 'pct' => 0, 'abs' => 0] : ['dir' => 'new', 'pct' => null, 'abs' => $cur];
        }
        $pct = (int) round(($cur - $prev) / $prev * 100);
        return ['dir' => $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat'), 'pct' => $pct, 'abs' => $cur - $prev];
    }

    public static function fmtDelta(array $d): string
    {
        return match ($d['dir']) {
            'none' => self::DASH,
            'new' => 'new',
            default => ($d['pct'] > 0 ? '+' : ($d['pct'] < 0 ? '−' : '')).abs($d['pct']).'%',
        };
    }

    public static function tone(string $dir, bool $lowerIsBetter = false): string
    {
        return match ($dir) {
            'up', 'new' => $lowerIsBetter ? 'bad' : 'good',
            'down' => $lowerIsBetter ? 'good' : 'bad',
            default => 'flat',
        };
    }

    /** @return array{dir: string, pts: ?float} */
    public static function pointDelta(int|float|null $cur, int|float|null $prev): array
    {
        if ($cur === null || $prev === null) {
            return ['dir' => 'none', 'pts' => null];
        }
        $pts = round($cur - $prev, 1);
        return ['dir' => $pts > 0 ? 'up' : ($pts < 0 ? 'down' : 'flat'), 'pts' => $pts];
    }

    /** Round axis steps (1, 2, 2.5 or 5 × 10ⁿ) that reach at least $max. */
    public static function niceTicks(int|float $max, int $count = 4): array
    {
        if ($max <= 0) {
            return ['max' => 1, 'ticks' => [0, 1]];
        }
        $raw = $max / $count;
        $mag = 10 ** floor(log10($raw));
        $n = $raw / $mag;
        $step = ($n <= 1 ? 1 : ($n <= 2 ? 2 : ($n <= 2.5 ? 2.5 : ($n <= 5 ? 5 : 10)))) * $mag;
        $top = ceil($max / $step - 1e-9) * $step;
        $ticks = [];
        for ($v = 0; $v <= $top + $step / 2; $v += $step) {
            $ticks[] = self::clean(round($v, 6));
        }
        return ['max' => end($ticks), 'ticks' => $ticks];
    }

    /** SVG path for values[from..to]; x spans the whole series so segments line up. Nulls break the line. */
    public static function linePath(array $values, int $w, int $h, int|float $max, int $from = 0, ?int $to = null): string
    {
        $values = array_values($values);
        $n = count($values);
        if ($n === 0) {
            return '';
        }
        $y = static fn (int|float $v): string => self::num($h - ($max > 0 ? $v / $max : 0) * $h);
        if ($n === 1) {
            return $values[0] === null ? '' : 'M0,'.$y($values[0]).'L'.$w.','.$y($values[0]);
        }
        $to ??= $n - 1;
        $d = '';
        $pen = false;
        for ($i = $from; $i <= $to; ++$i) {
            if ($values[$i] === null) {
                $pen = false;
                continue;
            }
            $d .= ($pen ? 'L' : 'M').self::num($i / ($n - 1) * $w).','.$y($values[$i]);
            $pen = true;
        }
        return $d;
    }

    /**
     * The biggest changes in visitors against the previous period, over several dimensions.
     *
     * @param array<string, list<array>> $now
     * @param array<string, list<array>> $before
     */
    public static function movers(array $now, array $before, array $dims, int $n = 3): array
    {
        $out = [];
        foreach ($dims as $dim) {
            $was = array_column($before[$dim] ?? [], 'visitors', 'label');
            foreach ($now[$dim] ?? [] as $row) {
                $prev = (int) ($was[$row['label']] ?? 0);
                if ($row['label'] === '' || $row['visitors'] === $prev) {
                    continue;
                }
                $out[] = ['dim' => $dim, 'label' => $row['label'], 'abs' => $row['visitors'] - $prev, 'delta' => self::delta($row['visitors'], $prev)];
            }
        }
        usort($out, static fn (array $a, array $b): int => abs($b['abs']) <=> abs($a['abs']) ?: strcmp($a['label'], $b['label']));
        return array_slice($out, 0, $n);
    }

    public static function shares(array $rows): array
    {
        $total = array_sum(array_column($rows, 'visitors'));
        return array_map(static fn (array $row): array => $row + ['share' => $total > 0 ? round(100 * $row['visitors'] / $total, 1) : 0.0], $rows);
    }

    public static function verdictPhrase(array $d): string
    {
        return match ($d['dir']) {
            'up' => $d['pct'].'% more than',
            'down' => -$d['pct'].'% fewer than',
            'flat' => 'level with',
            'new' => 'up from none in',
            default => '',
        };
    }

    /** The busiest weekday (0 = Sunday) and UTC hour in a 7 × 24 grid, or null when it is empty. */
    public static function busiest(array $cells): ?array
    {
        $best = null;
        foreach ($cells as $day => $hours) {
            foreach ($hours as $hour => $value) {
                if ($value > 0 && ($best === null || $value > $best['value'])) {
                    $best = ['day' => $day, 'hour' => $hour, 'value' => $value];
                }
            }
        }
        return $best;
    }

    /** @param list<int> $visits visits reaching each step */
    public static function funnel(array $visits): array
    {
        $first = $visits[0] ?? 0;
        $out = [];
        foreach (array_values($visits) as $i => $count) {
            $before = $i > 0 ? $visits[$i - 1] : $count;
            $out[] = [
                'visits' => $count,
                'of_first' => $first > 0 ? round(100 * $count / $first, 1) : 0.0,
                'of_prev' => $before > 0 ? round(100 * $count / $before, 1) : 0.0,
                'drop' => $i > 0 ? $before - $count : 0,
            ];
        }
        return $out;
    }

    public static function rateVital(?float $p75, float $good, float $poor): string
    {
        return $p75 === null ? 'none' : ($p75 <= $good ? 'good' : ($p75 <= $poor ? 'ok' : 'poor'));
    }

    /** Percent positions of both thresholds and of p75 on a track ending at 1.25 × poor. */
    public static function vitalTrack(float $p75, float $good, float $poor): array
    {
        $pos = static fn (float $v): float => round(min(100, max(0, $v / ($poor * 1.25) * 100)), 1);
        return ['good' => $pos($good), 'poor' => $pos($poor), 'at' => $pos($p75)];
    }

    /** Percent with one decimal, for CSS positions. */
    public static function pct(int|float $part, int|float $whole): float
    {
        return $whole > 0 ? round(100 * $part / $whole, 1) : 0.0;
    }

    private static function num(float $v): string
    {
        $v = round($v, 1);
        return $v == (int) $v ? (string) (int) $v : (string) $v;
    }

    private static function clean(float $v): int|float
    {
        return $v == (int) $v ? (int) $v : $v;
    }
}
