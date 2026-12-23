<?php
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$compare = $page['cmp'] !== null;
$chan = $page['cards']['chan'];
$shares = $chan['dim'] === null ? [] : Display::shares($chan['rows']);
?>
<div class="kd-grid kd-g2">
    <?= $d->dimCard('chan', t('Channels'), $chan, $compare, false, true, $shares === [] ? '' : $d->shareBar($shares, 'channel', e('Channels'))) ?>
    <?= $d->dimCard('src', t('Sources'), $page['cards']['src'], $compare) ?>
</div>
