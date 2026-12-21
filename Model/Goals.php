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
