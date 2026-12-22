<?php
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$compare = $page['cmp'] !== null;
$busy = Display::busiest($page['dayHour']['cells']);
$days = [t('Sunday'), t('Monday'), t('Tuesday'), t('Wednesday'), t('Thursday'), t('Friday'), t('Saturday')];
?>
<div class="ff-grid ff-g2">
    <?= $d->dimCard('geo', t('Location'), $page['cards']['geo'], $compare) ?>
    <?= $d->dimCard('tech', t('Technology'), $page['cards']['tech'], $compare) ?>
    <?= $d->card('when', t('When they visit'), '<p class="ff-a">'.($busy === null ? t('Nothing recorded for this range and filter.')
        : t('Busiest on').' <b>'.$days[$busy['day']].'</b> '.t('around').' <b>'.str_pad((string) $busy['hour'], 2, '0', STR_PAD_LEFT).':00</b> UTC.').'</p>'
        .$d->dayHour($page['dayHour']), 'ff-span') ?>
</div>
