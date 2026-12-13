<?php $params = ['plugin' => 'Footfall', 'project_id' => $project['id'], 'site_id' => $site['id']]; ?>
<div class="footfall-site-form">
    <h2><?= t('Remove site') ?></h2>
    <p><?= t('Remove %s and delete its analytics data?', '<strong>'.$this->text->e($site['name']).'</strong>') ?></p>
    <form method="post" action="<?= $this->url->href('FootfallSiteController', 'remove', $params) ?>">
        <?= $this->form->csrf() ?>
        <?php if ($isAjax): ?>
            <?= $this->modal->submitButtons(['submitLabel' => t('Remove site'), 'color' => 'red']) ?>
        <?php else: ?>
            <button class="btn btn-red" type="submit"><?= t('Remove site') ?></button>
        <?php endif ?>
    </form>
</div>
