<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Plugin\Footfall\Model\Geo\Sources;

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

}
