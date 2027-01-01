<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Footfall\Model\Limits;
use Kanboard\Plugin\Footfall\Model\Normalize;
use Kanboard\Plugin\Footfall\Model\Query;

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

    /** "Open on page": a fresh overlay ticket in the fragment of the site's own page. */
    public function heatOverlay(): void
    {
        $project = $this->getProject();
        $site = $this->pickSite((int) $project['id'], $this->footfallSites->forProject((int) $project['id']));
        $path = $this->request->getStringParam('heat', '');
        if ($site === null || $site['kind'] !== 'web' || (int) ($site['heatmaps'] ?? 0) !== 1 || !is_string($path)
            || !str_starts_with($path, '/') || strlen($path) > Limits::PATH_MAX || Normalize::stripControl($path) !== $path) {
            throw new AccessForbiddenException();
        }
        $params = [];
        foreach (['range', 'from', 'to'] as $key) {
            $value = $this->request->getStringParam($key, null);
            if (is_string($value)) {
                $params[$key] = $value;
            }
        }
        $now = time();
        $q = Query::fromRequest((int) $site['id'], $params, $now);
        $token = $this->footfallHeat->overlayToken((int) $site['id'], $path, $q->firstDay(), $q->lastDay(), $now);
        // A page that goes on by itself, no redirect: someone who had to log in first comes from the login page's form, and since
        // Kanboard 1.2.61 a browser stops a form that leads to another address, redirects included. This page ends the form's way.
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->template->render('Footfall:dash/go', ['to' => 'https://'.$site['domain'].str_replace('#', '%23', $path).'#footfall-heat='.$token, 'domain' => $site['domain']]));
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
