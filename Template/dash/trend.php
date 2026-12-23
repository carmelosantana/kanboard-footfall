<?php
/** KPI tiles that pick the chart's metric, over the trend chart. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$t = $page['totals'];
$p = $page['previous'];
$metric = $page['state']['metric'];
$cmpLabel = $page['q']->compare === 'yoy' ? e('Year ago') : e('Previous period');
// Plain text, escaped where it is printed: Harbor's chart escapes the name it is given.
$defs = [
    'visitors' => e('Distinct visitors per UTC day, added up over the range.'),
    'visits' => e('A visit ends after 30 minutes without a hit.'),
    'bounce_rate' => e('Visits with one page view and no event.'),
    'visit_seconds' => e('Average time from first to last hit, for visits that did not bounce.'),
];
$kpis = $kpis ?? [
    ['visitors', e('Visitors'), false, true], ['visits', e('Visits'), false, true], ['views', e('Page views'), false, true],
    ['views_per_visit', e('Views per visit'), false, false], ['bounce_rate', e('Bounce rate'), true, false], ['visit_seconds', e('Visit time'), false, false],
];
$chartLabel = e('Visitors');
?>
<article class="kd-card kd-flush ff-trend" id="ff-trend">
    <ul class="kd-kpis">
        <?php foreach ($kpis as [$key, $label, $lower, $chartable]): ?>
            <?php
            if ($chartable && $key === $metric) {
                $chartLabel = $label;
            }
            $badge = $p === null ? '' : ($key === 'bounce_rate' ? $d->ptBadge($t[$key], $p[$key], true) : $d->badge(Display::delta($t[$key], $p[$key]), $lower));
            $inner = '<span class="kd-kl">'.$d->e($label).'</span><span class="kd-kv">'.$d->metric($key, $t[$key]).'</span><span class="kd-kd">'.$badge
                .($p !== null ? '<small>'.t('from %s', $d->metric($key, $p[$key])).'</small>' : '').'</span>';
            ?>
            <li class="kd-kpi">
                <?= $chartable ? $d->nav(['metric' => $key === 'visitors' ? null : $key], $inner, $key === $metric ? ' aria-current="true"' : '') : '<div>'.$inner.'</div>' ?>
                <?php if (isset($defs[$key])): ?>
                    <button type="button" class="kd-i" aria-label="<?= $d->e(e('How %s is counted', mb_strtolower($label))) ?>" aria-describedby="ff-def-<?= $key ?>">i</button>
                    <span class="kd-pop" role="tooltip" id="ff-def-<?= $key ?>"><?= $d->e($defs[$key]) ?></span>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
    <?= $d->chart($page['series'], $page['prevSeries'], $metric, $chartLabel, $page['q']->unit, $page['notes'], $cmpLabel, $page['q']->now) ?>
    <p class="ff-cardfoot"><?= $d->csvLink() ?></p>
</article>
