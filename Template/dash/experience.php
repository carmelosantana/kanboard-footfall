<?php
/** Web vitals at the 75th percentile against Google's thresholds; heatmaps and replays when the site turns them on. */
use Kanboard\Plugin\Footfall\Model\Display;

$d = $this->footfallDash;
$names = ['lcp' => 'Largest Contentful Paint', 'inp' => 'Interaction to Next Paint', 'cls' => 'Cumulative Layout Shift', 'fcp' => 'First Contentful Paint', 'ttfb' => 'Time to First Byte'];
?>
<div class="kd-grid">
    <?php ob_start() ?>
    <?php if ($page['vitals'] === []): ?>
        <p class="kd-none"><?= t('No web vitals in this range. The tag sends them once per page view, from browsers that support them.') ?></p>
    <?php else: ?>
        <ul class="ff-vitals">
            <?php foreach ($page['vitals'] as $metric => $v): ?>
                <?php
                [$good, $poor] = $v['thresholds'];
                $rating = Display::rateVital((float) $v['p75'], $good, $poor);
                $track = Display::vitalTrack((float) $v['p75'], $good, $poor);
                $f = fn (float $x): string => $d->vital($metric, $x);
                ?>
                <li class="ff-vital">
                    <p class="ff-vn"><abbr title="<?= $names[$metric] ?>"><?= strtoupper($metric) ?></abbr><?= $d->rate($rating) ?></p>
                    <p class="kd-kv"><?= $f((float) $v['p75']) ?></p>
                    <div class="ff-vt" role="img" aria-label="<?= $d->e(t('%s at the 75th percentile is %s: good up to %s, poor above %s', strtoupper($metric), $f((float) $v['p75']), $f($good), $f($poor))) ?>">
                        <i style="width:<?= $track['good'] ?>%"></i><i style="width:<?= round($track['poor'] - $track['good'], 1) ?>%"></i><i></i><b style="left:<?= $track['at'] ?>%"></b>
                    </div>
                    <p class="ff-vx" aria-hidden="true"><span style="left:<?= $track['good'] ?>%"><?= $f($good) ?></span><span style="left:<?= $track['poor'] ?>%"><?= $f($poor) ?></span></p>
                    <small><?= t('%d%% good · %d%% needs work · %d%% poor', $v['good'], $v['ni'], $v['poor']) ?><br><?= t('%s samples', $d->int($v['samples'])) ?></small>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
    <?= $d->card('vitals', t('Web vitals').' <small>'.($page['q']->filters === [] ? t('75th percentile, real visitors') : t('75th percentile, all visitors: filters do not apply')).'</small>', (string) ob_get_clean()) ?>
    <?= $this->render('Footfall:dash/heat', ['page' => $page, 'site' => $site, 'siteRoute' => $siteRoute ?? [], 'shared' => $shared ?? false]) ?>
    <?php if (!($shared ?? false)): ?>
        <?= $this->render('Footfall:dash/replay', ['page' => $page, 'site' => $site, 'canManage' => $canManage ?? false, 'siteRoute' => $siteRoute ?? []]) ?>
    <?php endif ?>
</div>
