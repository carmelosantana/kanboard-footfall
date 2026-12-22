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
        <input type="text" name="name" id="footfall-site-name" required value="<?= $this->footfall->text($values['name'] ?? '') ?>">
        <?php $app = ($values['kind'] ?? 'web') === 'app'; ?>
        <?php if ($siteId === null): ?>
            <fieldset class="footfall-kind">
                <legend><?= t('What to count') ?></legend>
                <label><input type="radio" name="kind" value="web"<?= $app ? '' : ' checked' ?>> <?= t('A website') ?></label>
                <label><input type="radio" name="kind" value="app"<?= $app ? ' checked' : '' ?>> <?= t('An app (iOS, Android, desktop)') ?></label>
            </fieldset>
        <?php endif ?>
        <?php if ($siteId === null || !$app): ?>
            <label for="footfall-site-domain"><?= t('Domain') ?></label>
            <input type="text" name="domain" id="footfall-site-domain" value="<?= $this->footfall->text($values['domain'] ?? '') ?>" placeholder="example.com">
            <?php if ($siteId === null): ?><p class="form-help"><?= t('Not needed for an app.') ?></p><?php endif ?>
        <?php endif ?>
        <?php if ($isAjax): ?>
            <?= $this->modal->submitButtons() ?>
        <?php else: ?>
            <div class="form-actions"><button class="btn btn-blue" type="submit"><?= t('Save') ?></button></div>
        <?php endif ?>
    </form>
</div>
