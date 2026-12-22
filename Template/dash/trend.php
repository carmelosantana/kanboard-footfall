<?php
/** KPI tiles that pick the chart's metric, over the trend chart. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$t = $page['totals'];
$p = $page['previous'];
$metric = $page['state']['metric'];
$cmpLabel = $page['q']->compare === 'yoy' ? t('Year ago') : t('Previous period');
$defs = [
    'visitors' => t('Distinct visitors per UTC day, added up over the range.'),
    'visits' => t('A visit ends after 30 minutes without a hit.'),
    'bounce_rate' => t('Visits with one page view and no event.'),
    'visit_seconds' => t('Average time from first to last hit, for visits that did not bounce.'),
];
$kpis = $kpis ?? [
    ['visitors', t('Visitors'), false, true], ['visits', t('Visits'), false, true], ['views', t('Page views'), false, true],
    ['views_per_visit', t('Views per visit'), false, false], ['bounce_rate', t('Bounce rate'), true, false], ['visit_seconds', t('Visit time'), false, false],
];
$chartLabel = t('Visitors');
?>
<article class="ff-card ff-trend" id="ff-trend">
    <ul class="ff-kpis">
        <?php foreach ($kpis as [$key, $label, $lower, $chartable]): ?>
            <?php
            if ($chartable && $key === $metric) {
                $chartLabel = $label;
            }
            $badge = $p === null ? '' : ($key === 'bounce_rate' ? $d->ptBadge($t[$key], $p[$key], true) : $d->badge(Display::delta($t[$key], $p[$key]), $lower));
            $inner = '<span class="ff-kl">'.$label.'</span><span class="ff-kv">'.$d->metric($key, $t[$key]).'</span><span class="ff-kd">'.$badge
                .($p !== null ? '<small>'.t('from %s', $d->metric($key, $p[$key])).'</small>' : '').'</span>';
            ?>
            <li class="ff-kpi">
                <?= $chartable ? $d->nav(['metric' => $key === 'visitors' ? null : $key], $inner, $key === $metric ? ' aria-current="true"' : '') : '<div>'.$inner.'</div>' ?>
                <?php if (isset($defs[$key])): ?>
                    <button type="button" class="ff-i" aria-label="<?= $d->e(t('How %s is counted', mb_strtolower($label))) ?>" aria-describedby="ff-def-<?= $key ?>">i</button>
                    <span class="ff-pop" role="tooltip" id="ff-def-<?= $key ?>"><?= $d->e($defs[$key]) ?></span>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
    <?= $d->chart($page['series'], $page['prevSeries'], $metric, $chartLabel, $page['q']->unit, $page['notes'], $cmpLabel, $page['q']->now) ?>
    <p class="ff-cardfoot"><?= $d->csvLink() ?></p>
</article>
