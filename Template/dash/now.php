<?php
/** Realtime: active visitors, views per minute over 30 minutes and the latest hits. footfall-dash.js polls it. */
$d = $this->footfallDash;
$peak = max(1, ...$live['per_minute']);
?>
<aside class="ff-card ff-now" id="ff-now" aria-label="<?= t('Realtime') ?>">
    <header class="ff-ch">
        <h3><i class="ff-pulse" aria-hidden="true"></i><b data-live="active"><?= $d->int($live['active']) ?></b> <?= t('on the site now') ?></h3>
        <button type="button" class="ff-btn" data-act="live" aria-pressed="false" data-pause="<?= t('Pause') ?>" data-resume="<?= t('Resume') ?>"><?= t('Pause') ?></button>
    </header>
    <div class="ff-mins" role="img" aria-label="<?= $d->e(t('Page views per minute over the last 30 minutes, peak %d', max($live['per_minute']))) ?>" data-live="mins">
        <?php foreach ($live['per_minute'] as $v): ?><i style="--h:<?= round(100 * $v / $peak) ?>%"></i><?php endforeach ?>
    </div>
    <p class="ff-ends" aria-hidden="true"><span><?= t('30 min ago') ?></span><span><?= t('now') ?></span></p>
    <ul class="ff-feed" data-live="feed">
        <?php foreach (array_slice($live['recent'], 0, 6) as $hit): ?>
            <li>
                <span class="ff-k<?= $hit['kind'] === 'event' ? ' ev' : '' ?>"><?= $hit['kind'] === 'event' ? $d->e($hit['name']) : t('view') ?></span>
                <span class="ff-lab"><?= $d->e($hit['path']) ?></span>
                <small><?= $d->e($d->label('country', $hit['country'])) ?> · <?= $d->e($hit['device']) ?> · <?= t('%s ago', $d->duration($hit['ago'])) ?></small>
            </li>
        <?php endforeach ?>
    </ul>
</aside>
