<?php

namespace Kanboard\Plugin\Footfall\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

final class Stats extends Base
{
    public const RANGES = ['24h', '7d', '30d', '90d'];
    public const DIMS = ['path', 'source', 'device', 'browser', 'country', 'event'];

    private const HOUR = 3600;
    private const DAY = 86400;
    private const MAINTENANCE_BATCH = 50;
    private const EMPTY_TOTAL = ['views' => 0, 'visitors' => 0, 'bounces' => 0, 'seconds' => 0];
    private const OTHER = '(other)';
    private const VIEW_COUNT = 'SUM(CASE WHEN kind = 0 THEN 1 ELSE 0 END)';

    public function rollupDay(int $siteId, int $day): bool
    {
        return $this->withSiteWrite($siteId, function () use ($siteId, $day): bool {
            $total = $this->rawTotal($siteId, 'day = ?', [$day]);
            if ($total['visitors'] === 0 && $this->isRolled($siteId, $day)
                && !$this->db->table('footfall_events')->eq('site_id', $siteId)->eq('day', $day)->exists()) {
                return false;
            }

            $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('day', $day)->remove();
            $key = ['site_id' => $siteId, 'day' => $day];
            foreach (self::DIMS as $dim) {
                $this->rollupDimension($siteId, $day, $dim);
            }
            $this->insertDaily($key + ['dim' => 'total', 'label' => ''] + $total);
            return true;
        });
    }

    private function rollupDimension(int $siteId, int $day, string $dim): void
    {
        $key = ['site_id' => $siteId, 'day' => $day, 'dim' => $dim];
        foreach ($this->rawTop($siteId, $dim, 'day = ?', [$day], Limits::TOP_LABELS) as $row) {
            $this->insertDaily($key + $row + self::EMPTY_TOTAL);
        }
    }

    public function isRolled(int $siteId, int $day): bool
    {
        return $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('day', $day)->eq('dim', 'total')->exists();
    }

    public function maintain(int $now, int $deadline): array
    {
        $today = self::day($now);
        $this->db->table('footfall_salts')->lt('day', $today)->remove();
        $this->db->table('footfall_drops')->lt('day', self::day($now - Limits::DROP_DAYS * self::DAY))->remove();
        $sites = $this->db->table('footfall_sites')->columns('id');
        $this->db->table('footfall_drops')->notInSubquery('site_id', $sites)->remove();

        $rolled = $pruned = 0;
        // Days before the day containing the grace cutoff ended by that cutoff.
        $cutoffs = [
            self::day($now - Limits::ROLLUP_GRACE),
            self::day($now - Limits::RAW_DAYS * self::DAY),
        ];
        foreach ($cutoffs as $phase => $cutoff) {
            $pruning = $phase === 1;
            $day = $siteId = 0;
            do {
                $batch = $this->maintenanceBatch($cutoff, $pruning, $day, $siteId);
                foreach ($batch as $row) {
                    if (time() >= $deadline) {
                        return $this->maintenanceResult('more', $rolled, $pruned);
                    }
                    $siteId = (int) $row['site_id'];
                    $day = (int) $row['day'];
                    if ($pruning) {
                        $pruned += (int) $this->pruneDay($siteId, $day);
                    } elseif (!$this->isRolled($siteId, $day)) {
                        $rolled += (int) $this->rollupDay($siteId, $day);
                    }
                }
                $full = count($batch) === self::MAINTENANCE_BATCH;
                if ($full && time() >= $deadline) {
                    return $this->maintenanceResult('more', $rolled, $pruned);
                }
            } while ($full);
        }

        return $this->maintenanceResult('done', $rolled, $pruned);
    }

    private function maintenanceBatch(int $cutoff, bool $pruning, int $day, int $siteId): array
    {
        $exists = $pruning ? 'EXISTS' : 'NOT EXISTS';
        $sql = "SELECT e.site_id, e.day FROM footfall_events e
                WHERE e.day < ? AND (e.day > ? OR (e.day = ? AND e.site_id > ?))
                    AND $exists (
                        SELECT 1 FROM footfall_daily d
                        WHERE d.site_id = e.site_id AND d.day = e.day AND d.dim = ?
                    )
                GROUP BY e.day, e.site_id ORDER BY e.day, e.site_id LIMIT ?";
        return $this->query($sql, [$cutoff, $day, $day, $siteId, 'total'], self::MAINTENANCE_BATCH)
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function pruneDay(int $siteId, int $day): bool
    {
        return $this->withSiteWrite($siteId, function () use ($siteId, $day): bool {
            if (!$this->isRolled($siteId, $day)) {
                return false;
            }
            // Preserve browser counts from older rollups before their raw hits age out.
            if (!$this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('day', $day)->eq('dim', 'browser')->exists()) {
                $this->rollupDimension($siteId, $day, 'browser');
            }
            return $this->db->table('footfall_events')->eq('site_id', $siteId)->eq('day', $day)->remove();
        });
    }

    public function totals(int $siteId, string $range, int $now): array
    {
        if ($range === '24h') {
            $total = $this->rawTotal($siteId, 'ts >= ? AND ts <= ?', [self::hourStart($now), $now]);
        } else {
            $total = self::EMPTY_TOTAL;
            foreach ($this->dailyRange($siteId, $range, 'total', $now) as [$row]) {
                foreach ($total as $key => $value) {
                    $total[$key] = $value + (int) $row[$key];
                }
            }
        }

        $visits = $total['visitors'];
        $nonBounces = $visits - $total['bounces'];
        return [
            'visitors' => $visits,
            'views' => $total['views'],
            'bounce_rate' => $visits === 0 ? 0 : (int) round(100 * $total['bounces'] / $visits),
            'visit_seconds' => $nonBounces === 0 ? 0 : (int) round($total['seconds'] / $nonBounces),
        ];
    }

    public function series(int $siteId, string $range, int $now): array
    {
        $series = [];
        if ($range === '24h') {
            $start = self::hourStart($now);
            $sql = 'SELECT '.self::VIEW_COUNT.' AS views, COUNT(DISTINCT CASE WHEN kind = 0 OR EXISTS (
                    SELECT 1 FROM footfall_events AS view_hit
                    WHERE view_hit.site_id = hit.site_id AND view_hit.day = hit.day AND view_hit.visitor = hit.visitor
                        AND view_hit.kind = 0 AND view_hit.ts >= ? AND view_hit.ts <= ?
                ) THEN visitor END) AS visitors
                FROM footfall_events AS hit WHERE site_id = ? AND ts >= ? AND ts <= ?';
            $query = $this->db->getConnection()->prepare($sql);
            for ($ts = $start; $ts <= $now; $ts += self::HOUR) {
                $query->execute([$start, $now, $siteId, $ts, min($now, $ts + self::HOUR - 1)]);
                $series[] = $this->labelRow(gmdate('H:00', $ts), $query->fetch(PDO::FETCH_ASSOC));
                $query->closeCursor();
            }
        } else {
            foreach ($this->dailyRange($siteId, $range, 'total', $now) as $ts => [$row]) {
                $series[] = $this->labelRow(gmdate('Y-m-d', $ts), $row);
            }
        }
        return $series;
    }

    public function top(int $siteId, string $range, string $dim, int $now, int $limit = Limits::TOP_SHOWN): array
    {
        $this->validateRange($range);
        if (!in_array($dim, self::DIMS, true)) {
            throw new InvalidArgumentException('Unknown Footfall dimension');
        }

        $limit = min($limit, Limits::TOP_LABELS);
        if ($limit <= 0) {
            return [];
        }

        $labels = [];
        if ($range === '24h') {
            $start = self::hourStart($now);
            for ($ts = self::floorTime($start, self::DAY); $ts <= $now; $ts += self::DAY) {
                $rows = $this->rawTop($siteId, $dim, 'ts >= ? AND ts <= ?', [max($start, $ts), min($now, $ts + self::DAY - 1)], $limit);
                $this->addLabels($labels, $rows);
            }
        } else {
            foreach ($this->dailyRange($siteId, $range, $dim, $now, $limit) as $rows) {
                $this->addLabels($labels, $rows);
            }
        }

        $this->sortLabels($labels);
        return array_slice(array_values($labels), 0, $limit);
    }

    public function hasData(int $siteId): bool
    {
        return $this->db->table('footfall_events')->eq('site_id', $siteId)->exists()
            || $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('dim', 'total')->gt('visitors', 0)->exists()
            || $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('dim', 'event')->exists();
    }

    /** Whether hits reach this site: its state, last raw hit, hits in 24 hours and drops by reason over 7 UTC days. */
    public function arrival(array $site, int $now): array
    {
        $siteId = (int) $site['id'];
        // Two queries, so both use the (site_id, ts) index instead of reading every raw hit.
        $last = $this->query('SELECT MAX(ts) FROM footfall_events WHERE site_id = ?', [$siteId])->fetchColumn();
        $last = $last === null ? null : (int) $last;
        $recent = (int) $this->query('SELECT COUNT(*) FROM footfall_events WHERE site_id = ? AND ts > ?',
            [$siteId, $now - self::DAY])->fetchColumn();
        $drops = $this->query('SELECT reason, SUM(hits) AS total FROM footfall_drops
            WHERE site_id = ? AND day >= ? GROUP BY reason ORDER BY total DESC, reason', [$siteId, self::day($now - 6 * self::DAY)]);

        return [
            'state' => match (true) {
                (int) $site['enabled'] !== 1 => 'paused',
                $recent > 0 => 'receiving',
                $last !== null, $this->hasData($siteId) => 'quiet',
                default => 'waiting',
            },
            'last_hit_at' => $last,
            'hits_24h' => $recent,
            'dropped_7d' => array_map('intval', $drops->fetchAll(PDO::FETCH_KEY_PAIR)),
        ];
    }

    private function validateRange(string $range): void
    {
        if (!in_array($range, self::RANGES, true)) {
            throw new InvalidArgumentException('Unknown Footfall range');
        }
    }

    private function dailyRange(int $siteId, string $range, string $dim, int $now, int $limit = Limits::TOP_LABELS): iterable
    {
        $this->validateRange($range);
        $today = self::floorTime($now, self::DAY);
        $start = $today - ((int) $range - 1) * self::DAY;
        $firstDay = self::day($start);
        $lastDay = self::day($today);

        $rawDays = $this->db->table('footfall_events')->eq('site_id', $siteId)
            ->gte('day', $firstDay)->lte('day', $lastDay)->groupBy('day')->findAllByColumn('day');
        $rawDays = array_fill_keys($rawDays, true);
        $totals = $this->db->table('footfall_daily')->eq('site_id', $siteId)
            ->gte('day', $firstDay)->lte('day', $lastDay)->eq('dim', 'total')->findAll();
        $totals = array_column($totals, null, 'day');

        for ($ts = $start; $ts <= $today; $ts += self::DAY) {
            $day = self::day($ts);
            if ($dim === 'total' && isset($totals[$day])) {
                yield $ts => [$totals[$day]];
                continue;
            }
            if (isset($totals[$day])) {
                $rolled = $this->rolledDimension($siteId, $day, $dim, $limit);
                // Earlier rollups omitted browsers. Read the raw day when it is still retained.
                if ($dim !== 'browser' || $rolled !== [] || !isset($rawDays[$day])) {
                    yield $ts => $rolled;
                    continue;
                }
            }
            yield $ts => isset($rawDays[$day])
                ? $this->readRawDay($siteId, $day, $dim, $limit)
                : ($dim === 'total' ? [self::EMPTY_TOTAL] : []);
        }
    }

    private function rolledDimension(int $siteId, int $day, string $dim, int $limit): array
    {
        $rows = $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('day', $day)->eq('dim', $dim)
            ->neq('label', self::OTHER)->orderBy('views', 'DESC')->orderBy('label')->limit($limit)->findAll();
        $other = $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('day', $day)->eq('dim', $dim)
            ->eq('label', self::OTHER)->findOne();
        return $other === null ? $rows : [...$rows, $other];
    }

    private function readRawDay(int $siteId, int $day, string $dim, int $limit): array
    {
        if ($dim === 'total') {
            $total = $this->rawTotal($siteId, 'day = ?', [$day]);
            if ($total['visitors'] === 0) {
                // Maintenance may have rolled and pruned this day since the first read.
                $rolled = $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('day', $day)
                    ->eq('dim', 'total')->findOne();
                $total = $rolled ?? $total;
            }
            return [$total];
        }

        $rows = $this->rawTop($siteId, $dim, 'day = ?', [$day], $limit);
        return $rows === [] ? $this->rolledDimension($siteId, $day, $dim, $limit) : $rows;
    }

    private function rawTotal(int $siteId, string $window, array $params): array
    {
        $query = $this->query(
            'SELECT SUM(views) AS views, COUNT(*) AS visitors,
                SUM(CASE WHEN views = 1 THEN 1 ELSE 0 END) AS bounces,
                SUM(CASE WHEN views > 1 THEN span ELSE 0 END) AS seconds
             FROM (SELECT '.self::VIEW_COUNT.' AS views, MAX(ts) - MIN(ts) AS span
                FROM footfall_events WHERE site_id = ? AND '.$window.'
                GROUP BY day, visitor HAVING '.self::VIEW_COUNT.' > 0) AS visits',
            [$siteId, ...$params]
        );
        return array_map('intval', $query->fetch(PDO::FETCH_ASSOC));
    }

    private function rawTop(int $siteId, string $dim, string $window, array $params, int $limit): array
    {
        // Only the fixed dimension names select a column. Events count named hits.
        $column = $dim === 'event' ? 'name' : $dim;
        $where = 'site_id = ? AND kind = ? AND '.$window;
        $params = [$siteId, (int) ($dim === 'event'), ...$params];
        $order = " GROUP BY $column ORDER BY COUNT(*) DESC, label ASC LIMIT ?";
        $query = $this->query(
            "SELECT $column AS label, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors
             FROM footfall_events WHERE $where".$order,
            $params,
            $limit
        );
        $rows = [];
        $kept = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $label = $row['label'];
            $kept[] = $label;
            $display = $label !== '' ? $label : match ($dim) {
                'source' => '(direct)',
                'country' => '(unknown)',
                default => $label,
            };
            $rows[] = $this->labelRow($display, $row);
        }
        $query->closeCursor();
        if (count($rows) < $limit) {
            return $rows;
        }

        // Use the same overflow boundary for page reads and rollups.
        if ($limit === Limits::TOP_LABELS) {
            $excluded = implode(', ', array_fill(0, count($kept), '?'));
            $otherParams = [...$params, ...$kept];
            $otherLimit = null;
        } else {
            // The derived table keeps the unlimited set of discarded labels in SQL.
            $excluded = "SELECT label FROM (SELECT $column AS label FROM footfall_events WHERE $where".$order.") AS kept";
            $otherParams = [...$params, ...$params];
            $otherLimit = Limits::TOP_LABELS;
        }
        $other = $this->query(
            "SELECT COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors
             FROM footfall_events WHERE $where AND $column NOT IN ($excluded)",
            $otherParams,
            $otherLimit
        )->fetch(PDO::FETCH_ASSOC);
        if ((int) $other['views'] > 0) {
            $rows[] = $this->labelRow(self::OTHER, $other);
        }
        return $rows;
    }

    private function sortLabels(array &$rows): void
    {
        uasort($rows, static fn (array $a, array $b): int => ($b['views'] <=> $a['views']) ?: strcmp($a['label'], $b['label']));
    }

    private function addLabels(array &$labels, array $rows): void
    {
        foreach ($rows as $row) {
            $label = $row['label'];
            $labels[$label] ??= ['label' => $label, 'views' => 0, 'visitors' => 0];
            $labels[$label]['views'] += (int) $row['views'];
            $labels[$label]['visitors'] += (int) $row['visitors'];
        }
    }

    private function labelRow(string $label, array $row): array
    {
        return ['label' => $label, 'views' => (int) $row['views'], 'visitors' => (int) $row['visitors']];
    }

    private function withSiteWrite(int $siteId, callable $write): bool
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            // Serialize rewrites and pruning for this site before looking at its data.
            $site = $this->db->table('footfall_sites')->eq('id', $siteId);
            if (!$site->update(['id' => $siteId])) {
                throw new RuntimeException('Could not lock Footfall site');
            }
            $result = $site->exists() && $write();
            $pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private function insertDaily(array $row): void
    {
        if (!$this->db->table('footfall_daily')->insert($row)) {
            throw new RuntimeException('Could not write Footfall daily rollup');
        }
    }

    private function query(string $sql, array $params, ?int $limit = null): PDOStatement
    {
        $query = $this->db->getConnection()->prepare($sql);
        if ($limit === null) {
            $query->execute($params);
            return $query;
        }
        foreach ($params as $index => $value) {
            $query->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $query->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
        $query->execute();
        return $query;
    }

    private static function day(int $ts): int
    {
        return (int) gmdate('Ymd', $ts);
    }

    private static function floorTime(int $ts, int $interval): int
    {
        return (int) floor($ts / $interval) * $interval;
    }

    private static function hourStart(int $now): int
    {
        return self::floorTime($now, self::HOUR) - 23 * self::HOUR;
    }

    private function maintenanceResult(string $status, int $rolled, int $pruned): array
    {
        return ['status' => $status, 'summary' => sprintf('Rolled %d site-days and pruned %d site-days.', $rolled, $pruned)];
    }
}
