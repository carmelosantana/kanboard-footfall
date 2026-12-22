<?php
/** No data yet: a diagnosis from the drop counters, then the tag to install. */
$d = $this->footfallDash;
$dropped = $arrival['dropped_7d'];
$total = array_sum($dropped);
$reasons = $this->footfall->dropReasons();
$hint = $this->footfall->arrivalHint($site, $arrival);
?>
<section class="ff-view" aria-label="<?= t('Setup') ?>">
    <div class="ff-verdict"><div class="ff-say">
        <p class="ff-lede"><strong><?= t('No visits recorded yet') ?></strong> <?= t('for %s.', $d->e(($site['kind'] ?? 'web') === 'app' ? $site['name'] : $site['domain'])) ?></p>
        <p class="ff-lede2"><?= $total > 0 ? t('Footfall did hear from the site: %s hits arrived in the last 7 days and were turned away.', $d->int($total)) : t('Footfall has not heard from the site at all.') ?></p>
    </div></div>
    <div class="ff-grid ff-g2">
        <article class="ff-card ff-diag" id="ff-diag">
            <h3 class="ff-q"><?= t('Most likely cause') ?></h3>
            <p><?= $d->e($hint !== '' ? $hint : t('Hits are arriving. The first figures show up with the next page load.')) ?></p>
            <?php if ($total > 0): ?>
                <table class="ff-t">
                    <caption><?= t('Turned away in the last 7 days') ?></caption>
                    <thead><tr><th scope="col"><?= t('Reason') ?></th><th scope="col"><?= t('Hits') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($dropped as $reason => $hits): ?>
                        <tr><th scope="row"><?= $d->e($reasons[$reason] ?? $reason) ?></th><td><?= $d->int($hits) ?></td></tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            <?php endif ?>
        </article>
        <?php if (empty($shared)): ?>
        <article class="ff-card" id="ff-install">
            <h3 class="ff-q"><?= ($site['kind'] ?? 'web') === 'app' ? t('Connect the app') : t('Install the tag') ?></h3>
            <?= $this->render('Footfall:analytics/setup', ['site' => $site]) ?>
        </article>
        <?php endif ?>
    </div>
</section>
