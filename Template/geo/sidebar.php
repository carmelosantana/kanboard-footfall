<li <?= $this->app->checkMenuSelection('FootfallGeoController', 'index', 'Footfall') ?>>
    <?= $this->url->link(t('Footfall'), 'FootfallGeoController', 'index', ['plugin' => 'Footfall']) ?>
</li>
