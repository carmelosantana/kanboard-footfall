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
    public const OVERLAY_SECONDS = 1800;
    private const OVERLAY_ELEMENTS = 50;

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
        if ($elements === [] && $cells === [] && $band === null) {
            return;
        }
        $base = ['site_id' => $siteId, 'day' => $day, 'path' => $path, 'device' => $device];
        $pdo = $this->db->getConnection();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $this->bump('footfall_heat_el', $base, $elements, ['clicks', 'rage']);
            $this->bump('footfall_heat_grid', $base, $cells, ['clicks']);
            if ($band !== null) {
                $key = self::key($path, $device, 'band', (string) $band);
                $this->bump('footfall_heat_scroll', $base, [$key => ['band' => $band, 'views' => 1]], ['views']);
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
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

    /**
     * A signed, short-lived ticket for drawing one page's heat over the live page. It travels in the URL fragment, so
     * the site's server never sees it; anyone holding it can read that page's thresholded counters until it expires.
     */
    public function overlayToken(int $siteId, string $path, int $firstDay, int $lastDay, int $now): string
    {
        $body = self::b64((string) json_encode(['s' => $siteId, 'p' => $path, 'f' => $firstDay, 'l' => $lastDay, 'e' => $now + self::OVERLAY_SECONDS], JSON_UNESCAPED_SLASHES));
        return $body.'.'.self::b64(hash_hmac('sha256', $body, $this->overlaySecret(), true));
    }

    /** @return ?array{site: int, path: string, first: int, last: int} */
    public function overlayClaims(string $token, int $now): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals(self::b64(hash_hmac('sha256', $parts[0], $this->overlaySecret(), true)), $parts[1])) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($data) || !is_int($data['s'] ?? null) || !is_string($data['p'] ?? null) || !is_int($data['f'] ?? null)
            || !is_int($data['l'] ?? null) || !is_int($data['e'] ?? null) || $data['e'] < $now) {
            return null;
        }
        return ['site' => $data['s'], 'path' => $data['p'], 'first' => $data['f'], 'last' => $data['l']];
    }

    /** What the overlay draws: elements and scroll reach over the threshold, for a valid ticket. @return array{int, array} */
    public function overlay(string $token, int $now): array
    {
        $claims = $this->overlayClaims($token, $now);
        $site = $claims === null ? null : $this->footfallSites->byId($claims['site']);
        if ($site === null || (int) $site['enabled'] !== 1 || (int) ($site['heatmaps'] ?? 0) !== 1) {
            return [403, ['message' => 'This heatmap link has expired. Open it again from Footfall.']];
        }
        [$siteId, $path, $first, $last] = [(int) $site['id'], $claims['path'], $claims['first'], $claims['last']];
        return [200, [
            'path' => $path,
            'from' => $first,
            'to' => $last,
            'elements' => $this->elements($siteId, $path, $first, $last, self::OVERLAY_ELEMENTS),
            'reach' => $this->reach($siteId, $path, $first, $last),
        ]];
    }

    private function overlaySecret(): string
    {
        $secret = (string) $this->configModel->get('footfall_heat_secret', '');
        if (strlen($secret) < 64) {
            $secret = bin2hex(random_bytes(32));
            $this->configModel->save(['footfall_heat_secret' => $secret]);
            $this->memoryCache->flush();
        }
        return $secret;
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public function prune(int $beforeDay, ?array $siteIds = null): void
    {
        $siteIds ??= $this->db->table('footfall_sites')->findAllByColumn('id');
        if ($siteIds === []) {
            return;
        }
        foreach (['footfall_heat_el', 'footfall_heat_grid', 'footfall_heat_scroll'] as $table) {
            foreach ($siteIds as $siteId) {
                $this->db->table($table)->eq('site_id', (int) $siteId)->lt('day', $beforeDay)->remove();
            }
        }
    }

    private static function key(string ...$parts): string
    {
        return substr(hash('sha256', implode("\0", $parts)), 0, 16);
    }

    /** One atomic upsert per table. Each key appears once, with at most 30 rows per beacon. */
    private function bump(string $table, array $base, array $rows, array $counters): void
    {
        if ($rows === []) {
            return;
        }

        $columns = array_keys($base + ['hkey' => ''] + reset($rows));
        $tuple = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $values = [];
        // Take overlapping counter locks in the same order across concurrent beacons.
        ksort($rows, SORT_STRING);
        foreach ($rows as $key => $row) {
            array_push($values, ...array_values($base + ['hkey' => $key] + $row));
        }

        $mysql = $this->db->getConnection()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $updates = [];
        foreach ($counters as $column) {
            $updates[] = $mysql ? "$column = $column + VALUES($column)" : "$column = $table.$column + excluded.$column";
        }
        $sql = "INSERT INTO $table (".implode(', ', $columns).') VALUES '.implode(', ', array_fill(0, count($rows), $tuple))
            .($mysql ? ' ON DUPLICATE KEY UPDATE ' : ' ON CONFLICT (site_id, day, hkey) DO UPDATE SET ').implode(', ', $updates);
        $this->db->execute($sql, $values);
    }

    private function query(string $sql, array $params): array
    {
        $statement = $this->db->execute($sql, $params);
        return $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
