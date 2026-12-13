<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Model\Limits;

final class FootfallGeoController extends BaseController
{
    public function index(): void
    {
        if ($this->footfallMaintenance->claimPageRun(time())) {
            $this->footfallMaintenance->run(time() + 2);
        }

        $this->response->html($this->helper->layout->config('Footfall:geo/index', [
            'title' => t('Footfall'),
            'geo' => $this->helper->footfall->geoStatus($this->footfallInstaller->state()),
            'csrf' => $this->token->getReusableCSRFToken(),
        ]));
    }

    public function status(): void
    {
        $this->response->json($this->helper->footfall->geoStatus($this->footfallInstaller->state()));
    }

    public function choose(): void
    {
        $this->requireForm();
        $source = $this->request->getRawValue('source');
        if (is_string($source) && in_array($source, Sources::IDS, true)) {
            $this->footfallInstaller->choose($source, install: true);
        }
        $this->redirectToSettings();
    }

    public function start(): void
    {
        $this->requireForm();
        $this->footfallInstaller->start(resume: $this->request->getRawValue('resume') === '1');
        $this->redirectToSettings();
    }

    public function step(): void
    {
        $this->requireForm();
        $this->runTick();
        $this->redirectToSettings();
    }

    public function tick(): void
    {
        if (!$this->request->isPost()
            || !$this->token->validateReusableCSRFToken($this->request->getHeader('X-Csrf-Token'))) {
            throw new AccessForbiddenException();
        }

        $this->response->json($this->helper->footfall->geoStatus($this->runTick()));
    }

    public function check(): void
    {
        $this->requireForm();
        $this->footfallInstaller->checkForUpdate(true);
        $this->redirectToSettings();
    }

    public function rollback(): void
    {
        $this->requireForm();
        $this->footfallInstaller->rollback();
        $this->redirectToSettings();
    }

    public function remove(): void
    {
        $this->requireForm();
        $this->footfallInstaller->remove();
        $this->redirectToSettings();
    }

    private function requireForm(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    private function runTick(): array
    {
        session_write_close();
        return $this->footfallInstaller->tick(time() + Limits::GEO_TICK_SECONDS);
    }

    private function redirectToSettings(): void
    {
        $this->response->redirect($this->helper->url->to('FootfallGeoController', 'index', ['plugin' => 'Footfall']));
    }
}
