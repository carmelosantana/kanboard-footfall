<?php
/** The Brief: a verdict, what moved, realtime, the trend, then six questions each answered in a sentence. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$q = $page['q'];
$t = $page['totals'];
$p = $page['previous'];
$T = $page['tables'];
$compare = $page['cmp'] !== null;
$span = match ($q->range) {
    '24h' => t('the last 24 hours'),
    '7d' => t('the last 7 days'),
    '30d' => t('the last 30 days'),
    '90d' => t('the last 90 days'),
    default => t('%s to %s', gmdate('M j', $q->start), gmdate('M j', $q->end)),
};
$before = match (true) {
    $q->compare === 'yoy' => t('the same days last year'),
    $q->compare !== 'prev' => '',
    $q->range === '24h' => t('the 24 hours before'),
    $q->range === '7d' => t('the 7 days before'),
    $q->range === '30d' => t('the 30 days before'),
    $q->range === '90d' => t('the 90 days before'),
    default => t('the period before'),
};
$delta = Display::delta($t['visitors'], $p['visitors'] ?? null);
$phrase = Display::verdictPhrase($delta);
$versus = '';
if ($phrase !== '' && $before !== '') {
    [$lead, $than] = array_pad(explode(' than', $phrase, 2), 2, null);
    $versus = ', <em class="'.Display::tone($delta['dir']).'">'.$d->e($lead).'</em>'.($than === null ? '' : ' '.t('than')).' '.$d->e($before);
}
$goal = $page['goals'][0] ?? null;
$channels = Display::shares($T['channel']);
$ai = null;
foreach ($channels as $row) {
    if ($row['label'] === 'AI assistants') {
        $ai = $row;
    }
}
$device = Display::shares($T['device'])[0] ?? null;
$place = $T['country'][0] ?? null;
$better = count(array_filter($page['goals'], static fn (array $g): bool => $g['rate'] > ($g['prev_rate'] ?? $g['rate'])));
$vitals = [];
foreach ($page['vitals'] as $metric => $v) {
    $vitals[$metric] = Display::rateVital((float) $v['p75'], $v['thresholds'][0], $v['thresholds'][1]);
}
$busy = Display::busiest($page['dayHour']['cells']);
$days = [t('Sunday'), t('Monday'), t('Tuesday'), t('Wednesday'), t('Thursday'), t('Friday'), t('Saturday')];
$none = t('Nothing recorded for this range and filter.');
$dig = static function (string $id, string $question, string $answer, string $body, string $view, string $more) use ($d): string {
    return '<article class="kd-card kd-dig" id="ff-d-'.$id.'"><h3 class="kd-q">'.$question.'</h3><p class="kd-a">'.$answer.'</p>'.$body
        .$d->nav(['view' => $view], $more.'<i aria-hidden="true"> →</i>', ' class="kd-more"').'</article>';
};
?>
<div class="kd-verdict">
    <div class="kd-say">
        <p class="kd-lede"><strong><?= t('%s visitors', $d->int($t['visitors'])) ?></strong> <?= t('in') ?> <?= $d->e($span) ?><?= $versus ?>.<?= $q->unit === 'hour' && $q->range === '24h' ? ' '.t('The current hour is still filling.') : '' ?></p>
        <?php if ($goal !== null): ?>
            <p class="kd-lede2"><?= t('Top goal') ?>, <b><?= $d->e($goal['name']) ?></b>: <?= t('%s conversions, %s of visits', $d->int($goal['conversions']), $d->pct($goal['rate'], 1)) ?><?= $compare ? ', '.($goal['rate'] >= $goal['prev_rate'] ? t('up from %s', $d->pct($goal['prev_rate'], 1)) : t('down from %s', $d->pct($goal['prev_rate'], 1))).' '.t('the period before') : '' ?>.</p>
        <?php endif ?>
        <?php if ($page['movers'] !== []): ?>
            <div class="kd-why">
                <span class="kd-fl"><?= t('What moved, against %s', $d->e($before)) ?></span>
                <ul>
                    <?php foreach ($page['movers'] as $m): ?>
                        <li><?= $d->nav(['f' => [$m['dim'] => $m['label']]], '<span class="kd-d '.Display::tone($m['delta']['dir']).'">'.($m['abs'] > 0 ? '+' : '−').$d->int(abs($m['abs'])).'</span><span class="kd-lab">'.$d->e($d->label($m['dim'], $m['label'])).'</span><small>'.$d->e($d->dimNames($m['dim'])[1]).'</small>', ' class="kd-mover"') ?></li>
                    <?php endforeach ?>
                </ul>
            </div>
        <?php endif ?>
    </div>
    <?= $this->render('Footfall:dash/now', ['live' => $page['live']]) ?>
</div>

<?= $this->render('Footfall:dash/trend', ['page' => $page]) ?>

<div class="kd-grid kd-g3">
    <?php
    $keys = '<ul class="kd-keys">';
    foreach (array_slice($channels, 0, 8) as $i => $row) {
        $keys .= '<li><i class="kd-sw" style="--c:'.$d->color($i).'"></i><span class="kd-lab">'.$d->e($row['label']).'</span><b>'.round($row['share']).'%</b></li>';
    }
    $keys .= '</ul>';
    echo $dig('acq', t('Where do they come from?'),
        $channels === [] ? $none : '<b>'.$d->e($channels[0]['label']).'</b> '.t('brings %d%% of visitors', round($channels[0]['share'])).($ai !== null && $ai !== $channels[0] ? '; '.t('AI assistants send %d%%', round($ai['share'])) : '').'.',
        $channels === [] ? '' : $d->shareBar($channels, 'channel', e('Channels')).$keys, 'acquisition', t('Channels, referrers, campaigns'));

    $top = $T['path'][0] ?? null;
    $exit = $T['exit'][0] ?? null;
    echo $dig('con', t('What do they read?'),
        $top === null ? $none : '<b>'.$d->e($top['label']).'</b> '.t('is read most').($exit !== null ? '; '.t('visits most often end on').' <b>'.$d->e($exit['label']).'</b>' : '').'.',
        $d->mini('path', $T['path']), 'content', t('Pages, entries, exits'));

    echo $dig('aud', t('Who are they?'),
        $device === null || $place === null ? $none : '<b>'.round($device['share']).'%</b> '.t('browse on a %s; most are in', $d->e(mb_strtolower($d->label('device', $device['label'])))).' <b>'.$d->e($d->label('country', $place['label'])).'</b>.',
        $d->mini('country', $T['country']), 'audience', t('Places, devices, hours'));

    $goalList = '<ul class="ff-goals">';
    foreach ($page['goals'] as $g) {
        $goalList .= '<li><span class="kd-lab">'.$d->e($g['name']).'</span><b>'.$d->pct($g['rate'], 1).'</b>'.($compare ? $d->ptBadge($g['rate'], $g['prev_rate']) : '').'</li>';
    }
    $goalList .= '</ul>';
    $money = [];
    foreach ($page['revenue'] as $currency => $amount) {
        $money[] = $d->money($amount, $currency);
    }
    echo $dig('out', t('Did it work?'),
        $page['goals'] === [] ? t('No goals yet. Add one in the site settings.') : ($compare ? '<b>'.t('%d of %d', $better, count($page['goals'])).'</b> '.t('goals convert better than before.') : '<b>'.count($page['goals']).'</b> '.t('goals are tracked.')),
        $goalList.($money !== [] ? '<p class="kd-foot">'.t('Revenue').': <b>'.$d->e(implode(' + ', $money)).'</b></p>' : ''), 'outcomes', t('Goals, funnels, events'));

    $chips = '<ul class="ff-chips">';
    foreach ($vitals as $metric => $rating) {
        $chips .= '<li>'.$d->rate($rating, strtoupper($metric).' '.$d->vital($metric, (float) $page['vitals'][$metric]['p75'])).'</li>';
    }
    $chips .= '</ul>';
    echo $dig('exp', t('How does it feel?'),
        $vitals === [] ? t('No web vitals yet. They arrive with the next version of the tag.') : '<b>'.t('%d of %d', count(array_filter($vitals, static fn (string $r): bool => $r === 'good')), count($vitals)).'</b> '.($page['q']->filters === [] ? t('web vitals pass.') : t('web vitals pass for all visitors.')),
        $vitals === [] ? '' : $chips, 'experience', t('Vitals, heatmap, replays'));

    echo $dig('when', t('When do they come?'),
        $busy === null ? $none : t('Busiest on').' <b>'.$days[$busy['day']].'</b> '.t('around').' <b>'.str_pad((string) $busy['hour'], 2, '0', STR_PAD_LEFT).':00</b> UTC.',
        $d->dayHour($page['dayHour']), 'audience', t('The week, hour by hour'));
    ?>
</div>
