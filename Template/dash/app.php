<?php
/** An app site: daily users averaged, sessions, screens and events, releases, devices. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$t = $page['totals'];
$p = $page['previous'];
$days = max(1, count($page['q']->dayStarts()));
$daily = (int) round($t['visitors'] / $days);
// Below one a day, an average reads as "0 people": say how many used it in the period instead.
$quiet = $daily < 1;
$people = static fn (int $n): string => $n === 1 ? t('1 person') : t('%s people', $d->int($n));
$delta = Display::delta($daily, $p === null ? null : (int) round($p['visitors'] / $days));
$kpis = [['visitors', e('Users, added up per day'), false, true], ['visits', e('Sessions'), false, true], ['views', e('Screens'), false, true], ['visit_seconds', e('Session time'), false, false]];
?>
<div class="kd-verdict">
    <div class="kd-say">
        <p class="kd-lede"><?php if ($quiet): ?><strong><?= $people((int) $t['visitors']) ?></strong> <?= t('used %s in this period', $d->e($site['name'])) ?><?php else: ?><strong><?= $people($daily) ?></strong> <?= $daily === 1 ? t('uses %s on an average day', $d->e($site['name'])) : t('use %s on an average day', $d->e($site['name'])) ?><?php endif ?><?= !$quiet && $delta['dir'] !== 'none' ? ', <em class="'.Display::tone($delta['dir']).'">'.$d->e(explode(' than', Display::verdictPhrase($delta))[0]).'</em> '.t('than the period before') : '' ?>.</p>
        <p class="kd-lede2"><?= (int) $t['visits'] === 1 ? t('They opened 1 session of %s.', $d->duration($t['visit_seconds'])) : t('They opened %s sessions of %s on average.', $d->int($t['visits']), $d->duration($t['visit_seconds'])) ?></p>
        <p class="kd-note"><b><?= t('Why there is no monthly figure.') ?></b> <?= t('Apps send no identifier that lasts beyond a day, so a person counts once per day they use the app. Monthly active users would need a lasting ID, which Footfall does not keep.') ?></p>
    </div>
</div>
<?= $this->render('Footfall:dash/trend', ['page' => $page, 'kpis' => $kpis]) ?>
<div class="kd-grid kd-g3">
    <?= $d->dimCard('scr', t('In the app'), $page['cards']['scr'], $page['cmp'] !== null, true) ?>
    <?= $d->dimCard('rel', t('Releases'), $page['cards']['rel'], $page['cmp'] !== null, true) ?>
    <?= $d->dimCard('dev', t('Devices and places'), $page['cards']['dev'], $page['cmp'] !== null, true) ?>
</div>
