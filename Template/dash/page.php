<?php
/**
 * The analytics page for one site: sites rail, header with range and compare, chapter tabs, filter chips, then
 * the chapter. Used inside a project and by the global analytics page; links come from footfallDash->context().
 */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$s = $page['state'] ?? ['view' => 'brief'];
$q = $page['q'] ?? null;
$views = ['brief' => t('Brief'), 'acquisition' => t('Acquisition'), 'content' => t('Content'), 'audience' => t('Audience'), 'outcomes' => t('Outcomes'), 'experience' => t('Experience')];
[$pill, $pillText] = match ($arrival['state']) {
    'receiving' => ['receiving', t('Receiving')],
    'quiet' => ['quiet', t('No recent hits')],
    'paused' => ['paused', t('Paused')],
    default => ['waiting', t('Waiting for the first hit')],
};
?>
<section class="kd" id="footfall" data-live="<?= $liveUrl ?>">
    <?php if (count($rail) > 1): ?>
        <nav class="kd-sites" id="ff-sites" aria-label="<?= t('Sites') ?>">
            <?php foreach ($rail as $item): ?>
                <a class="kd-site" href="<?= $siteLinks[$item['id']] ?>"<?= $item['id'] === (int) $site['id'] ? ' aria-current="page"' : '' ?>>
                    <span class="kd-sn"><?= $d->e($item['name']) ?></span>
                    <span class="kd-sv"><b><?= $d->int($item['visitors']) ?></b> <?= t('in 24h') ?> <?= $d->badge(Display::delta($item['visitors'], $item['previous'])) ?></span>
                    <?= $d->spark($item['spark']) ?>
                </a>
            <?php endforeach ?>
        </nav>
    <?php endif ?>

    <header class="kd-head">
        <div>
            <h2><?= $d->e($site['name']) ?></h2>
            <p class="kd-sub">
                <span class="kd-state" data-state="<?= $pill ?>"><?= $pillText ?></span>
                <?php if (($site['kind'] ?? 'web') === 'app'): ?>
                    <?= t('App') ?><?php if (empty($shared)): ?> · <code><?= $d->e($site['app_key']) ?></code><?php endif ?>
                <?php else: ?>
                    <?= $d->e($site['domain']) ?>
                <?php endif ?>
                <?php if ($arrival['last_hit_at'] !== null): ?>
                    · <?= t('last hit %s', $this->dt->datetime($arrival['last_hit_at'])) ?> · <?= t('%s hits in 24 hours', $d->int($arrival['hits_24h'])) ?>
                <?php endif ?>
            </p>
        </div>
        <?php if ($hasData): ?>
            <div class="kd-ctl">
                <nav class="kd-seg" id="ff-range" aria-label="<?= t('Date range') ?>">
                    <?php foreach (['24h', '7d', '30d', '90d'] as $range): ?>
                        <?= $d->nav(['range' => $range, 'from' => null, 'to' => null], $range, $q->range === $range ? ' aria-current="true"' : '') ?>
                    <?php endforeach ?>
                </nav>
                <nav class="kd-seg" id="ff-compare" aria-label="<?= t('Compare with') ?>">
                    <?php foreach (['' => t('No compare'), 'prev' => t('Previous'), 'yoy' => t('Year ago')] as $mode => $text): ?>
                        <?= $d->nav(['compare' => $mode === '' ? null : $mode], $text, $q->compare === $mode ? ' aria-current="true"' : '') ?>
                    <?php endforeach ?>
                </nav>
                <form class="ff-custom" method="get" action="<?= $d->e($this->url->dir()) ?>">
                    <?php foreach ($formParams as $name => $value): ?>
                        <input type="hidden" name="<?= $d->e($name) ?>" value="<?= $d->e($value) ?>">
                    <?php endforeach ?>
                    <input type="hidden" name="range" value="custom">
                    <label><span class="kd-vh"><?= t('From') ?></span><input type="date" name="from" value="<?= $d->e(gmdate('Y-m-d', $q->start)) ?>" max="<?= gmdate('Y-m-d') ?>"></label>
                    <label><span class="kd-vh"><?= t('To') ?></span><input type="date" name="to" value="<?= $d->e(gmdate('Y-m-d', $q->end)) ?>" max="<?= gmdate('Y-m-d') ?>"></label>
                    <button class="kd-btn" type="submit"><?= t('Apply') ?></button>
                </form>
            </div>
        <?php endif ?>
    </header>

    <?php if ($hasData && in_array($arrival['state'], ['quiet', 'paused'], true)): ?>
        <div data-slot="callout" data-tone="warning" class="ff-callout">
            <strong><?= $arrival['state'] === 'quiet' ? t('No hits in the last 24 hours') : t('Counting is paused') ?></strong>
            <p><?= $d->e($this->footfall->arrivalHint($site, $arrival)) ?></p>
        </div>
    <?php endif ?>

    <?php if ($canManage): ?>
        <?= $this->render('Footfall:dash/manage', ['site' => $site, 'siteRoute' => $siteRoute, 'projectRoute' => $projectRoute]) ?>
    <?php endif ?>

    <?php if (!$hasData): ?>
        <?= $this->render('Footfall:dash/empty', ['site' => $site, 'arrival' => $arrival, 'shared' => $shared ?? false]) ?>
    <?php else: ?>
        <?php if (!$page['app']): ?>
            <nav class="kd-chapters" id="ff-chapters" aria-label="<?= t('Analytics sections') ?>">
                <?php foreach ($views as $view => $text): ?>
                    <?= $d->nav(['view' => $view === 'brief' ? null : $view], $text, $s['view'] === $view ? ' aria-current="page"' : '') ?>
                <?php endforeach ?>
            </nav>
        <?php endif ?>
        <?php if ($q->filters !== []): ?>
            <div class="kd-filters" id="ff-filters">
                <span class="kd-fl"><?= t('Showing only') ?></span>
                <?php foreach ($q->filters as $dim => $value): ?>
                    <?= $d->nav(['f' => [$dim => null]], $d->e($d->dimNames($dim)[1]).': '.$d->e($d->label($dim, $value === '' ? ($dim === 'source' ? '(direct)' : '') : $value)).'<i aria-hidden="true">×</i><span class="kd-vh"> ('.t('remove filter').')</span>', ' class="kd-chip"') ?>
                <?php endforeach ?>
                <?php if (count($q->filters) > 1): ?>
                    <?= $d->nav(['f' => null], t('Clear all'), ' class="kd-clear"') ?>
                <?php endif ?>
            </div>
        <?php endif ?>
        <section class="ff-view" aria-label="<?= $page['app'] ? t('App overview') : $views[$s['view']] ?>">
            <?= $this->render('Footfall:dash/'.($page['app'] ? 'app' : $s['view']), ['page' => $page, 'site' => $site, 'canManage' => $canManage ?? false, 'siteRoute' => $siteRoute ?? [], 'shared' => $shared ?? false]) ?>
        </section>
        <details class="kd-notes">
            <summary><?= t('How these numbers are counted') ?></summary>
            <dl>
                <dt><?= t('Visitors') ?></dt><dd><?= t('Distinct visitors per UTC day, added up over the range. Footfall keeps no cookie and no identifier that lasts beyond a day, so one person on two days counts twice. Umami counts them once a month, so its number is lower.') ?></dd>
                <dt><?= t('Visits') ?></dt><dd><?= t('A visit ends after 30 minutes without a hit.') ?></dd>
                <dt><?= t('Bounce rate') ?></dt><dd><?= t('Visits with one page view and no event.') ?></dd>
                <dt><?= t('Visit time') ?></dt><dd><?= t('From the first to the last hit of visits that did not bounce.') ?></dd>
            </dl>
            <?php if ($arrival['dropped_7d'] !== []): ?>
                <p><?= t('Turned away in the last 7 days:') ?> <?php foreach ($arrival['dropped_7d'] as $reason => $hits): ?><?= $d->e($this->footfall->dropReasons()[$reason] ?? $reason) ?> <?= $d->int($hits) ?>. <?php endforeach ?><?= t('None of them are in the figures above.') ?></p>
            <?php endif ?>
            <p><?= t('All days and hours are UTC.') ?></p>
        </details>
        <?php if (empty($shared)): ?>
            <details class="kd-notes">
                <summary><?= t('Setup') ?></summary>
                <?= $this->render('Footfall:analytics/setup', ['site' => $site]) ?>
            </details>
        <?php endif ?>
        <?php if ($attribution !== []): ?>
            <p class="kd-foot"><a href="<?= $d->e($attribution['url']) ?>"><?= $d->e($attribution['text']) ?></a></p>
        <?php endif ?>
    <?php endif ?>
</section>
