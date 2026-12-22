<?php

namespace Kanboard\Plugin\Footfall\Model;

use Closure;
use Kanboard\Core\Base;

/** Goals and funnel steps: a path pattern (with * as a wildcard) or an exact event name. */
final class Goals extends Base
{
    public const PER_SITE = 20;
    public const KINDS = ['path', 'event'];

    public function create(int $siteId, string $name, string $kind, string $pattern): int
    {
        $name = trim($name);
        $pattern = trim($pattern);
        if ($name === '' || mb_strlen($name) > 80 || !in_array($kind, self::KINDS, true) || !$this->validPattern($kind, $pattern)
            || $this->db->table('footfall_goals')->eq('site_id', $siteId)->count() >= self::PER_SITE) {
            return 0;
        }
        return (int) $this->db->table('footfall_goals')->persist(['site_id' => $siteId, 'name' => $name, 'kind' => $kind, 'pattern' => $pattern]);
    }

    public function remove(int $siteId, int $goalId): bool
    {
        return $this->db->table('footfall_goals')->eq('site_id', $siteId)->eq('id', $goalId)->remove();
    }

    public function forSite(int $siteId): array
    {
        return $this->db->table('footfall_goals')->eq('site_id', $siteId)->asc('id')->findAll();
    }

    public const FUNNELS_PER_SITE = 10;
    public const FUNNEL_STEPS = [2, 5];

    /** @param list<array{string, string}> $steps [kind, pattern] pairs */
    public function createFunnel(int $siteId, string $name, array $steps): int
    {
        $name = trim($name);
        $steps = array_values($steps);
        if ($name === '' || mb_strlen($name) > 80 || count($steps) < self::FUNNEL_STEPS[0] || count($steps) > self::FUNNEL_STEPS[1]
            || $this->db->table('footfall_funnels')->eq('site_id', $siteId)->count() >= self::FUNNELS_PER_SITE) {
            return 0;
        }
        foreach ($steps as $step) {
            if (!is_array($step) || count($step) !== 2 || !in_array($step[0], self::KINDS, true) || !is_string($step[1])
                || !$this->validPattern($step[0], $step[1])) {
                return 0;
            }
        }
        $json = json_encode(array_map(static fn (array $step): array => [$step[0], $step[1]], $steps), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 1500) {
            return 0;
        }
        return (int) $this->db->table('footfall_funnels')->persist(['site_id' => $siteId, 'name' => $name, 'steps' => $json]);
    }

    /**
     * Funnel steps typed one per line: a path, or "event:" and an event name. Blank lines are skipped.
     *
     * @return list<array{string, string}>
     */
    public static function parseSteps(string $text): array
    {
        $steps = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $steps[] = str_starts_with($line, 'event:') ? ['event', trim(substr($line, 6))] : ['path', $line];
            }
        }
        return $steps;
    }

    /** @return list<array{id: int, name: string, steps: list<array{string, string}>}> */
    public function funnels(int $siteId): array
    {
        $out = [];
        foreach ($this->db->table('footfall_funnels')->eq('site_id', $siteId)->asc('id')->findAll() as $row) {
            $steps = json_decode($row['steps'], true);
            if (is_array($steps)) {
                $out[] = ['id' => (int) $row['id'], 'name' => $row['name'], 'steps' => $steps];
            }
        }
        return $out;
    }

    public function removeFunnel(int $siteId, int $funnelId): bool
    {
        $query = $this->db->table('footfall_funnels')->eq('site_id', $siteId)->eq('id', $funnelId);
        return $query->exists() && $this->db->table('footfall_funnels')->eq('site_id', $siteId)->eq('id', $funnelId)->remove();
    }

    /** A chart annotation on a UTC day (YYYY-MM-DD). */
    public function addNote(int $siteId, string $date, string $text, int $userId): int
    {
        $text = trim(Normalize::stripControl($text));
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || $text === '' || mb_strlen($text) > 190) {
            return 0;
        }
        return (int) $this->db->table('footfall_notes')->persist([
            'site_id' => $siteId, 'day' => (int) ($m[1].$m[2].$m[3]), 'text' => $text, 'user_id' => $userId,
        ]);
    }

    /** @return list<array{id: int, day: int, text: string}> */
    public function notes(int $siteId, int $firstDay, int $lastDay): array
    {
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'day' => (int) $row['day'], 'text' => $row['text']],
            $this->db->table('footfall_notes')->columns('id', 'day', 'text')->eq('site_id', $siteId)
                ->gte('day', $firstDay)->lte('day', $lastDay)->asc('day')->asc('id')->limit(50)->findAll());
    }

    public function removeNote(int $siteId, int $noteId): bool
    {
        $query = $this->db->table('footfall_notes')->eq('site_id', $siteId)->eq('id', $noteId);
        return $query->exists() && $this->db->table('footfall_notes')->eq('site_id', $siteId)->eq('id', $noteId)->remove();
    }

    public function validPattern(string $kind, string $pattern): bool
    {
        return $kind === 'event'
            ? $pattern !== '' && Normalize::eventName($pattern) === $pattern
            : str_starts_with($pattern, '/') && strlen($pattern) <= Limits::PATH_MAX && Normalize::stripControl($pattern) === $pattern;
    }

    /** @return array{string, array} an SQL condition on footfall_events and its values */
    public function condition(array $goal): array
    {
        if ($goal['kind'] === 'event') {
            return ['kind = 1 AND name = ?', [$goal['pattern']]];
        }
        if (!str_contains($goal['pattern'], '*')) {
            return ['kind = 0 AND path = ?', [$goal['pattern']]];
        }
        $like = str_replace(['!', '%', '_', '*'], ['!!', '!%', '!_', '%'], $goal['pattern']);
        return ["kind = 0 AND path LIKE ? ESCAPE '!'", [$like]];
    }

    public function matcher(string $kind, string $pattern): Closure
    {
        if ($kind === 'event') {
            return static fn (array $row): bool => (int) $row['kind'] === 1 && $row['name'] === $pattern;
        }
        $regex = '~\A'.str_replace('\*', '.*', preg_quote($pattern, '~')).'\z~s';
        return static fn (array $row): bool => (int) $row['kind'] === 0 && preg_match($regex, $row['path']) === 1;
    }
}
