<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;

/**
 * What one dashboard request shows: the URL state (chapter, chart metric, card tabs and sorts), the report
 * window and only the numbers that chapter needs, so a request pays for what it renders.
 */
final class Dashboard extends Base
{
    public const VIEWS = ['brief', 'acquisition', 'content', 'audience', 'outcomes', 'experience'];
    public const METRICS = ['visitors', 'visits', 'views'];
    public const SORT_KEYS = ['label', 'visitors', 'views', 'visits', 'change'];
    /** Card id => the dimensions it can show, as tabs. */
    public const CARDS = [
        'chan' => ['channel'],
        'src' => ['source', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'],
        'page' => ['path', 'entry', 'exit', 'title', 'hostname', 'tag'],
        'geo' => ['country', 'lang'],
        'tech' => ['device', 'browser', 'os', 'screen'],
        'scr' => ['path', 'event'],
        'rel' => ['app_version', 'os'],
        'dev' => ['model', 'country'],
    ];
    public const VIEW_CARDS = [
        'acquisition' => ['chan', 'src'],
        'content' => ['page'],
        'audience' => ['geo', 'tech'],
    ];
    public const APP_CARDS = ['scr', 'rel', 'dev'];
    public const HEAT_DEVICES = ['desktop', 'mobile', 'tablet'];
    private const ROWS = 50;

    public function state(array $params): array
    {
        $view = in_array($params['view'] ?? '', self::VIEWS, true) ? $params['view'] : 'brief';
        $metric = in_array($params['metric'] ?? '', self::METRICS, true) ? $params['metric'] : 'visitors';
        $tab = [];
        foreach (is_array($params['tab'] ?? null) ? $params['tab'] : [] as $card => $dim) {
            if (isset(self::CARDS[$card]) && in_array($dim, self::CARDS[$card], true)) {
                $tab[$card] = $dim;
            }
        }
        $sort = [];
        foreach (is_array($params['sort'] ?? null) ? $params['sort'] : [] as $card => $value) {
            if (isset(self::CARDS[$card]) && is_string($value) && preg_match('/\A([a-z]+)\.(asc|desc)\z/', $value, $m)
                && in_array($m[1], self::SORT_KEYS, true)) {
                $sort[$card] = [$m[1], $m[2]];
            }
        }
        $heat = $params['heat'] ?? null;
        $heat = is_string($heat) && str_starts_with($heat, '/') && strlen($heat) <= Limits::PATH_MAX && Normalize::stripControl($heat) === $heat ? $heat : null;
        $device = in_array($params['hdev'] ?? '', self::HEAT_DEVICES, true) ? $params['hdev'] : 'desktop';
        return ['view' => $view, 'metric' => $metric, 'tab' => $tab, 'sort' => $sort, 'heat' => $heat, 'hdev' => $device];
    }

    public function build(array $site, array $params, int $now): array
    {
        return $this->footfallReport->within(fn (): array => $this->page($site, $params, $now));
    }

    private function page(array $site, array $params, int $now): array
    {
        $report = $this->footfallReport;
        $siteId = (int) $site['id'];
        $state = $this->state($params);
        $q = Query::fromRequest($siteId, $params, $now);
        $cmp = $q->comparison();
        $app = ($site['kind'] ?? 'web') === 'app';
        if ($app) {
            $state['view'] = 'brief';
        }

        $page = [
            'state' => $state, 'q' => $q, 'cmp' => $cmp, 'app' => $app,
            'totals' => $report->summary($q), 'previous' => $cmp === null ? null : $report->summary($cmp),
            'series' => $report->series($q), 'prevSeries' => $cmp === null ? null : $report->series($cmp),
            'notes' => $this->footfallGoals->notes($siteId, $q->firstDay(), $q->lastDay()),
        ];

        if ($app) {
            foreach (self::APP_CARDS as $card) {
                $page['cards'][$card] = $this->card($q, $cmp, $card, $state);
            }
            return $page;
        }

        switch ($state['view']) {
            case 'brief':
                $tables = [];
                $before = [];
                foreach (['channel', 'path', 'country', 'device'] as $dim) {
                    $tables[$dim] = $report->top($q, $dim, self::ROWS);
                    if ($cmp !== null && $dim !== 'device') {
                        $before[$dim] = $report->top($cmp, $dim, Limits::TOP_LABELS);
                    }
                }
                $page['tables'] = $tables + ['exit' => $report->top($q, 'exit', 1)];
                $page['movers'] = $cmp === null ? [] : Display::movers($tables, $before, ['channel', 'path', 'country'], 3);
                $page['goals'] = $this->goals($q, $cmp, $page['totals'], $page['previous']);
                $page['revenue'] = $report->revenue($q);
                $page['vitals'] = $report->vitals($q);
                $page['dayHour'] = $report->dayHour($q);
                $page['live'] = $report->realtime($siteId, $now);
                break;
            case 'audience':
                $page['dayHour'] = $report->dayHour($q);
                break;
            case 'outcomes':
                $page['goals'] = $this->goals($q, $cmp, $page['totals'], $page['previous']);
                $funnels = $this->footfallGoals->funnels($siteId);
                $visits = $funnels === [] ? 0 : $report->funnelVisits($q);
                $page['funnels'] = array_map(fn (array $funnel): array => $funnel + ['result' => $report->funnel($q, $funnel['steps'], $visits)], $funnels);
                $page['events'] = $this->events($q, $cmp);
                $page['revenue'] = $report->revenue($q);
                break;
            case 'experience':
                $page['vitals'] = $report->vitals($q);
                if ((int) ($site['heatmaps'] ?? 0) === 1) {
                    $page['heat'] = $this->heat($siteId, $q, $state);
                }
                $replay = $this->footfallReplay;
                if ((int) ($site['replay'] ?? 0) === 1 && !$replay->serverOff()) {
                    $page['replays'] = ['total' => $replay->total($siteId), 'list' => $replay->recent($siteId, 25), 'views' => $replay->views($siteId, 8)];
                }
                break;
        }
        foreach (self::VIEW_CARDS[$state['view']] ?? [] as $card) {
            $page['cards'][$card] = $this->card($q, $cmp, $card, $state);
        }
        return $page;
    }

    /** One page's heat: the pages that have some, its top elements, scroll reach and click grid for one device. */
    private function heat(int $siteId, Query $q, array $state): array
    {
        $heat = $this->footfallHeat;
        [$first, $last] = [$q->firstDay(), $q->lastDay()];
        $pages = $heat->pages($siteId, $first, $last);
        $path = $state['heat'] ?? ($pages[0]['path'] ?? null);
        if ($path === null) {
            return ['pages' => [], 'path' => null, 'device' => $state['hdev'], 'elements' => [], 'reach' => [], 'grid' => []];
        }
        return [
            'pages' => $pages,
            'path' => $path,
            'device' => $state['hdev'],
            'elements' => $heat->elements($siteId, $path, $first, $last),
            'reach' => $heat->reach($siteId, $path, $first, $last),
            'grid' => $heat->grid($siteId, $path, $state['hdev'], $first, $last),
        ];
    }

    /**
     * The sites rail and the global index: each site with its visitors over the last 24 hours, the 24 hours
     * before and per hour.
     */
    public function rail(array $sites, int $now): array
    {
        $counts = $this->footfallReport->rail(array_column($sites, 'id'), $now);
        return array_map(static fn (array $site): array => [
            'id' => (int) $site['id'], 'project_id' => (int) $site['project_id'], 'name' => $site['name'],
            'domain' => $site['domain'], 'kind' => $site['kind'] ?? 'web', 'enabled' => (int) $site['enabled'],
        ] + $counts[(int) $site['id']], $sites);
    }

    /** Every site a user may read, with its project's name, ordered by project then site. Admins read all. */
    public function visibleSites(int $userId, bool $admin): array
    {
        $query = $this->db->table('footfall_sites')
            ->columns('footfall_sites.*', 'projects.name AS project_name')
            ->join('projects', 'id', 'project_id')
            ->eq('projects.is_active', 1)
            ->asc('projects.name')->asc('footfall_sites.name');
        if (!$admin) {
            $projects = $this->projectPermissionModel->getActiveProjectIds($userId);
            if ($projects === []) {
                return [];
            }
            $query->in('footfall_sites.project_id', $projects);
        }
        return $query->findAll();
    }

    /**
     * The global "All sites" page: each site's totals and visitor series for one window, and their sum. Visitors
     * add up across sites, since a visitor is counted per site and per day.
     */
    public function overview(array $sites, array $params, int $now): array
    {
        $report = $this->footfallReport;
        $sum = ['views' => 0, 'visitors' => 0, 'visits' => 0, 'bounces' => 0, 'seconds' => 0, 'events' => 0];
        $prevSum = $sum;
        $series = null;
        $prevSeries = null;
        $rows = [];
        $q = null;
        $cmp = null;
        $windows = [];
        $before = [];
        foreach ($sites as $site) {
            $q = Query::fromRequest((int) $site['id'], array_diff_key($params, ['f' => true]), $now);
            $cmp = $q->comparison();
            $windows[] = $q;
            if ($cmp !== null) {
                $before[] = $cmp;
            }
        }
        // Every site in a fixed number of reads, not a handful per site.
        $current = $report->many($windows);
        $then = $report->many($before);
        foreach ($sites as $site) {
            $id = (int) $site['id'];
            $totals = $current[$id]['totals'];
            $previous = $then[$id]['totals'] ?? null;
            $points = $current[$id]['series'];
            foreach ($sum as $key => $value) {
                $sum[$key] = $value + $totals[$key];
                $prevSum[$key] += $previous[$key] ?? 0;
            }
            $series = $series === null ? $points : self::addSeries($series, $points);
            if (isset($then[$id])) {
                $prevPoints = $then[$id]['series'];
                $prevSeries = $prevSeries === null ? $prevPoints : self::addSeries($prevSeries, $prevPoints);
            }
            $rows[] = ['site' => $site, 'totals' => $totals, 'previous' => $previous, 'spark' => array_column($points, 'visitors')];
        }
        usort($rows, static fn (array $a, array $b): int => $b['totals']['visitors'] <=> $a['totals']['visitors']
            ?: strcmp($a['site']['name'], $b['site']['name']));
        return [
            'q' => $q ?? Query::fromRequest(0, $params, $now), 'cmp' => $cmp, 'rows' => $rows,
            'totals' => $sum + Report::derived($sum), 'previous' => $cmp === null ? null : $prevSum + Report::derived($prevSum),
            'series' => $series ?? [], 'prevSeries' => $prevSeries,
            'state' => ['view' => 'brief', 'metric' => in_array($params['metric'] ?? '', self::METRICS, true) ? $params['metric'] : 'visitors', 'tab' => [], 'sort' => []],
            'notes' => [],
        ];
    }

    private static function addSeries(array $a, array $b): array
    {
        foreach ($a as $i => $row) {
            foreach (['views', 'visitors', 'visits'] as $key) {
                $a[$i][$key] = $row[$key] + ($b[$i][$key] ?? 0);
            }
        }
        return $a;
    }

    /** One table card: the chosen (or first non-empty) tab, its rows, sorted, with last period's visitors. */
    private function card(Query $q, ?Query $cmp, string $card, array $state): array
    {
        $report = $this->footfallReport;
        $tabs = $report->presentDims($q, self::CARDS[$card]);
        $dim = in_array($state['tab'][$card] ?? '', $tabs, true) ? $state['tab'][$card] : ($tabs[0] ?? null);
        if ($dim === null) {
            return ['dim' => null, 'tabs' => [], 'rows' => [], 'sort' => null];
        }
        $rows = $report->top($q, $dim, self::ROWS);
        if ($cmp !== null) {
            $was = array_column($report->top($cmp, $dim, Limits::TOP_LABELS), 'visitors', 'label');
            foreach ($rows as &$row) {
                $row['prev_visitors'] = (int) ($was[$row['label']] ?? 0);
            }
            unset($row);
        }
        $sort = $state['sort'][$card] ?? null;
        if ($sort !== null && ($sort[0] !== 'change' || $cmp !== null)) {
            [$key, $dir] = $sort;
            usort($rows, static function (array $a, array $b) use ($key, $dir): int {
                $order = match ($key) {
                    'label' => strcmp($a['label'], $b['label']),
                    'change' => ($a['visitors'] - $a['prev_visitors']) <=> ($b['visitors'] - $b['prev_visitors']),
                    default => $a[$key] <=> $b[$key],
                };
                return ($dir === 'asc' ? $order : -$order) ?: strcmp($a['label'], $b['label']);
            });
        }
        return ['dim' => $dim, 'tabs' => $tabs, 'rows' => $rows, 'sort' => $sort];
    }

    /** Goals with last period's rate. The totals are the page's summaries, so goals do not read them again. */
    private function goals(Query $q, ?Query $cmp, array $totals, ?array $previous): array
    {
        $goals = $this->footfallReport->goals($q, $totals['visits']);
        if ($cmp !== null && $goals !== []) {
            $before = array_column($this->footfallReport->goals($cmp, $previous['visits'], $goals), 'rate', 'id');
            foreach ($goals as &$goal) {
                $goal['prev_rate'] = $before[$goal['id']] ?? 0.0;
            }
            unset($goal);
        }
        return $goals;
    }

    private function events(Query $q, ?Query $cmp): array
    {
        $events = $this->footfallReport->events($q);
        if ($cmp !== null && $events !== []) {
            $before = array_column($this->footfallReport->top($cmp, 'event', Limits::TOP_LABELS), 'views', 'label');
            foreach ($events as &$event) {
                $event['prev'] = (int) ($before[$event['name']] ?? 0);
            }
            unset($event);
        }
        return $events;
    }
}
