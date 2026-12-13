<?php if ($this->user->hasProjectAccess('FootfallController', 'show', $project['id'])): ?>
    <li><?= $this->url->icon('line-chart', t('Analytics'), 'FootfallController', 'show', [
        'plugin' => 'Footfall',
        'project_id' => $project['id'],
    ]) ?></li>
<?php endif ?>
