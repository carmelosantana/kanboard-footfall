<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

final class FootfallController extends BaseController
{
    use DashPage;

    public function show(): void
    {
        $project = $this->getProject();
        $projectId = (int) $project['id'];
        $sites = $this->footfallSites->forProject($projectId);
        $site = $this->pickSite($projectId, $sites);
        $this->runMaintenance();

        $params = [
            'project' => $project,
            'title' => t('Analytics'),
            'canManage' => $this->helper->user->hasProjectAccess('FootfallSiteController', 'create', $projectId),
            'site' => $site,
        ];
        if ($site === null) {
            $this->response->html($this->helper->layout->project('Footfall:analytics/show', $params));
            return;
        }

        $route = ['plugin' => 'Footfall', 'project_id' => $projectId];
        $siteRoute = $route + ['site_id' => (int) $site['id']];
        $links = [];
        foreach ($sites as $item) {
            $links[(int) $item['id']] = $this->helper->url->href('FootfallController', 'show', $route + ['site_id' => (int) $item['id']]);
        }
        $this->response->html($this->helper->layout->project('Footfall:analytics/show', $params + $this->dashParams(
            $site, $sites, 'FootfallController', 'show', $siteRoute, $links,
            $this->helper->url->href('FootfallController', 'live', $siteRoute),
            ['controller' => 'FootfallController', 'action' => 'show', 'plugin' => 'Footfall', 'project_id' => $projectId, 'site_id' => (int) $site['id']],
        ) + ['siteRoute' => $siteRoute, 'projectRoute' => $route]));
    }

    /** The range's series or one dimension as CSV. */
    public function export(): void
    {
        $project = $this->getProject();
        $site = $this->pickSite((int) $project['id'], $this->footfallSites->forProject((int) $project['id']));
        if ($site === null) {
            throw new AccessForbiddenException();
        }
        $this->dashExport($site);
    }

    /** Realtime figures for the poll on the Brief: active visitors, views per minute, the latest hits. */
    public function live(): void
    {
        $project = $this->getProject();
        $site = $this->pickSite((int) $project['id'], $this->footfallSites->forProject((int) $project['id']));
        if ($site === null) {
            throw new AccessForbiddenException();
        }
        $this->response->json($this->footfallReport->realtime((int) $site['id'], time()));
    }

    private function pickSite(int $projectId, array $sites): ?array
    {
        $requested = $this->request->getStringParam('site_id', null);
        if ($requested === null) {
            return $sites[0] ?? null;
        }
        if ((!is_string($requested) && !is_int($requested)) || !ctype_digit((string) $requested)) {
            throw new AccessForbiddenException();
        }
        return $this->footfallSites->find($projectId, (int) $requested) ?? throw new AccessForbiddenException();
    }

    private function runMaintenance(): void
    {
        if ($this->footfallMaintenance->claimPageRun(time())) {
            $this->footfallMaintenance->run(time() + 2);
        }
    }
}
