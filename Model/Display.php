<?php

namespace Kanboard\Plugin\Footfall\Model;

/**
 * The arithmetic behind the dashboard: deltas, movers, shares and the verdict. Pure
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
}
