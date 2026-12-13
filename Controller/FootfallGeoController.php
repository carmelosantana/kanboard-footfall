<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Model\Limits;
use Throwable;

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
        if (is_string($source) && in_array($source, Sources::IDS, true)
            && !$this->footfallInstaller->choose($source, install: true)) {
            $this->flash->failure(t("The country source could not be saved. Check that Kanboard's data folder is writable."));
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
        $installer = $this->footfallInstaller;
        $failure = t('Could not check for a country database update. Try again later.');
        try {
            $before = $installer->state();
            $now = ($this->container['footfallClock'] ?? time(...))();
            $geo = $installer->checkForUpdate(true);
            if ($before['status'] === 'running') {
                $this->flashBusy();
            } elseif ($geo['status'] === 'running') {
                $this->flash->success(t('A newer database is being installed.'));
            } elseif ($geo === $before && $this->installerIsBusy()) {
                $this->flashBusy();
            } elseif (!$geo['has_live'] || $geo['checked_at'] < $now || $this->footfallMaintenance->countryCheckInBackoff()) {
                $this->flash->failure($failure);
            } else {
                $this->flash->success(t('Country database is up to date.'));
            }
        } catch (Throwable) {
            $this->flash->failure($failure);
        }
        $this->redirectToSettings();
    }

    public function rollback(): void
    {
        $this->requireForm();
        try {
            $rolledBack = $this->footfallInstaller->rollback();
        } catch (Throwable) {
            $rolledBack = false;
        }
        if ($rolledBack) {
            $this->flash->success(t('Rolled back to the previous database.'));
        } else {
            $this->flash->failure(t('Roll back is not available.'));
        }
        $this->redirectToSettings();
    }

    public function remove(): void
    {
        $this->requireForm();
        try {
            $this->footfallInstaller->remove();
            $geo = $this->footfallInstaller->state();
            if ($geo['selected'] === 'off' && $geo['active'] === 'off' && !$geo['has_live'] && !$geo['has_prev']) {
                $this->flash->success(t('Country database removed.'));
            } else {
                $this->flashBusy();
            }
        } catch (Throwable) {
            $this->flash->failure(t('Could not remove the country database.'));
        }
        $this->redirectToSettings();
    }

    private function flashBusy(): void
    {
        $this->flash->failure(t('Another country database task is running. Try again in a moment.'));
    }

    private function installerIsBusy(): bool
    {
        // A skipped check and a successful check in the same second can return identical state.
        $path = $this->footfallGeoPaths->lock();
        if (is_link($path) || ($lock = @fopen($path, 'r')) === false) {
            return false;
        }
        try {
            return !flock($lock, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock;
        } finally {
            fclose($lock);
        }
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
