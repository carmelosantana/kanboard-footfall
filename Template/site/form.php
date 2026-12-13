<?php
$params = ['plugin' => 'Footfall', 'project_id' => $project['id']];
$action = 'save';
if ($siteId !== null) {
    $params['site_id'] = $siteId;
    $action = 'update';
}
?>
<div class="footfall-site-form">
    <h2><?= $title ?></h2>
    <?php if ($error !== ''): ?>
        <p role="alert" data-slot="callout" data-tone="warning"><?= $this->text->e($error) ?></p>
    <?php endif ?>
    <form method="post" action="<?= $this->url->href('FootfallSiteController', $action, $params) ?>">
        <?= $this->form->csrf() ?>
        <label for="footfall-site-name"><?= t('Name') ?></label>
        <input type="text" name="name" id="footfall-site-name" required value="<?= $this->text->e(str_replace('&', '&amp;', $values['name'] ?? '')) ?>">
        <label for="footfall-site-domain"><?= t('Domain') ?></label>
        <input type="text" name="domain" id="footfall-site-domain" required value="<?= $this->text->e(str_replace('&', '&amp;', $values['domain'] ?? '')) ?>">
        <?php if ($isAjax): ?>
            <?= $this->modal->submitButtons() ?>
        <?php else: ?>
            <div class="form-actions"><button class="btn btn-blue" type="submit"><?= t('Save') ?></button></div>
        <?php endif ?>
    </form>
</div>
