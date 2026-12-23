<?php
/**
 * Heatmap for one page: where clicks land on a coarse grid, how far down people scroll, and the elements that get
 * clicked. Counters only; cells and elements clicked by fewer than five people stay hidden.
 */
$d = $this->footfallDash;
$heat = $page['heat'] ?? null;
$devices = ['desktop' => t('Desktop'), 'mobile' => t('Mobile'), 'tablet' => t('Tablet')];

if ($heat === null) {
    echo $d->card('heat', t('Heatmap'), '<p class="kd-none">'.t('Heatmaps are off for this site. Turn them on in the site settings: the tag then counts clicks per element and scroll depth, with no recording.').'</p>');
    return;
}
if ($heat['path'] === null) {
    echo $d->card('heat', t('Heatmap'), '<p class="kd-none">'.t('No clicks or scrolling recorded in this range. They arrive when visitors leave a page, from tags that carry data-heatmaps.').'</p>');
    return;
}

$tools = '<nav class="kd-tabs" aria-label="'.t('Device').'">';
foreach ($devices as $key => $text) {
    $tools .= $d->nav(['hdev' => $key === 'desktop' ? null : $key], $text, $heat['device'] === $key ? ' aria-current="true"' : '');
}
$tools .= '</nav>';

$grid = $heat['grid'];
$lines = max(30, ($grid === [] ? 0 : max(array_column($grid, 'line'))) + 2);
$most = $grid === [] ? 1 : max(array_column($grid, 'clicks'));
$total = array_sum(array_column($heat['elements'], 'clicks'));
ob_start();
?>
<nav class="kd-tabs ff-heat-pages" aria-label="<?= t('Page') ?>">
    <?php foreach (array_slice($heat['pages'], 0, 8) as $item): ?>
        <?= $d->nav(['heat' => $item['path']], $d->e($item['path']).' <small>'.$d->compact($item['views']).'</small>', $item['path'] === $heat['path'] ? ' aria-current="true"' : '') ?>
    <?php endforeach ?>
</nav>
<div class="ff-heat">
    <figure class="ff-heat-map">
        <div class="ff-pagewrap">
            <div class="ff-page" role="img" aria-label="<?= $d->e(t('Clicks on %s by position, %d cells clicked by at least five people', $heat['path'], count($grid))) ?>">
                <svg class="ff-sil" viewBox="0 0 20 <?= $lines ?>" preserveAspectRatio="none" aria-hidden="true">
                    <?php foreach ($grid as $cell): ?>
                        <rect class="c" x="<?= $cell['col'] ?>" y="<?= $cell['line'] ?>" width="1" height="1" style="opacity:<?= round(0.15 + 0.85 * $cell['clicks'] / $most, 2) ?>"/>
                    <?php endforeach ?>
                </svg>
            </div>
            <?php if ($heat['reach'] !== []): ?>
                <ol class="ff-reach" aria-label="<?= t('Share of views that reached each tenth of the page') ?>">
                    <?php for ($band = 0; $band < 10; $band++): ?>
                        <li style="--v:<?= (int) round($heat['reach'][$band]) ?>%" title="<?= $d->e(t('%d%% to %d%% down the page', $band * 10, $band * 10 + 10)) ?>"><?= (int) round($heat['reach'][$band]) ?>%</li>
                    <?php endfor ?>
                </ol>
            <?php endif ?>
        </div>
        <figcaption><small><?= t('Where clicks land, in rows of 50 pixels, on %s. On the right, the share of views that reached each tenth of the page.', strtolower($devices[$heat['device']])) ?></small></figcaption>
    </figure>
    <div>
        <?php if ($heat['elements'] === []): ?>
            <p class="kd-none"><?= t('No element has been clicked by five people yet.') ?></p>
        <?php else: ?>
            <table class="kd-t ff-heat-el">
                <thead><tr><th scope="col"><?= t('Element') ?></th><th scope="col"><?= t('Clicks') ?></th><th scope="col"><?= t('Share') ?></th><th scope="col"><?= t('Rage') ?></th></tr></thead>
                <tbody>
                <?php foreach ($heat['elements'] as $row): ?>
                    <tr>
                        <th scope="row"><?= $row['label'] !== '' ? $d->e($row['label']) : '<span class="ff-muted">'.t('(no text)').'</span>' ?><code><?= $d->e($row['selector']) ?></code></th>
                        <td><?= $d->int($row['clicks']) ?></td>
                        <td><?= $d->pct($total > 0 ? 100 * $row['clicks'] / $total : 0) ?></td>
                        <td><?= $row['rage'] > 0 ? '<span class="ff-rage">'.$d->int($row['rage']).'</span>' : '–' ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
    </div>
</div>
<?php if (!($shared ?? false) && ($link = $d->overlayLink($heat['path'], $siteRoute ?? [])) !== ''): ?>
    <p class="ff-cardfoot"><?= $link ?> <small><?= t('Draws these clicks and scroll reach over the live page. The link works for 30 minutes.') ?></small></p>
<?php endif ?>
<?php
echo $d->card('heat', t('Heatmap').' <small>'.$d->e($heat['path']).'</small>', (string) ob_get_clean(), '', $tools);
