<?php $d = $this->footfallDash; ?>
<?= $d->card('heat', t('Heatmap'), '<p class="ff-none">'.((int) ($site['heatmaps'] ?? 0) === 1
    ? t('No clicks recorded yet. Heatmaps fill in as visitors click.')
    : t('Heatmaps are off for this site. Turn them on in the site settings: the tag then counts clicks per element and scroll depth, with no recording.')).'</p>') ?>
