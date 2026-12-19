<?php
use Kanboard\Plugin\Footfall\Model\Stats;

$projectRoute = ['plugin' => 'Footfall', 'project_id' => $project['id']];
?>
<section class="footfall">
    <?php if ($site === null): ?>
        <?= $this->render('Footfall:analytics/empty', compact('project', 'canManage')) ?>
    <?php else: ?>
        <?php
        $siteRoute = $projectRoute + ['site_id' => $site['id']];
        [$statusState, $statusLabel, $arrivalTitle] = match ($arrival['state']) {
            'receiving' => ['running', t('Receiving'), ''],
            'quiet' => ['degraded', t('No recent hits'), t('No hits in the last 24 hours')],
            'paused' => ['paused', t('Paused'), t('Counting is paused')],
            'waiting' => ['waiting', t('No data yet'), t('Waiting for the first view from %s', $site['domain'])],
        };
        ?>
        <div class="footfall-header">
            <div>
                <h2><?= $this->footfall->text($site['name']) ?></h2>
                <span data-slot="status" data-state="<?= $statusState ?>">
                    <span><?= $statusLabel ?></span>
                </span>
            </div>
            <form method="get" action="<?= $this->text->e($this->url->dir()) ?>">
                <input type="hidden" name="controller" value="FootfallController">
                <input type="hidden" name="action" value="show">
                <input type="hidden" name="plugin" value="Footfall">
                <input type="hidden" name="project_id" value="<?= (int) $project['id'] ?>">
                <input type="hidden" name="range" value="<?= $range ?>">
                <label class="footfall-visually-hidden" for="footfall-site-picker"><?= t('Site') ?></label>
                <select id="footfall-site-picker" name="site_id">
                    <?php foreach ($sites as $option): ?>
                        <option value="<?= (int) $option['id'] ?>"<?= $option['id'] === $site['id'] ? ' selected' : '' ?>><?= $this->footfall->text($option['name']) ?> · <?= $this->footfall->text($option['domain']) ?></option>
                    <?php endforeach ?>
                </select>
                <button class="btn" type="submit"><?= t('Show') ?></button>
            </form>
            <div data-slot="segmented" role="group" aria-label="<?= $this->text->e(t('Date range')) ?>">
                <?php foreach (Stats::RANGES as $option): ?>
                    <a href="<?= $this->url->href('FootfallController', 'show', $siteRoute + ['range' => $option]) ?>"<?= $option === $range ? ' aria-current="page"' : '' ?>><?= $option ?></a>
                <?php endforeach ?>
            </div>
        </div>

        <?php if ($canManage): ?>
            <div class="footfall-actions">
                <?= $this->modal->small('plus', t('Add a site'), 'FootfallSiteController', 'create', $projectRoute) ?>
                <?= $this->modal->small('edit', t('Edit site'), 'FootfallSiteController', 'edit', $siteRoute) ?>
                <form method="post" action="<?= $this->url->href('FootfallSiteController', 'toggle', $siteRoute) ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="enabled" value="<?= (int) $site['enabled'] === 1 ? 0 : 1 ?>">
                    <button class="btn" type="submit"><?= (int) $site['enabled'] === 1 ? t('Pause') : t('Resume') ?></button>
                </form>
                <?= $this->modal->small('trash', t('Remove site'), 'FootfallSiteController', 'confirm', $siteRoute) ?>
            </div>
        <?php endif ?>

        <?php if ($arrivalTitle !== ''): ?>
            <div data-slot="callout" data-tone="<?= $arrival['state'] === 'quiet' ? 'warning' : 'info' ?>">
                <strong><?= $this->footfall->text($arrivalTitle) ?></strong>
                <p><?= $this->footfall->text($this->footfall->arrivalHint($site, $arrival)) ?></p>
                <?= $this->render('Footfall:analytics/arrival', compact('arrival')) ?>
            </div>
        <?php endif ?>

        <?php if ($hasData): ?>
            <?php
            $tiles = [
                [t('Visitors'), number_format($totals['visitors'])],
                [t('Page views'), number_format($totals['views'])],
                [t('Bounce rate'), $totals['visitors'] ? t('%s%%', number_format($totals['bounce_rate'])) : '—'],
                [t('Visit time'), $totals['visitors'] ? $this->footfall->duration($totals['visit_seconds']) : '—'],
            ];
            ?>
            <div class="footfall-tiles">
                <?php foreach ($tiles as [$label, $value]): ?>
                    <div data-slot="stat-tile"><span><?= $label ?></span><strong><?= $value ?></strong></div>
                <?php endforeach ?>
            </div>

            <section data-chart-frame aria-label="<?= $this->text->e(t('Page views and visitors')) ?>">
                <ul data-slot="chart-legend">
                    <li data-chart-color="--chart-1"><?= t('Page views') ?></li>
                    <li data-chart-color="--chart-2"><?= t('Visitors') ?></li>
                </ul>
                <div class="footfall-chart"><?= $this->footfall->chart($series) ?></div>
                <details>
                    <summary><?= t('Show as table') ?></summary>
                    <div data-slot="data-table">
                        <table>
                            <thead><tr>
                                <th scope="col"><?= $range === '24h' ? t('Hour (UTC)') : t('Day') ?></th>
                                <th scope="col" class="footfall-num"><?= t('Views') ?></th>
                                <th scope="col" class="footfall-num"><?= t('Visitors') ?></th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($series as $row): ?>
                                    <tr>
                                        <th scope="row"><?= $this->footfall->text($row['label']) ?></th>
                                        <td class="footfall-num"><?= number_format($row['views']) ?></td>
                                        <td class="footfall-num"><?= number_format($row['visitors']) ?></td>
                                    </tr>
                                <?php endforeach ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            </section>

            <?php
            $headings = [
                'path' => [t('Pages'), t('Path')],
                'source' => [t('Sources'), t('Referrer')],
                'device' => [t('Devices'), t('Device')],
                'browser' => [t('Browsers'), t('Browser')],
                'country' => [t('Countries'), t('Country')],
                'event' => [t('Events'), t('Name')],
            ];
            ?>
            <div class="footfall-tables">
                <?php foreach ($headings as $dim => [$heading, $label]): ?>
                    <?= $this->render('Footfall:analytics/table', [
                        'heading' => $heading,
                        'label' => $label,
                        'countLabel' => $dim === 'event' ? t('Events') : t('Views'),
                        'rows' => $tables[$dim],
                        'attribution' => $dim === 'country' ? $attribution : [],
                    ]) ?>
                <?php endforeach ?>
            </div>
            <p><?= t('Days are UTC.') ?></p>
        <?php endif ?>

        <details class="footfall-card"<?= $hasData ? '' : ' open' ?>>
            <summary><?= t('Setup') ?></summary>
            <?= $this->render('Footfall:analytics/setup', compact('site')) ?>
            <?php if ($arrivalTitle === ''): ?>
                <?= $this->render('Footfall:analytics/arrival', compact('arrival')) ?>
            <?php endif ?>
        </details>
    <?php endif ?>
</section>
