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
    private const EMPTY_TOTAL = ['views' => 0, 'visitors' => 0, 'bounces' => 0, 'seconds' => 0];
    private const VIEW_COUNT = 'SUM(CASE WHEN kind = 0 THEN 1 ELSE 0 END)';

    public function rollupDay(int $siteId, int $day): bool
    {
        return $this->withSiteWrite($siteId, function () use ($siteId, $day): bool {
            $total = $this->rawTotal($siteId, 'day = ?', [$day]);
            if ($total['visitors'] === 0 && $this->isRolled($siteId, $day)) {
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
        foreach ($this->rawTop($siteId, $dim, 'day = ?', [$day], true) as $row) {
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
        $this->db->table('footfall_drops')->neq('site_id', 0)->notInSubquery('site_id', $sites)->remove();

        // Days before the day containing the grace cutoff ended by that cutoff.
        $days = $this->db->table('footfall_events')->lt('day', self::day($now - Limits::ROLLUP_GRACE))
            ->columns('site_id', 'day')->groupBy('site_id', 'day')->orderBy('day')->orderBy('site_id')->findAll();
        $rolled = $pruned = 0;
        foreach ($days as $row) {
            $siteId = (int) $row['site_id'];
            $day = (int) $row['day'];
            if ($this->isRolled($siteId, $day)) {
                continue;
            }
            if (time() >= $deadline) {
                return $this->maintenanceResult('more', $rolled, $pruned);
            }
            $rolled += (int) $this->rollupDay($siteId, $day);
        }

        $cutoff = self::day($now - Limits::RAW_DAYS * self::DAY);
        foreach ($days as $row) {
            $day = (int) $row['day'];
            if ($day >= $cutoff) {
                break;
            }
            if (time() >= $deadline) {
                return $this->maintenanceResult('more', $rolled, $pruned);
            }
            $siteId = (int) $row['site_id'];
            $pruned += (int) $this->withSiteWrite($siteId, function () use ($siteId, $day): bool {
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

        return $this->maintenanceResult('done', $rolled, $pruned);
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
            $sql = 'SELECT '.self::VIEW_COUNT.' AS views, COUNT(DISTINCT visitor) AS visitors
                FROM footfall_events WHERE site_id = ? AND ts >= ? AND ts <= ?';
            $query = $this->db->getConnection()->prepare($sql);
            for ($ts = self::hourStart($now); $ts <= $now; $ts += self::HOUR) {
                $query->execute([$siteId, $ts, min($now, $ts + self::HOUR - 1)]);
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
        if (!in_array($dim, self::DIMS, true)) {
            throw new InvalidArgumentException('Unknown Footfall dimension');
        }

        $labels = [];
        if ($range === '24h') {
            $start = self::hourStart($now);
            for ($ts = self::floorTime($start, self::DAY); $ts <= $now; $ts += self::DAY) {
                $rows = $this->rawTop($siteId, $dim, 'ts >= ? AND ts <= ?', [max($start, $ts), min($now, $ts + self::DAY - 1)], false);
                $this->addLabels($labels, $rows);
            }
        } else {
            foreach ($this->dailyRange($siteId, $range, $dim, $now) as $rows) {
                $this->addLabels($labels, $rows);
            }
        }

        $this->sortLabels($labels);
        return array_slice(array_values($labels), 0, max(0, $limit));
    }

    public function hasData(int $siteId): bool
    {
        return $this->db->table('footfall_events')->eq('site_id', $siteId)->exists()
            || $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('dim', 'total')->gt('visitors', 0)->exists();
    }

    private function dailyRange(int $siteId, string $range, string $dim, int $now): iterable
    {
        if (!in_array($range, self::RANGES, true)) {
            throw new InvalidArgumentException('Unknown Footfall range');
        }
        $today = self::floorTime($now, self::DAY);
        $start = $today - ((int) $range - 1) * self::DAY;
        $firstDay = self::day($start);
        $lastDay = self::day($today);

        $rawDays = $this->db->table('footfall_events')->eq('site_id', $siteId)
            ->gte('day', $firstDay)->lte('day', $lastDay)->groupBy('day')->findAllByColumn('day');
        $rawDays = array_fill_keys($rawDays, true);
        $daily = $this->db->table('footfall_daily')->eq('site_id', $siteId)
            ->gte('day', $firstDay)->lte('day', $lastDay)->in('dim', ['total', $dim])->findAll();
        $rolled = $rows = [];
        foreach ($daily as $row) {
            if ($row['dim'] === 'total') {
                $rolled[$row['day']] = true;
            }
            if ($row['dim'] === $dim) {
                $rows[$row['day']][] = $row;
            }
        }

        for ($ts = $start; $ts <= $today; $ts += self::DAY) {
            $day = self::day($ts);
            // Earlier rollups omitted browsers. Read the raw day when it is still retained.
            if (isset($rawDays[$day]) && $dim === 'browser' && !isset($rows[$day])) {
                yield $ts => $this->readRawDay($siteId, $day, $dim);
            } elseif (isset($rolled[$day])) {
                yield $ts => $rows[$day] ?? [];
            } elseif (isset($rawDays[$day])) {
                yield $ts => $this->readRawDay($siteId, $day, $dim);
            } else {
                yield $ts => $dim === 'total' ? [self::EMPTY_TOTAL] : [];
            }
        }
    }

    private function readRawDay(int $siteId, int $day, string $dim): array
    {
        if ($dim === 'total') {
            $total = $this->rawTotal($siteId, 'day = ?', [$day]);
            if ($total['visitors'] > 0) {
                return [$total];
            }
            $raw = [$total];
        } else {
            $raw = $this->rawTop($siteId, $dim, 'day = ?', [$day], true);
            if ($raw !== []) {
                return $raw;
            }
        }
        // Maintenance may have rolled and pruned this day since the first read.
        return $this->rolledRows($siteId, $day, $dim) ?? $raw;
    }

    private function rolledRows(int $siteId, int $day, string $dim): ?array
    {
        $rows = $this->db->table('footfall_daily')->eq('site_id', $siteId)->eq('day', $day)
            ->in('dim', ['total', $dim])->findAll();
        foreach ($rows as $row) {
            if ($row['dim'] === 'total') {
                return array_filter($rows, static fn (array $row): bool => $row['dim'] === $dim);
            }
        }
        return null;
    }

    private function rawTotal(int $siteId, string $window, array $params): array
    {
        $query = $this->query(
            'SELECT '.self::VIEW_COUNT.' AS views, MIN(ts) AS first_hit, MAX(ts) AS last_hit
             FROM footfall_events WHERE site_id = ? AND '.$window.' GROUP BY day, visitor',
            [$siteId, ...$params]
        );
        $total = self::EMPTY_TOTAL;
        while ($visit = $query->fetch(PDO::FETCH_ASSOC)) {
            $views = (int) $visit['views'];
            $total['views'] += $views;
            ++$total['visitors'];
            if ($views === 1) {
                ++$total['bounces'];
            } else {
                $total['seconds'] += (int) $visit['last_hit'] - (int) $visit['first_hit'];
            }
        }
        return $total;
    }

    private function rawTop(int $siteId, string $dim, string $window, array $params, bool $cap): array
    {
        // Only the fixed dimension names select a column. Events count named hits.
        $column = $dim === 'event' ? 'name' : $dim;
        $where = 'site_id = ? AND kind = ? AND '.$window;
        $params = [$siteId, (int) ($dim === 'event'), ...$params];
        $query = $this->query(
            "SELECT $column AS label, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors
             FROM footfall_events WHERE $where GROUP BY $column",
            $params
        );
        $rows = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $label = $row['label'];
            $display = $label !== '' ? $label : match ($dim) {
                'source' => '(direct)',
                'country' => '(unknown)',
                default => $label,
            };
            $rows[$label] = $this->labelRow($display, $row);
        }
        if (!$cap || count($rows) <= Limits::TOP_LABELS) {
            return array_values($rows);
        }

        $this->sortLabels($rows);
        $kept = array_slice($rows, 0, Limits::TOP_LABELS, true);
        $keptLabels = array_map('strval', array_keys($kept));
        $placeholders = implode(', ', array_fill(0, count($keptLabels), '?'));
        $other = $this->query(
            "SELECT COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors
             FROM footfall_events WHERE $where AND $column NOT IN ($placeholders)",
            [...$params, ...$keptLabels]
        );
        return [...array_values($kept), $this->labelRow('(other)', $other->fetch(PDO::FETCH_ASSOC))];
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

    private function query(string $sql, array $params): PDOStatement
    {
        $query = $this->db->getConnection()->prepare($sql);
        $query->execute($params);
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
