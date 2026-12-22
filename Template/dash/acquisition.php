<?php
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$compare = $page['cmp'] !== null;
$chan = $page['cards']['chan'];
$shares = $chan['dim'] === null ? [] : Display::shares($chan['rows']);
?>
<div class="ff-grid ff-g2">
    <?= $d->dimCard('chan', t('Channels'), $chan, $compare, false, true, $shares === [] ? '' : $d->shareBar(array_slice($shares, 0, 8), 'channel', t('Channels'))) ?>
    <?= $d->dimCard('src', t('Sources'), $page['cards']['src'], $compare) ?>
</div>
