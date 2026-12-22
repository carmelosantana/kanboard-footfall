<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

/** The read-only page behind a site's share token: the analytics page without management, setup or sign-in. */
final class FootfallShareController extends BaseController
{
    use DashPage;

    public function show(): void
    {
        [$site, $token] = $this->shared();
        $route = ['plugin' => 'Footfall', 'token' => $token];
        $this->response
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'no-referrer');
        $this->response->html($this->helper->layout->app('Footfall:share/show', $this->dashParams(
            $site, [$site], 'FootfallShareController', 'show', $route, [],
            $this->helper->url->href('FootfallShareController', 'live', $route),
            ['controller' => 'FootfallShareController', 'action' => 'show', 'plugin' => 'Footfall', 'token' => $token],
        ) + [
            'title' => $site['name'],
            'no_layout' => true,
            'canManage' => false,
            'shared' => true,
            'siteRoute' => $route,
            'projectRoute' => $route,
        ]));
    }

    public function live(): void
    {
        [$site] = $this->shared();
        $this->response->json($this->footfallReport->realtime((int) $site['id'], time()));
    }

    /** @return array{array, string} the shared site and its token */
    private function shared(): array
    {
        $token = $this->request->getStringParam('token', '');
        $site = is_string($token) ? $this->footfallSites->byShareToken($token) : null;
        if ($site === null) {
            throw new AccessForbiddenException();
        }
        return [$site, $token];
    }
}
