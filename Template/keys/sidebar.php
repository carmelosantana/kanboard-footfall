<?php if ((int) $user['id'] === (int) $this->user->getId()): ?>
<li <?= $this->app->checkMenuSelection('FootfallKeyController', 'index', 'Footfall') ?>>
    <?= $this->url->link(t('Analytics API keys'), 'FootfallKeyController', 'index', ['plugin' => 'Footfall']) ?>
</li>
<?php endif ?>
