<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use PDO;

/**
 * Per-minute budgets counted when a request arrives, for input whose own rows cannot be counted: app events carry
 * their own time, and beacons only add to counters. Keys are hashes under the day's salt; a minute's rows go when
 * the site's next minute starts.
 */
final class Rate extends Base
{
    /** Whether a shared budget is already used up. Asked first, so a request that will be refused writes nothing. */
    public function spent(int $siteId, string $kind, int $now, int $max): bool
    {
        $query = $this->db->getConnection()->prepare('SELECT hits FROM footfall_rate WHERE site_id = ? AND minute = ? AND rkey = ?');
        $query->execute([$siteId, intdiv($now, 60), self::key($kind, '')]);
        return (int) $query->fetchColumn() >= $max;
    }

    private static function key(string $kind, string $who): string
    {
        return substr(hash('sha256', $kind."\0".$who), 0, 16);
    }

    /** Counts $n against the budget and returns how many of them fit under $max this minute. */
    public function take(int $siteId, string $kind, string $who, int $now, int $n, int $max): int
    {
        $minute = intdiv($now, 60);
        $key = [$siteId, $minute, self::key($kind, $who)];
        $pdo = $this->db->getConnection();
        $pdo->prepare('INSERT INTO footfall_rate (site_id, minute, rkey, hits) VALUES (?, ?, ?, ?) '
            .($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? 'ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)'
                : 'ON CONFLICT (site_id, minute, rkey) DO UPDATE SET hits = footfall_rate.hits + excluded.hits'))
            ->execute([...$key, $n]);
        $query = $pdo->prepare('SELECT hits FROM footfall_rate WHERE site_id = ? AND minute = ? AND rkey = ?');
        $query->execute($key);
        $before = (int) $query->fetchColumn() - $n;
        if ($before === 0) {
            $pdo->prepare('DELETE FROM footfall_rate WHERE site_id = ? AND minute < ?')->execute([$siteId, $minute]);
        }
        return max(0, min($n, $max - $before));
    }
}
