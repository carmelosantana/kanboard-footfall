<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Model\Stats;

final class FootfallController extends BaseController
{
    public function show(): void
    {
        $project = $this->getProject();
        $projectId = (int) $project['id'];
        $sites = $this->footfallSites->forProject($projectId);
        $requestedSite = $this->request->getStringParam('site_id', null);
        if ($requestedSite === null) {
            $site = $sites[0] ?? null;
        } else {
            if ((!is_string($requestedSite) && !is_int($requestedSite)) || !ctype_digit((string) $requestedSite)) {
                throw new AccessForbiddenException();
            }
            $site = $this->footfallSites->find($projectId, (int) $requestedSite);
            if ($site === null) {
                throw new AccessForbiddenException();
            }
        }

        if ($this->footfallMaintenance->claimPageRun(time())) {
            $this->footfallMaintenance->run(time() + 2);
        }

        $range = $this->request->getStringParam('range', '7d');
        if (!in_array($range, Stats::RANGES, true)) {
            $range = '7d';
        }
        $params = [
            'project' => $project,
            'title' => t('Analytics'),
            'canManage' => $this->helper->user->hasProjectAccess('FootfallSiteController', 'create', $projectId),
            'site' => $site,
            'sites' => $sites,
            'range' => $range,
        ];
        if ($site !== null) {
            $siteId = (int) $site['id'];
            $now = time();
            $params['arrival'] = $this->footfallStats->arrival($site, $now);
            $params['hasData'] = $this->footfallStats->hasData($siteId);
            if ($params['hasData']) {
                $params['totals'] = $this->footfallStats->totals($siteId, $range, $now);
                $params['series'] = $this->footfallStats->series($siteId, $range, $now);
                foreach (Stats::DIMS as $dim) {
                    $params['tables'][$dim] = $this->footfallStats->top($siteId, $range, $dim, $now);
                }
                $params['attribution'] = Sources::attribution($this->footfallState->get('geo_active', 'off'));
            }
        }

        $this->response->html($this->helper->layout->project('Footfall:analytics/show', $params));
    }
}
