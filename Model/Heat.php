<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use PDO;
use Throwable;

/**
 * Heatmap counters. Clicks are kept per element (a short selector and a label) and per cell of a coarse page grid,
 * scroll depth per tenth of the page. Nothing per visitor; an element shows only once it has K clicks.
 */
final class Heat extends Base
{
    public const CLICKS_MAX = 30;
    public const SELECTOR_MAX = 160;
    public const LABEL_MAX = 40;
    public const COLS = 20;
    public const LINES = 400;
    public const BANDS = 10;
    public const K = 5;

    /**
     * Click tuples as the tracker sends them: [selector, label, column 0-19, line 0-400, rage 0|1].
     *
     * @return list<array{string, string, int, int, int}>|null null when any tuple is malformed
     */
    public static function clicks(mixed $value): ?array
    {
        if (!is_array($value) || count($value) > self::CLICKS_MAX) {
            return null;
        }
        $clicks = [];
        foreach ($value as $click) {
            if (!is_array($click) || count($click) !== 5 || !array_is_list($click)) {
                return null;
            }
            [$selector, $label, $col, $line, $rage] = $click;
            if (!is_string($selector) || !is_string($label) || !is_int($col) || !is_int($line) || !is_int($rage)
                || $selector === '' || strlen($selector) > self::SELECTOR_MAX || mb_strlen($label) > self::LABEL_MAX
                || $col < 0 || $col >= self::COLS || $line < 0 || $line > self::LINES || ($rage !== 0 && $rage !== 1)) {
                return null;
            }
            $clicks[] = [Normalize::stripControl($selector), trim(Normalize::stripControl($label)), $col, $line, $rage];
        }
        return $clicks;
    }

    /** @param list<array{string, string, int, int, int}> $clicks */
    public function add(int $siteId, int $day, string $path, string $device, array $clicks, ?int $band): void
    {
        $elements = $cells = [];
        foreach ($clicks as [$selector, $label, $col, $line, $rage]) {
            $key = self::key($path, $device, $selector, $label);
            $elements[$key] ??= ['selector' => $selector, 'label' => $label, 'clicks' => 0, 'rage' => 0];
            $elements[$key]['clicks']++;
            $elements[$key]['rage'] += $rage;
            $key = self::key($path, $device, (string) $col, (string) $line);
            $cells[$key] ??= ['col' => $col, 'line' => $line, 'clicks' => 0];
            $cells[$key]['clicks']++;
        }
        $base = ['site_id' => $siteId, 'day' => $day, 'path' => $path, 'device' => $device];
        foreach ($elements as $key => $row) {
            $this->bump('footfall_heat_el', $siteId, $day, $key, ['clicks' => $row['clicks'], 'rage' => $row['rage']], $base + $row);
        }
        foreach ($cells as $key => $row) {
            $this->bump('footfall_heat_grid', $siteId, $day, $key, ['clicks' => $row['clicks']], $base + $row);
        }
        if ($band !== null) {
            $this->bump('footfall_heat_scroll', $siteId, $day, self::key($path, $device, 'band', (string) $band), ['views' => 1], $base + ['band' => $band, 'views' => 1]);
        }
    }

    /** @return list<array{selector: string, label: string, clicks: int, rage: int}> elements with at least K clicks */
    public function elements(int $siteId, string $path, int $firstDay, int $lastDay, int $limit = 20): array
    {
        $rows = $this->query('SELECT selector, label, SUM(clicks) AS clicks, SUM(rage) AS rage FROM footfall_heat_el
            WHERE site_id = ? AND path = ? AND day >= ? AND day <= ? GROUP BY selector, label HAVING SUM(clicks) >= '.self::K.'
            ORDER BY clicks DESC, selector LIMIT '.max(1, $limit), [$siteId, $path, $firstDay, $lastDay]);
        return array_map(static fn (array $r): array => [
            'selector' => $r['selector'], 'label' => $r['label'], 'clicks' => (int) $r['clicks'], 'rage' => (int) $r['rage'],
        ], $rows);
    }

    /** @return list<array{path: string, clicks: int, views: int}> pages with heat, most viewed first */
    public function pages(int $siteId, int $firstDay, int $lastDay, int $limit = 20): array
    {
        $params = [$siteId, $firstDay, $lastDay];
        $pages = [];
        foreach ($this->query('SELECT path, SUM(views) AS n FROM footfall_heat_scroll WHERE site_id = ? AND day >= ? AND day <= ? GROUP BY path', $params) as $r) {
            $pages[$r['path']] = ['path' => $r['path'], 'clicks' => 0, 'views' => (int) $r['n']];
        }
        foreach ($this->query('SELECT path, SUM(clicks) AS n FROM footfall_heat_el WHERE site_id = ? AND day >= ? AND day <= ? GROUP BY path', $params) as $r) {
            $pages[$r['path']] ??= ['path' => $r['path'], 'clicks' => 0, 'views' => 0];
            $pages[$r['path']]['clicks'] = (int) $r['n'];
        }
        usort($pages, static fn (array $a, array $b): int => [$b['views'], $b['clicks'], $a['path']] <=> [$a['views'], $a['clicks'], $b['path']]);
        return array_slice($pages, 0, $limit);
    }

    /** @return list<float> the share of views (percent) that reached each tenth of the page, 0 to 10; [] with fewer than K views */
    public function reach(int $siteId, string $path, int $firstDay, int $lastDay): array
    {
        $views = array_fill(0, self::BANDS + 1, 0);
        foreach ($this->query('SELECT band, SUM(views) AS n FROM footfall_heat_scroll WHERE site_id = ? AND path = ? AND day >= ? AND day <= ? GROUP BY band',
            [$siteId, $path, $firstDay, $lastDay]) as $r) {
            $views[(int) $r['band']] = (int) $r['n'];
        }
        $total = array_sum($views);
        if ($total < self::K) {
            return [];
        }
        $reach = [];
        $left = $total;
        foreach ($views as $band => $n) {
            $reach[$band] = round(100 * $left / $total, 1);
            $left -= $n;
        }
        return $reach;
    }

    /** @return list<array{col: int, line: int, clicks: int}> grid cells with at least K clicks, for the on-page overlay */
    public function grid(int $siteId, string $path, string $device, int $firstDay, int $lastDay): array
    {
        $rows = $this->query('SELECT col, line, SUM(clicks) AS clicks FROM footfall_heat_grid
            WHERE site_id = ? AND path = ? AND device = ? AND day >= ? AND day <= ? GROUP BY col, line HAVING SUM(clicks) >= '.self::K.'
            ORDER BY line, col LIMIT 2000', [$siteId, $path, $device, $firstDay, $lastDay]);
        return array_map(static fn (array $r): array => ['col' => (int) $r['col'], 'line' => (int) $r['line'], 'clicks' => (int) $r['clicks']], $rows);
    }

    public function prune(int $beforeDay): void
    {
        foreach (['footfall_heat_el', 'footfall_heat_grid', 'footfall_heat_scroll'] as $table) {
            $this->db->table($table)->lt('day', $beforeDay)->remove();
        }
    }

    private static function key(string ...$parts): string
    {
        return substr(hash('sha256', implode("\0", $parts)), 0, 16);
    }

    /** Adds to a counter row, inserting it first if it is new. A racing insert falls back to the update. */
    private function bump(string $table, int $siteId, int $day, string $key, array $add, array $row): void
    {
        $set = implode(', ', array_map(static fn (string $col): string => "$col = $col + ?", array_keys($add)));
        $update = "UPDATE $table SET $set WHERE site_id = ? AND day = ? AND hkey = ?";
        $values = [...array_values($add), $siteId, $day, $key];
        $statement = $this->db->execute($update, $values);
        if ($statement !== false && $statement->rowCount() > 0) {
            return;
        }
        try {
            if ($this->db->table($table)->insert($row + ['hkey' => $key])) {
                return;
            }
        } catch (Throwable) {
            // Another request inserted the row first.
        }
        $this->db->execute($update, $values);
    }

    private function query(string $sql, array $params): array
    {
        $statement = $this->db->execute($sql, $params);
        return $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
