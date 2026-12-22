<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Plugin\Footfall\Model\Csv;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Model\Limits;
use Kanboard\Plugin\Footfall\Model\Query;
use Kanboard\Plugin\Footfall\Model\Report;

/** Builds the parameters of templates/dash/page.php, for the project page and the global page alike. */
trait DashPage
{
    /** URL state the page keeps in its links: range, comparison, filters, chapter, chart metric, card tabs and sorts. */
    private static array $dashState = ['range', 'from', 'to', 'compare', 'f', 'view', 'metric', 'tab', 'sort', 'heat', 'hdev'];

    /**
     * Everything templates/dash/page.php needs for one site.
     *
     * @param array<int, string> $siteLinks
     */
    private function dashParams(array $site, array $sites, string $controller, string $action, array $route, array $siteLinks, string $liveUrl, array $formParams): array
    {
        $state = [];
        foreach (self::$dashState as $key) {
            // getStringParam hands back arrays (f[…], tab[…], sort[…]) as they arrived.
            $value = $this->request->getStringParam($key, null);
            if ($value !== null) {
                $state[$key] = $value;
            }
        }
        $now = time();
        $siteId = (int) $site['id'];
        $hasData = $this->footfallStats->hasData($siteId);
        $page = $hasData ? $this->footfallDashboard->build($site, $state, $now) : [];
        $clean = $hasData ? $page['q']->params() + array_intersect_key($state, array_flip(['view', 'metric', 'tab', 'sort', 'heat', 'hdev'])) : [];
        $this->helper->footfallDash->context($controller, $action, $route, $clean);

        return [
            'site' => $site,
            'rail' => $this->footfallDashboard->rail($sites, $now),
            'siteLinks' => $siteLinks,
            'liveUrl' => $liveUrl,
            'formParams' => $formParams + array_diff_key(
                array_filter($clean, 'is_string'), array_flip(['range', 'from', 'to'])
            ),
            'arrival' => $this->footfallStats->arrival($site, $now),
            'hasData' => $hasData,
            'page' => $page,
            'attribution' => $hasData ? Sources::attribution($this->footfallState->get('geo_active', 'off')) : [],
        ];
    }


    /** The range's series, or one dimension's rows with dim=…, as a CSV download. Filters and range come from the URL. */
    private function dashExport(array $site): void
    {
        $params = [];
        foreach (['range', 'from', 'to', 'f'] as $key) {
            $value = $this->request->getStringParam($key, null);
            if ($value !== null) {
                $params[$key] = $value;
            }
        }
        $now = time();
        $q = Query::fromRequest((int) $site['id'], $params, $now);
        $dim = $this->request->getStringParam('dim', '');
        if (is_string($dim) && in_array($dim, Report::DIMS, true)) {
            $rows = array_map(static fn (array $r): array => [$r['label'], $r['visitors'], $r['visits'], $r['views']],
                $this->footfallReport->top($q, $dim, Limits::TOP_LABELS));
            $csv = Csv::build([$dim, 'visitors', 'visits', 'views'], $rows);
        } else {
            $hourly = $q->unit === 'hour';
            $rows = array_map(static fn (array $r): array => [gmdate($hourly ? 'Y-m-d H:00' : 'Y-m-d', $r['ts']), $r['visitors'], $r['visits'], $r['views']],
                $this->footfallReport->series($q));
            $csv = Csv::build([$hourly ? 'hour' : 'date', 'visitors', 'visits', 'views'], $rows);
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $site['name'])), '-') ?: 'site';
        $this->response
            ->withContentType('text/csv; charset=utf-8')
            ->withFileDownload($slug.'-'.$q->range.'-'.gmdate('Y-m-d', $now).'.csv')
            ->withBody($csv)
            ->send();
    }
}
