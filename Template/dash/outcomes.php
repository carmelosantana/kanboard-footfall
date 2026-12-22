<?php
/** Goals against the previous period, saved funnels, and events with their properties and revenue. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$compare = $page['cmp'] !== null;
$goals = $page['goals'];
$top = max([1, ...array_column($goals, 'rate'), ...array_column($goals, 'prev_rate')]);
?>
<div class="ff-grid ff-g2">
    <?php ob_start() ?>
    <?php if ($goals === []): ?>
        <p class="ff-none"><?= t('No goals yet. A goal is a page (with * as a wildcard) or an event; add one in the site settings.') ?></p>
    <?php else: ?>
        <table class="ff-t">
            <thead><tr><th scope="col"><?= t('Goal') ?></th><th scope="col"><?= t('Conversions') ?></th><th scope="col"><?= t('Rate') ?></th><?php if ($compare): ?><th scope="col"><?= t('Change') ?></th><?php endif ?></tr></thead>
            <tbody>
            <?php foreach ($goals as $g): ?>
                <tr>
                    <th scope="row">
                        <span class="ff-lab"><?= $d->e($g['name']) ?></span>
                        <small><?= $g['kind'] === 'event' ? t('event') : t('page') ?> <code><?= $d->e($g['pattern']) ?></code></small>
                        <span class="ff-bullet" aria-hidden="true"><i style="--w:<?= Display::pct($g['rate'], $top) ?>%"></i><?php if ($compare): ?><b style="left:<?= Display::pct($g['prev_rate'], $top) ?>%"></b><?php endif ?></span>
                    </th>
                    <td><?= $d->int($g['conversions']) ?></td>
                    <td><?= $d->pct($g['rate'], 1) ?></td>
                    <?php if ($compare): ?><td><?= $d->ptBadge($g['rate'], $g['prev_rate']) ?></td><?php endif ?>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <p class="ff-foot"><?= t('Rate is the share of visits that convert.') ?><?= $compare ? ' '.t('The tick marks the earlier period.') : '' ?></p>
    <?php endif ?>
    <?= $d->card('goals', t('Goals'), (string) ob_get_clean()) ?>

    <?php ob_start() ?>
    <?php if ($page['funnels'] === []): ?>
        <p class="ff-none"><?= t('No funnels yet. A funnel is 2 to 5 pages or events in order, within one visit; add one in the site settings.') ?></p>
    <?php endif ?>
    <?php foreach ($page['funnels'] as $funnel): ?>
        <?php $steps = Display::funnel(array_column($funnel['result']['steps'], 'visits')); ?>
        <h4><?= $d->e($funnel['name']) ?></h4>
        <ol class="ff-funnel">
            <?php foreach ($funnel['result']['steps'] as $i => $step): ?>
                <li>
                    <p><span class="ff-lab"><?= $step['kind'] === 'event' ? t('Event') : t('Page') ?> <code><?= $d->e($step['pattern']) ?></code></span><b><?= $d->int($step['visits']) ?></b></p>
                    <div class="ff-fb" style="--w:<?= $steps[$i]['of_first'] ?>%"></div>
                    <small><?= $i === 0 ? t('Visits that started the funnel') : t('%s of the step before · %s left here', $d->pct($steps[$i]['of_prev'], 1), $d->int($steps[$i]['drop'])) ?></small>
                </li>
            <?php endforeach ?>
        </ol>
        <p class="ff-foot"><b><?= $d->pct(Display::pct(end($funnel['result']['steps'])['visits'] ?? 0, max(1, $funnel['result']['visits'])), 1) ?></b> <?= t('of all visits finish. Funnels read the last 30 days of raw hits at most.') ?></p>
    <?php endforeach ?>
    <?= $d->card('funnel', t('Funnels'), (string) ob_get_clean()) ?>

    <?php ob_start() ?>
    <?php if ($page['events'] === []): ?>
        <p class="ff-none"><?= t('No events in this range. Send one with footfall(\'signup\') or a data-footfall-event attribute.') ?></p>
    <?php else: ?>
        <div class="ff-scroll"><table class="ff-t">
            <thead><tr><th scope="col"><?= t('Event') ?></th><th scope="col"><?= t('Count') ?></th><th scope="col" class="ff-x"><?= t('Visitors') ?></th><?php if ($compare): ?><th scope="col"><?= t('Change') ?></th><?php endif ?></tr></thead>
            <tbody>
            <?php foreach ($page['events'] as $event): ?>
                <tr>
                    <th scope="row"><?= $d->nav(['f' => ['event' => $event['name']]], '<span class="ff-lab">'.$d->e($event['name']).'</span>', ' class="ff-row"') ?></th>
                    <td><?= $d->int($event['count']) ?></td>
                    <td class="ff-x"><?= $d->int($event['visitors']) ?></td>
                    <?php if ($compare): ?><td><?= $d->badge(Display::delta($event['count'], $event['prev'])) ?></td><?php endif ?>
                </tr>
                <?php if ($event['props'] !== []): ?>
                    <tr class="ff-sub"><td colspan="<?= $compare ? 4 : 3 ?>">
                        <details>
                            <summary><?= count($event['props']) > 1 ? t('%d properties', count($event['props'])) : t('Property') ?>: <?= $d->e(implode(', ', array_keys($event['props']))) ?></summary>
                            <div class="ff-props">
                                <?php foreach ($event['props'] as $key => $values): ?>
                                    <?php $peak = max([1, ...array_column($values, 1)]); ?>
                                    <div><h4><?= $d->e($key) ?></h4><ol class="ff-mini">
                                        <?php foreach ($values as [$value, $count]): ?>
                                            <li><span class="ff-row"><span class="ff-bar" style="--w:<?= Display::pct($count, $peak) ?>%"></span><span class="ff-lab"><?= $d->e($value) ?></span></span><span class="ff-n"><?= $d->int($count) ?></span></li>
                                        <?php endforeach ?>
                                    </ol></div>
                                <?php endforeach ?>
                            </div>
                        </details>
                    </td></tr>
                <?php endif ?>
            <?php endforeach ?>
            </tbody>
        </table></div>
    <?php endif ?>
    <?php if ($page['revenue'] !== []): ?>
        <p class="ff-foot"><?= t('Revenue') ?>: <b><?= $d->e(implode(' + ', array_map(fn (string $c, float $a): string => $d->money($a, $c), array_keys($page['revenue']), $page['revenue']))) ?></b></p>
    <?php endif ?>
    <?= $d->card('events', t('Events'), (string) ob_get_clean(), 'ff-span') ?>
</div>
