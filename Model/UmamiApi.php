<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

/**
 * Umami's read API (v3 shapes) over Footfall's reports, so Umami clients, dashboards and integrations work
 * unchanged. Auth is a personal "umami_…" key (Authorization: Bearer or x-umami-api-key) that reads what its
 * owner may read, or a site share token (x-umami-share-token) that reads one site.
 *
 * Footfall answers in whole UTC days, or hours for spans under two days, and keeps no region, city, query string
 * or user id: those metric types answer with an empty list.
 */
final class UmamiApi extends Base
{
    public const METRIC_LIMIT = 500;

    /** Umami metric type => Footfall dimension. */
    private const TYPES = [
        'path' => 'path', 'url' => 'path', 'entry' => 'entry', 'exit' => 'exit', 'title' => 'title', 'hostname' => 'hostname',
        'referrer' => 'source', 'channel' => 'channel', 'event' => 'event', 'tag' => 'tag', 'browser' => 'browser',
        'os' => 'os', 'device' => 'device', 'screen' => 'screen', 'language' => 'lang', 'country' => 'country',
        'utmSource' => 'utm_source', 'utmMedium' => 'utm_medium', 'utmCampaign' => 'utm_campaign',
        'utmContent' => 'utm_content', 'utmTerm' => 'utm_term', 'appVersion' => 'app_version', 'model' => 'model',
    ];
    /** Umami fields Footfall deliberately never stores. */
    private const NOT_STORED = ['query', 'domain', 'region', 'city', 'distinctId', 'fullPath', 'segment', 'cohort'];
    /** Umami filter parameter => Footfall filter. */
    private const FILTERS = [
        'path' => 'path', 'url' => 'path', 'referrer' => 'source', 'hostname' => 'hostname', 'host' => 'hostname',
        'title' => 'title', 'os' => 'os', 'browser' => 'browser', 'device' => 'device', 'screen' => 'screen',
        'language' => 'lang', 'country' => 'country', 'event' => 'event', 'tag' => 'tag', 'channel' => 'channel',
        'utmSource' => 'utm_source', 'utmMedium' => 'utm_medium', 'utmCampaign' => 'utm_campaign',
        'utmContent' => 'utm_content', 'utmTerm' => 'utm_term',
    ];
    private const DAY = 86400;

    /** @return array{int, array} */
    public function get(string $path, array $query, array $server, int $now): array
    {
        [$userId, $shared] = $this->auth($server, $now);
        if ($userId === null && $shared === null) {
            return [401, ['message' => 'Unauthorized']];
        }

        if ($path === '/api/me' || $path === '/api/websites') {
            if ($userId === null) {
                return [401, ['message' => 'Unauthorized']];
            }
            if ($path === '/api/me') {
                $user = $this->userModel->getById($userId);
                return [200, ['user' => [
                    'id' => (string) $userId, 'username' => $user['username'],
                    'role' => $user['role'] === Role::APP_ADMIN ? 'admin' : 'user', 'isAdmin' => $user['role'] === Role::APP_ADMIN,
                ]]];
            }
            $sites = array_map(self::website(...), $this->visibleSites($userId));
            return [200, ['data' => $sites, 'count' => count($sites), 'page' => 1, 'pageSize' => max(1, count($sites))]];
        }

        if (!preg_match('~\A/api/(websites|realtime)/([0-9a-fA-F-]{36})((?:/[a-z]+)*)\z~', $path, $match)) {
            return [404, ['message' => 'Not found.']];
        }
        $site = $this->footfallSites->byUuid($match[2]);
        if ($site === null || !$this->canRead($site, $userId, $shared)) {
            return [404, ['message' => 'Website not found.']];
        }
        $resource = $match[1] === 'realtime' ? ($match[3] === '' ? 'realtime' : '') : ltrim($match[3], '/');
        if ($resource === '') {
            return $match[1] === 'realtime' ? [404, ['message' => 'Not found.']] : [200, self::website($site)];
        }

        $siteId = (int) $site['id'];
        if ($resource === 'active') {
            return [200, ['visitors' => $this->footfallReport->active($siteId, $now)]];
        }
        if ($resource === 'realtime') {
            return [200, $this->footfallReport->live($siteId, $now)];
        }
        if (!in_array($resource, ['stats', 'pageviews', 'metrics', 'metrics/expanded'], true)) {
            return [404, ['message' => 'Not found.']];
        }

        $error = '';
        $q = $this->query($siteId, $query, $now, $resource === 'stats', $error);
        if ($q === null) {
            return [400, ['message' => $error]];
        }
        return match ($resource) {
            'stats' => [200, $this->stats($q)],
            'pageviews' => [200, $this->pageviews($q)],
            default => $this->metrics($q, $query, $resource === 'metrics/expanded'),
        };
    }

    /** @return array{?int, ?array} The key's user, or the shared site. */
    private function auth(array $server, int $now): array
    {
        $header = (string) ($server['HTTP_AUTHORIZATION'] ?? '');
        $token = preg_match('/\ABearer\s+(\S+)\z/i', $header, $m) ? $m[1] : (string) ($server['HTTP_X_UMAMI_API_KEY'] ?? '');
        if ($token !== '') {
            return [$this->footfallKeys->userFor($token, $now), null];
        }
        $share = (string) ($server['HTTP_X_UMAMI_SHARE_TOKEN'] ?? '');
        return [null, $share === '' ? null : $this->footfallSites->byShareToken($share)];
    }

    private function canRead(array $site, ?int $userId, ?array $shared): bool
    {
        if ($shared !== null) {
            return (int) $shared['id'] === (int) $site['id'];
        }
        return $userId !== null && ($this->isAdmin($userId)
            || $this->projectPermissionModel->isMember((int) $site['project_id'], $userId));
    }

    private function isAdmin(int $userId): bool
    {
        return $this->userModel->getById($userId)['role'] === Role::APP_ADMIN;
    }

    private function visibleSites(int $userId): array
    {
        $table = $this->db->table('footfall_sites')->asc('id');
        if (!$this->isAdmin($userId)) {
            $projects = $this->projectPermissionModel->getProjectIds($userId);
            if ($projects === []) {
                return [];
            }
            $table->in('project_id', $projects);
        }
        return $table->findAll();
    }

    private static function website(array $site): array
    {
        return [
            'id' => $site['uuid'], 'name' => $site['name'], 'domain' => $site['domain'], 'shareId' => null,
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $site['created_at']), 'kind' => $site['kind'],
        ];
    }

    /** Umami's date range, filters and compare mode as a Footfall Query, or null with $error set. */
    private function query(int $siteId, array $params, int $now, bool $alwaysCompare, string &$error): ?Query
    {
        $request = ['compare' => in_array($params['compare'] ?? '', Query::COMPARE, true) ? $params['compare'] : ($alwaysCompare ? 'prev' : ''), 'f' => []];
        $range = $this->range($params, $now);
        if ($range === null) {
            $error = 'Invalid date range.';
            return null;
        }
        $request += $range;

        foreach ($params as $name => $value) {
            if (in_array($name, self::NOT_STORED, true)) {
                $error = "Footfall does not store $name.";
                return null;
            }
            if (!isset(self::FILTERS[$name])) {
                continue;
            }
            if (preg_match('/\A(neq|c|dnc|gt|lt|gte|lte|bf|af|eq)\.(.*)\z/s', $value, $m)) {
                if ($m[1] !== 'eq') {
                    $error = 'Footfall filters support eq. only.';
                    return null;
                }
                $value = $m[2];
            }
            $request['f'][self::FILTERS[$name]] = $name === 'referrer' && $value === '' ? '(direct)' : $value;
        }
        return Query::fromRequest($siteId, $request, $now);
    }

    /** startAt/endAt (ms), startDate/endDate (ISO) or a period preset, as Query's range parameters. */
    private function range(array $params, int $now): ?array
    {
        $today = intdiv($now, self::DAY) * self::DAY;
        $custom = static fn (int $from, int $to): array => ['range' => 'custom', 'from' => gmdate('Y-m-d', $from), 'to' => gmdate('Y-m-d', $to)];
        if (isset($params['startAt'], $params['endAt'])) {
            if (!ctype_digit($params['startAt']) || !ctype_digit($params['endAt'])) {
                return null;
            }
            $from = intdiv((int) $params['startAt'], 1000);
            $to = min(intdiv((int) $params['endAt'], 1000), $now);
            return $from <= $to && $to - $from < Query::MAX_DAYS * self::DAY ? $custom($from, $to) : null;
        }
        if (isset($params['startDate'], $params['endDate'])) {
            $from = strtotime($params['startDate']);
            $to = strtotime($params['endDate']);
            return $from !== false && $to !== false && $from <= $to && $to - $from < Query::MAX_DAYS * self::DAY
                ? $custom($from, min($to, $now)) : null;
        }
        $period = $params['period'] ?? '24hour';
        $month = (int) gmdate('n', $now);
        $year = (int) gmdate('Y', $now);
        return match ($period) {
            '24h', '24hour' => ['range' => '24h'],
            '7d', '7day' => ['range' => '7d'],
            '30d', '30day' => ['range' => '30d'],
            '90d', '90day' => ['range' => '90d'],
            'today', '0day' => $custom($today, $today),
            '0week' => $custom($today - ((int) gmdate('N', $now) - 1) * self::DAY, $today),
            '0month' => $custom(gmmktime(0, 0, 0, $month, 1, $year), $today),
            '0year' => $custom(gmmktime(0, 0, 0, 1, 1, $year), $today),
            '6month' => $custom(gmmktime(0, 0, 0, $month - 6, (int) gmdate('j', $now) + 1, $year), $today),
            '12month' => $custom(gmmktime(0, 0, 0, $month, (int) gmdate('j', $now) + 1, $year - 1), $today),
            default => null,
        };
    }

    private function stats(Query $q): array
    {
        $five = static fn (array $s): array => [
            'pageviews' => $s['views'], 'visitors' => $s['visitors'], 'visits' => $s['visits'],
            'bounces' => $s['bounces'], 'totaltime' => $s['seconds'],
        ];
        $report = $this->footfallReport;
        return $five($report->summary($q)) + ['comparison' => $five($report->summary($q->comparison() ?? $q->previous()))];
    }

    private function pageviews(Query $q): array
    {
        $series = static function (array $rows): array {
            $out = ['pageviews' => [], 'sessions' => []];
            foreach ($rows as $row) {
                $x = gmdate('Y-m-d H:i:s', $row['ts']);
                $out['pageviews'][] = ['x' => $x, 'y' => $row['views']];
                $out['sessions'][] = ['x' => $x, 'y' => $row['visitors']];
            }
            return $out;
        };
        $iso = static fn (int $ts): string => gmdate('Y-m-d\TH:i:s\Z', $ts);
        $body = $series($this->footfallReport->series($q));
        $other = $q->comparison();
        if ($other !== null) {
            $body += ['startDate' => $iso($q->start), 'endDate' => $iso($q->end),
                'compare' => $series($this->footfallReport->series($other)) + ['startDate' => $iso($other->start), 'endDate' => $iso($other->end)]];
        }
        return $body;
    }

    /** @return array{int, array} */
    private function metrics(Query $q, array $params, bool $expanded): array
    {
        $type = (string) ($params['type'] ?? '');
        if (in_array($type, self::NOT_STORED, true)) {
            return [200, []];
        }
        $dim = self::TYPES[$type] ?? null;
        if ($dim === null) {
            return [400, ['message' => 'Invalid metric type.']];
        }
        $limit = max(1, min(self::METRIC_LIMIT, ctype_digit((string) ($params['limit'] ?? '')) ? (int) $params['limit'] : self::METRIC_LIMIT));
        $offset = min(self::METRIC_LIMIT, ctype_digit((string) ($params['offset'] ?? '')) ? (int) $params['offset'] : 0);
        $rows = $this->footfallReport->top($q, $dim, min(self::METRIC_LIMIT, $limit + $offset));
        $search = mb_strtolower((string) ($params['search'] ?? ''), 'UTF-8');
        if ($search !== '') {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => str_contains(mb_strtolower($row['label'], 'UTF-8'), $search)));
        }
        $rows = array_slice($rows, $offset, $limit);
        $label = static fn (string $label): string => in_array($label, ['(direct)', '(unknown)'], true) ? '' : $label;
        $y = match ($dim) {
            'event' => 'views',
            'entry', 'exit' => 'visits',
            default => 'visitors',
        };
        return [200, array_map(static fn (array $row): array => $expanded ? [
            'name' => $label($row['label']), 'pageviews' => $row['views'], 'visitors' => $row['visitors'],
            'visits' => $row['visits'], 'bounces' => 0, 'totaltime' => 0,
        ] : ['x' => $label($row['label']), 'y' => $row[$y]], $rows)];
    }
}
