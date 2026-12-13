<?php if ($canManage): ?>
    <?= $this->render('Footfall:site/form', [
        'project' => $project,
        'title' => t('Add a site'),
        'values' => [],
        'siteId' => null,
        'error' => '',
        'isAjax' => false,
    ]) ?>
<?php else: ?>
    <p><?= t('No analytics sites have been added to this project yet.') ?></p>
<?php endif ?>
