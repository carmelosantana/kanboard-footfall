<?php
/** An app site: daily users averaged, sessions, screens and events, releases, devices. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$t = $page['totals'];
$p = $page['previous'];
$days = max(1, count($page['q']->dayStarts()));
$daily = (int) round($t['visitors'] / $days);
$delta = Display::delta($daily, $p === null ? null : (int) round($p['visitors'] / $days));
$kpis = [['visitors', t('Users, added up per day'), false, true], ['visits', t('Sessions'), false, true], ['views', t('Screens'), false, true], ['visit_seconds', t('Session time'), false, false]];
?>
<div class="ff-verdict">
    <div class="ff-say">
        <p class="ff-lede"><strong><?= t('%s people', $d->int($daily)) ?></strong> <?= t('use %s on an average day', $d->e($site['name'])) ?><?= $delta['dir'] !== 'none' ? ', <em class="'.Display::tone($delta['dir']).'">'.$d->e(explode(' than', Display::verdictPhrase($delta))[0]).'</em> '.t('than the period before') : '' ?>.</p>
        <p class="ff-lede2"><?= t('They opened %s sessions of %s on average.', $d->int($t['visits']), $d->duration($t['visit_seconds'])) ?></p>
        <p class="ff-note"><b><?= t('Why there is no monthly figure.') ?></b> <?= t('Apps send no identifier that lasts beyond a day, so a person counts once per day they use the app. Monthly active users would need a lasting ID, which Footfall does not keep.') ?></p>
    </div>
</div>
<?= $this->render('Footfall:dash/trend', ['page' => $page, 'kpis' => $kpis]) ?>
<div class="ff-grid ff-g3">
    <?= $d->dimCard('scr', t('In the app'), $page['cards']['scr'], $page['cmp'] !== null, true) ?>
    <?= $d->dimCard('rel', t('Releases'), $page['cards']['rel'], $page['cmp'] !== null, true) ?>
    <?= $d->dimCard('dev', t('Devices and places'), $page['cards']['dev'], $page['cmp'] !== null, true) ?>
</div>
