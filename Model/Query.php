<?php

namespace Kanboard\Plugin\Footfall\Model;

/**
 * One report request: a site, a UTC window, a bucket unit, filters and a comparison mode. Built from query
 * parameters (?range=30d&compare=prev&f[country]=DE, or range=custom&from=…&to=…) and turned back into them, so
 * every view on the dashboard is a link.
 */
final class Query
{
    public const RANGES = ['24h', '7d', '30d', '90d', 'custom'];
    public const COMPARE = ['prev', 'yoy'];
    public const MAX_DAYS = 400;
    private const DAY = 86400;
    private const HOUR = 3600;

    /** Filterable dimension => column. "event" selects whole visits that fired the event. */
    public const FILTERS = [
        'path' => 'path', 'source' => 'source', 'channel' => 'channel', 'device' => 'device', 'browser' => 'browser',
        'os' => 'os', 'country' => 'country', 'lang' => 'lang', 'screen' => 'screen', 'hostname' => 'hostname',
        'tag' => 'tag', 'event' => 'name', 'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium',
        'utm_campaign' => 'utm_campaign', 'utm_content' => 'utm_content', 'utm_term' => 'utm_term',
        'app_version' => 'app_version', 'model' => 'model', 'title' => 'title',
    ];
    private const BLANK = ['source' => '(direct)', 'country' => '(unknown)'];

    private function __construct(
        public readonly int $siteId,
        public readonly string $range,
        public readonly int $start,
        public readonly int $end,
        public readonly string $unit,
        public readonly array $filters,
        public readonly string $compare,
        public readonly int $now,
        private readonly array $dates = [],
    ) {
    }

    public static function fromRequest(int $siteId, array $params, int $now): self
    {
        $filters = [];
        foreach (is_array($params['f'] ?? null) ? $params['f'] : [] as $dim => $value) {
            if (isset(self::FILTERS[$dim]) && is_string($value) && strlen($value) <= Limits::PATH_MAX) {
                $filters[$dim] = ($value === (self::BLANK[$dim] ?? null)) ? '' : $value;
            }
        }
        $compare = in_array($params['compare'] ?? '', self::COMPARE, true) ? $params['compare'] : '';
        $range = is_string($params['range'] ?? null) && in_array($params['range'], self::RANGES, true) ? $params['range'] : '7d';
        $today = self::floor($now, self::DAY);

        if ($range === 'custom') {
            $from = self::date($params['from'] ?? null);
            $to = self::date($params['to'] ?? null);
            if ($from !== null && $to !== null && $from <= $to && $from <= $today && ($to - $from) / self::DAY < self::MAX_DAYS) {
                $end = min($now, $to + self::DAY - 1);
                $unit = $end - $from < 2 * self::DAY ? 'hour' : 'day';
                return new self($siteId, 'custom', $from, $end, $unit, $filters, $compare, $now,
                    ['from' => gmdate('Y-m-d', $from), 'to' => gmdate('Y-m-d', $to)]);
            }
            $range = '7d';
        }
        if ($range === '24h') {
            return new self($siteId, '24h', self::floor($now, self::HOUR) - 23 * self::HOUR, $now, 'hour', $filters, $compare, $now);
        }
        return new self($siteId, $range, $today - ((int) $range - 1) * self::DAY, $now, 'day', $filters, $compare, $now);
    }

    /** The same span immediately before. */
    public function previous(): self
    {
        $span = $this->span();
        return $this->shifted($this->start - $span, $this->end - $span);
    }

    /** The same dates a year earlier. */
    public function yearAgo(): self
    {
        $back = static fn (int $ts): int => (int) strtotime('-1 year', $ts);
        return $this->shifted($back($this->start), $back($this->end));
    }

    public function comparison(): ?self
    {
        return match ($this->compare) {
            'prev' => $this->previous(),
            'yoy' => $this->yearAgo(),
            default => null,
        };
    }

    public function withFilter(string $dim, string $value): self
    {
        if (!isset(self::FILTERS[$dim])) {
            return $this;
        }
        return new self($this->siteId, $this->range, $this->start, $this->end, $this->unit,
            [$dim => $value] + $this->filters, $this->compare, $this->now, $this->dates);
    }

    public function without(string $dim): self
    {
        $filters = $this->filters;
        unset($filters[$dim]);
        return new self($this->siteId, $this->range, $this->start, $this->end, $this->unit, $filters, $this->compare, $this->now, $this->dates);
    }

    /** Query parameters that rebuild this query, for links. */
    public function params(): array
    {
        $params = ['range' => $this->range] + $this->dates;
        if ($this->compare !== '') {
            $params['compare'] = $this->compare;
        }
        if ($this->filters !== []) {
            $params['f'] = [];
            foreach ($this->filters as $dim => $value) {
                $params['f'][$dim] = $value === '' && isset(self::BLANK[$dim]) ? self::BLANK[$dim] : $value;
            }
        }
        return $params;
    }

    public function firstDay(): int
    {
        return (int) gmdate('Ymd', $this->start);
    }

    public function lastDay(): int
    {
        return (int) gmdate('Ymd', $this->end);
    }

    /** UTC day starts covered by the window. */
    public function dayStarts(): array
    {
        return range(self::floor($this->start, self::DAY), self::floor($this->end, self::DAY), self::DAY);
    }

    public function hourStarts(): array
    {
        return range(self::floor($this->start, self::HOUR), self::floor($this->end, self::HOUR), self::HOUR);
    }

    public function span(): int
    {
        return $this->unit === 'hour' && $this->range === '24h'
            ? 24 * self::HOUR
            : count($this->dayStarts()) * self::DAY;
    }

    private function shifted(int $start, int $end): self
    {
        return new self($this->siteId, $this->range, $start, $end, $this->unit, $this->filters, '', $this->now, $this->dates);
    }

    private static function date(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function floor(int $ts, int $interval): int
    {
        return intdiv($ts, $interval) * $interval;
    }
}
