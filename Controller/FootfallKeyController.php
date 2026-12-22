<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

/** The signed-in user's own read keys for the Umami-compatible API. */
final class FootfallKeyController extends BaseController
{
    public function index(): void
    {
        $this->render('');
    }

    public function save(): void
    {
        $this->requirePost();
        $userId = $this->userId();
        $token = $this->footfallKeys->create($userId, (string) ($this->request->getRawValue('name') ?? ''), time());
        $this->render($token, $token === '' ? t('Give the key a name. Each person can hold up to %d keys.', 10) : '');
    }

    public function remove(): void
    {
        $this->requirePost();
        if (!$this->footfallKeys->remove($this->userId(), $this->request->getIntegerParam('key_id'))) {
            throw new AccessForbiddenException();
        }
        $this->flash->success(t('Key revoked.'));
        $this->response->redirect($this->helper->url->to('FootfallKeyController', 'index', ['plugin' => 'Footfall']));
    }

    private function render(string $token, string $error = ''): void
    {
        $user = $this->getUser();
        $this->response->html($this->helper->layout->user('Footfall:keys/index', [
            'user' => $user,
            'title' => t('Analytics API keys'),
            'keys' => $this->footfallKeys->forUser((int) $user['id']),
            'token' => $token,
            'error' => $error,
            'apiBase' => $this->helper->url->base().'footfall/api',
        ]));
    }

    private function userId(): int
    {
        return (int) $this->userSession->getId();
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    protected function getUser(): array
    {
        $user = $this->userModel->getById($this->userId());
        return $user ?: throw new AccessForbiddenException();
    }
}
