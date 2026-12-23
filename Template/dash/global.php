<?php
/** The global analytics page: a picker over every readable site, then "All sites" or one site's dashboard. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$byProject = [];
foreach ($sites as $item) {
    $byProject[$item['project_name']][] = $item;
}
?>
<div class="page-header"><h2><?= t('Analytics') ?></h2></div>
<?php if ($sites === []): ?>
    <p class="alert"><?= t('No analytics sites yet. Add one from a project\'s Analytics page.') ?></p>
<?php else: ?>
    <form class="ff-pick" method="get" action="<?= $d->e($this->url->dir()) ?>">
        <input type="hidden" name="controller" value="FootfallGlobalController">
        <input type="hidden" name="action" value="index">
        <input type="hidden" name="plugin" value="Footfall">
        <label for="ff-site-pick"><?= t('Site') ?></label>
        <select id="ff-site-pick" name="site">
            <option value="all"<?= $site === null ? ' selected' : '' ?>><?= t('All sites (%d)', count($sites)) ?></option>
            <?php foreach ($byProject as $projectName => $items): ?>
                <optgroup label="<?= $d->e($projectName) ?>">
                    <?php foreach ($items as $item): ?>
                        <option value="<?= (int) $item['id'] ?>"<?= $site !== null && (int) $site['id'] === (int) $item['id'] ? ' selected' : '' ?>><?= $d->e($item['name']) ?></option>
                    <?php endforeach ?>
                </optgroup>
            <?php endforeach ?>
        </select>
        <button class="btn" type="submit"><?= t('Show') ?></button>
    </form>

    <?php if ($site !== null): ?>
        <?= $this->render('Footfall:dash/page', $this->footfall->only(get_defined_vars(), [
            'site', 'rail', 'siteLinks', 'liveUrl', 'formParams', 'arrival', 'hasData', 'page', 'attribution', 'canManage', 'siteRoute', 'projectRoute',
        ])) ?>
    <?php else: ?>
        <?php
        $q = $overview['q'];
        $t = $overview['totals'];
        $compare = $overview['cmp'] !== null;
        ?>
        <section class="kd" id="footfall">
            <header class="kd-head">
                <div><h2><?= t('All sites') ?></h2><p class="kd-sub"><?= t('%d sites in %d projects', count($sites), count($byProject)) ?></p></div>
                <div class="kd-ctl">
                    <nav class="kd-seg" aria-label="<?= t('Date range') ?>">
                        <?php foreach (['24h', '7d', '30d', '90d'] as $range): ?>
                            <?= $d->nav(['range' => $range, 'from' => null, 'to' => null], $range, $q->range === $range ? ' aria-current="true"' : '') ?>
                        <?php endforeach ?>
                    </nav>
                    <nav class="kd-seg" aria-label="<?= t('Compare with') ?>">
                        <?php foreach (['' => t('No compare'), 'prev' => t('Previous'), 'yoy' => t('Year ago')] as $mode => $text): ?>
                            <?= $d->nav(['compare' => $mode === '' ? null : $mode], $text, $q->compare === $mode ? ' aria-current="true"' : '') ?>
                        <?php endforeach ?>
                    </nav>
                </div>
            </header>
            <div class="kd-verdict"><div class="kd-say">
                <p class="kd-lede"><strong><?= t('%s visitors', $d->int($t['visitors'])) ?></strong> <?= t('across every site') ?><?php
                    $delta = Display::delta($t['visitors'], $overview['previous']['visitors'] ?? null);
                    if ($delta['dir'] !== 'none') {
                        echo ', <em class="'.Display::tone($delta['dir']).'">'.$d->e(explode(' than', Display::verdictPhrase($delta))[0]).'</em> '.t('than before');
                    }
                ?>.</p>
            </div></div>
            <?= $this->render('Footfall:dash/trend', ['page' => $overview]) ?>
            <article class="kd-card" id="ff-all">
                <header class="kd-ch"><h3><?= t('Sites') ?></h3></header>
                <div class="kd-scroll"><table class="kd-t">
                    <thead><tr>
                        <th scope="col"><?= t('Site') ?></th><th scope="col" class="kd-x kd-l"><?= t('Project') ?></th><th scope="col"><?= t('Visitors') ?></th>
                        <?php if ($compare): ?><th scope="col"><?= t('Change') ?></th><?php endif ?>
                        <th scope="col" class="kd-x"><?= t('Views') ?></th><th scope="col" class="kd-x"><?= t('Bounce rate') ?></th><th scope="col"><span class="kd-vh"><?= t('Trend') ?></span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($overview['rows'] as $row): ?>
                        <tr>
                            <th scope="row"><a href="<?= $siteHref((int) $row['site']['id']) ?>"><?= $d->e($row['site']['name']) ?></a><?php if ((int) $row['site']['enabled'] !== 1): ?> <small><?= t('paused') ?></small><?php endif ?></th>
                            <td class="kd-x kd-l"><?= $d->e($row['site']['project_name']) ?></td>
                            <td><?= $d->int($row['totals']['visitors']) ?></td>
                            <?php if ($compare): ?><td><?= $d->badge(Display::delta($row['totals']['visitors'], $row['previous']['visitors'] ?? null)) ?></td><?php endif ?>
                            <td class="kd-x"><?= $d->int($row['totals']['views']) ?></td>
                            <td class="kd-x"><?= $row['totals']['visits'] > 0 ? $d->pct($row['totals']['bounce_rate']) : '–' ?></td>
                            <td><?= $d->spark($row['spark']) ?></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table></div>
            </article>
        </section>
    <?php endif ?>
<?php endif ?>
