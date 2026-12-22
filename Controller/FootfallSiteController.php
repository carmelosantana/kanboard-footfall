<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Footfall\Model\Goals;
use Kanboard\Plugin\Footfall\Model\Sites;

final class FootfallSiteController extends BaseController
{
    public function create(): void
    {
        $project = $this->getProject();
        $this->form($project, [], null);
    }

    public function save(): void
    {
        $project = $this->getProject();
        $this->requirePost();
        $values = $this->siteValues();
        $kind = $this->request->getRawValue('kind') === 'app' ? 'app' : 'web';
        $values['kind'] = $kind;
        $id = $this->footfallSites->create((int) $project['id'], $values['name'], $values['domain'], time(), $kind);
        if ($id === 0) {
            $error = $this->footfallSites->refusal((int) $project['id'], $values['name'], $values['domain'], null, $kind);
            $this->form($project, $values, null, $error ?: t('Could not add the site. Try again.'));
            return;
        }
        $this->flash->success(t('Site added.'));
        $this->redirectToAnalytics($project, $id);
    }

    public function edit(): void
    {
        $project = $this->getProject();
        $site = $this->getSite((int) $project['id']);
        $this->form($project, $site, (int) $site['id']);
    }

    public function update(): void
    {
        $project = $this->getProject();
        $this->requirePost();
        $site = $this->getSite((int) $project['id']);
        $id = (int) $site['id'];
        $values = $this->siteValues();
        if (!$this->footfallSites->update((int) $project['id'], $id, $values['name'], $values['domain'])) {
            $error = $this->footfallSites->refusal((int) $project['id'], $values['name'], $values['domain'], $id);
            $this->form($project, $values, $id, $error ?: t('Could not update the site. Try again.'));
            return;
        }
        $this->flash->success(t('Site updated.'));
        $this->redirectToAnalytics($project, $id);
    }

    public function toggle(): void
    {
        $project = $this->getProject();
        $this->requirePost();
        $projectId = (int) $project['id'];
        $site = $this->getSite($projectId);
        $id = (int) $site['id'];
        $enabled = $this->request->getRawValue('enabled') ?? ((int) $site['enabled'] === 1 ? '0' : '1');
        if (!in_array($enabled, ['0', '1'], true) || !$this->footfallSites->setEnabled($projectId, $id, $enabled === '1')) {
            throw new AccessForbiddenException();
        }
        $this->flash->success($enabled === '1' ? t('Site resumed.') : t('Site paused.'));
        $this->redirectToAnalytics($project, $id);
    }

    public function confirm(): void
    {
        $project = $this->getProject();
        $site = $this->getSite((int) $project['id']);
        $this->response->html($this->helper->layout->project('Footfall:site/remove', [
            'project' => $project,
            'site' => $site,
            'title' => t('Remove site'),
            'isAjax' => $this->request->isAjax(),
        ]));
    }

    public function remove(): void
    {
        $project = $this->getProject();
        $this->requirePost();
        $projectId = (int) $project['id'];
        $site = $this->getSite($projectId);
        if (!$this->footfallSites->remove($projectId, (int) $site['id'])) {
            throw new AccessForbiddenException();
        }
        $this->flash->success(t('Site removed.'));
        $this->redirectToAnalytics($project);
    }

    /** Switches, exclusions, goals, funnels, chart notes, the share link and the app key for one site. */
    public function settings(array $revealed = []): void
    {
        $project = $this->getProject();
        $site = $this->getSite((int) $project['id']);
        $siteId = (int) $site['id'];
        $today = (int) gmdate('Ymd');
        $this->response->html($this->helper->layout->project('Footfall:site/settings', [
            'project' => $project,
            'site' => $site,
            'title' => t('Site settings'),
            'route' => ['plugin' => 'Footfall', 'project_id' => (int) $project['id'], 'site_id' => $siteId],
            'goals' => $this->footfallGoals->forSite($siteId),
            'funnels' => $this->footfallGoals->funnels($siteId),
            'notes' => $this->footfallGoals->notes($siteId, (int) gmdate('Ymd', time() - 400 * 86400), $today),
            'revealed' => $revealed,
            'apiUrl' => $this->helper->url->base().'footfall/api',
        ]));
    }

    public function options(): void
    {
        $this->change(function (int $projectId, array $site): bool {
            $values = ['replay_sample' => $this->request->getRawValue('replay_sample') ?? 100, 'exclude' => $this->text('exclude')];
            foreach (Sites::OPTIONS as $option) {
                $values[$option] = $this->request->getRawValue($option) === '1';
            }
            return $this->footfallSites->updateOptions($projectId, (int) $site['id'], $values);
        }, t('Settings saved.'));
    }

    public function goal(): void
    {
        $this->change(fn (int $projectId, array $site): bool => $this->footfallGoals->create(
            (int) $site['id'], $this->text('name'), $this->text('kind'), $this->text('pattern')
        ) > 0, t('Goal added.'), t('A goal needs a name and a path starting with / (use * as a wildcard) or an event name.'));
    }

    public function goalRemove(): void
    {
        $this->change(fn (int $projectId, array $site): bool => $this->footfallGoals->remove((int) $site['id'], $this->id('goal_id')), t('Goal removed.'));
    }

    public function funnel(): void
    {
        $this->change(fn (int $projectId, array $site): bool => $this->footfallGoals->createFunnel(
            (int) $site['id'], $this->text('name'), Goals::parseSteps($this->text('steps'))
        ) > 0, t('Funnel added.'), t('A funnel needs a name and 2 to 5 steps, one per line.'));
    }

    public function funnelRemove(): void
    {
        $this->change(fn (int $projectId, array $site): bool => $this->footfallGoals->removeFunnel((int) $site['id'], $this->id('funnel_id')), t('Funnel removed.'));
    }

    public function note(): void
    {
        $this->change(fn (int $projectId, array $site): bool => $this->footfallGoals->addNote(
            (int) $site['id'], $this->text('day'), $this->text('text'), (int) $this->userSession->getId()
        ) > 0, t('Note added.'), t('A note needs a day and up to 190 characters of text.'));
    }

    public function noteRemove(): void
    {
        $this->change(fn (int $projectId, array $site): bool => $this->footfallGoals->removeNote((int) $site['id'], $this->id('note_id')), t('Note removed.'));
    }

    /** Turns the share link on (a new token, shown once) or off. */
    public function share(): void
    {
        $project = $this->getProject();
        $this->requirePost();
        $site = $this->getSite((int) $project['id']);
        $on = $this->request->getRawValue('on') === '1';
        $token = $this->footfallSites->setShare((int) $project['id'], (int) $site['id'], $on);
        if ($on && $token !== '') {
            $this->settings(['share' => $token]);
            return;
        }
        $this->flash->success(t('Share link turned off.'));
        $this->redirectToSettings($project, (int) $site['id']);
    }

    /** A new key for an app site, shown once. The old key stops working at once. */
    public function appKey(): void
    {
        $project = $this->getProject();
        $this->requirePost();
        $site = $this->getSite((int) $project['id']);
        $key = $this->footfallSites->rotateAppKey((int) $project['id'], (int) $site['id']);
        if ($key === '') {
            throw new AccessForbiddenException();
        }
        $this->settings(['app_key' => $key]);
    }

    /** @param callable(int, array): bool $apply */
    private function change(callable $apply, string $done, string $refused = ''): void
    {
        $project = $this->getProject();
        $this->requirePost();
        $site = $this->getSite((int) $project['id']);
        if ($apply((int) $project['id'], $site)) {
            $this->flash->success($done);
        } else {
            $this->flash->failure($refused !== '' ? $refused : t('Nothing changed.'));
        }
        $this->redirectToSettings($project, (int) $site['id']);
    }

    private function text(string $name): string
    {
        $value = $this->request->getRawValue($name);
        return is_string($value) ? $value : '';
    }

    private function id(string $name): int
    {
        $value = $this->text($name);
        if (!ctype_digit($value)) {
            throw new AccessForbiddenException();
        }
        return (int) $value;
    }

    private function redirectToSettings(array $project, int $siteId): void
    {
        $this->response->redirect($this->helper->url->to('FootfallSiteController', 'settings', [
            'plugin' => 'Footfall', 'project_id' => $project['id'], 'site_id' => $siteId,
        ]));
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    private function getSite(int $projectId): array
    {
        $id = $this->request->getStringParam('site_id');
        if ((is_string($id) || is_int($id)) && ctype_digit((string) $id)) {
            $site = $this->footfallSites->find($projectId, (int) $id);
            if ($site !== null) {
                return $site;
            }
        }
        throw new AccessForbiddenException();
    }

    private function siteValues(): array
    {
        $name = $this->request->getRawValue('name');
        $domain = $this->request->getRawValue('domain');
        return [
            'name' => is_string($name) ? $name : '',
            'domain' => is_string($domain) ? $domain : '',
        ];
    }

    private function form(array $project, array $values, ?int $siteId, string $error = ''): void
    {
        $this->response->html($this->helper->layout->project('Footfall:site/form', [
            'project' => $project,
            'title' => $siteId === null ? t('Add a site') : t('Edit site'),
            'values' => $values,
            'siteId' => $siteId,
            'error' => $error,
            'isAjax' => $this->request->isAjax(),
        ]));
    }

    private function redirectToAnalytics(array $project, ?int $siteId = null): void
    {
        $params = ['plugin' => 'Footfall', 'project_id' => $project['id']];
        if ($siteId !== null) {
            $params['site_id'] = $siteId;
        }
        $this->response->redirect($this->helper->url->to('FootfallController', 'show', $params));
    }
}
