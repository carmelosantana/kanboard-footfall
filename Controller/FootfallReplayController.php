<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

/**
 * Watching a recording, for project managers only. The recording is page content from a stranger's browser, so it is
 * treated as hostile. rrweb rebuilds it in a nested frame sandboxed without scripts, so recorded markup never runs.
 * That frame must share the player's origin, so the player document is same-origin, but its CSP lets only rrweb's
 * replayer and Footfall's controls run (by nonce) and nothing load from or leave for anywhere else.
 */
final class FootfallReplayController extends BaseController
{
    public function watch(): void
    {
        [$project, $site, $recording] = $this->load();
        $route = ['plugin' => 'Footfall', 'project_id' => (int) $project['id'], 'site_id' => (int) $site['id']];
        $this->response->html($this->helper->layout->project('Footfall:replay/watch', [
            'project' => $project,
            'title' => t('Session replay'),
            'site' => $site,
            'recording' => $recording,
            'playerUrl' => $this->helper->url->href('FootfallReplayController', 'player', $route + ['id' => (int) $recording['id']]),
            'backUrl' => $this->helper->url->href('FootfallController', 'show', $route + ['view' => 'experience']),
        ]));
    }

    public function player(): void
    {
        [, $site, $recording] = $this->load();
        $replay = $this->footfallReplay;
        $replay->logView((int) $site['id'], (int) $recording['id'], (int) $this->userSession->getId(), time());
        $nonce = base64_encode(random_bytes(18));
        $events = json_encode($replay->events((int) $recording['id']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $assets = $this->helper->url->dir().'plugins/Footfall/Assets/';

        $this->response->withHeader('Content-Security-Policy', implode(' ', [
            "default-src 'none';",
            "script-src 'nonce-$nonce';",
            "style-src 'unsafe-inline';",
            'img-src data:;',
            "font-src 'none';",
            "media-src 'none';",
            "object-src 'none';",
            "frame-src 'none';",
            "connect-src 'none';",
            "form-action 'none';",
            "base-uri 'none';",
            "frame-ancestors 'self';",
            'sandbox allow-scripts allow-same-origin;',
        ]));
        $this->response->withHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->response->withHeader('Referrer-Policy', 'no-referrer');
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->withHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->response->html($this->template->render('Footfall:replay/player', [
            'nonce' => $nonce,
            'events' => $events === false ? '[]' : $events,
            'css' => (string) file_get_contents(__DIR__.'/../Assets/vendor/rrweb/replay.min.css'),
            'replayer' => $assets.'vendor/rrweb/replay.min.js',
            'controls' => $assets.'js/footfall-player.js',
        ]));
    }

    /** @return array{array, array, array} the project, the site and the recording, or forbidden */
    private function load(): array
    {
        $project = $this->getProject();
        $site = $this->footfallSites->find((int) $project['id'], $this->request->getIntegerParam('site_id')) ?? throw new AccessForbiddenException();
        if ((int) $site['replay'] !== 1 || $this->footfallReplay->serverOff()) {
            throw new AccessForbiddenException();
        }
        $recording = $this->footfallReplay->find((int) $site['id'], $this->request->getIntegerParam('id')) ?? throw new AccessForbiddenException();
        return [$project, $site, $recording];
    }
}
