<div class="ff-manage">
    <?= $this->modal->small('plus', t('Add a site'), 'FootfallSiteController', 'create', $projectRoute) ?>
    <?= $this->url->icon('cog', t('Site settings'), 'FootfallSiteController', 'settings', $siteRoute) ?>
    <?= $this->modal->small('edit', t('Edit site'), 'FootfallSiteController', 'edit', $siteRoute) ?>
    <form method="post" action="<?= $this->url->href('FootfallSiteController', 'toggle', $siteRoute) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="enabled" value="<?= (int) $site['enabled'] === 1 ? 0 : 1 ?>">
        <button class="kd-btn" type="submit"><?= (int) $site['enabled'] === 1 ? t('Pause') : t('Resume') ?></button>
    </form>
    <?= $this->modal->small('trash', t('Remove site'), 'FootfallSiteController', 'confirm', $siteRoute) ?>
</div>
