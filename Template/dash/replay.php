<?php $d = $this->footfallDash; ?>
<?= $d->card('replay', t('Session replays'), '<p class="ff-none">'.((int) ($site['replay'] ?? 0) === 1
    ? t('No replays yet. A visit is recorded only after the site calls footfall.replay.start() with the visitor\'s consent.')
    : t('Session replay is off for this site. It records only visitors who consent, and only managers can watch.')).'</p>') ?>
