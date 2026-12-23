<?php
/** Recordings of consenting visitors. Managers see the list and who watched; everyone else sees how many there are. */
$d = $this->footfallDash;
$on = (int) ($site['replay'] ?? 0) === 1;
$replays = $page['replays'] ?? null;
ob_start();
?>
<?php if (!$on || $replays === null): ?>
    <p class="kd-none"><?= t('Session replay is off for this site. It records only visitors who consent, and only managers can watch.') ?></p>
<?php elseif ($replays['total'] === 0): ?>
    <p class="kd-none"><?= t('No replays yet. A visit is recorded only after the site calls footfall.replay.start() with the visitor\'s consent.') ?></p>
<?php elseif (!$canManage): ?>
    <p class="kd-none"><?= $replays['total'] === 1 ? t('1 recording in the last %d days.', \Kanboard\Plugin\Footfall\Model\Replay::DAYS) : t('%d recordings in the last %d days.', $replays['total'], \Kanboard\Plugin\Footfall\Model\Replay::DAYS) ?> <?= t('Only project managers can watch them.') ?></p>
<?php else: ?>
    <div class="kd-scroll"><table class="kd-t">
        <thead><tr><th scope="col"><?= t('Entry page') ?></th><th scope="col"><?= t('Started') ?></th><th scope="col"><?= t('Length') ?></th><th scope="col"><?= t('Pages') ?></th><th scope="col"><?= t('Device') ?></th><th scope="col"><?= t('Clicks') ?></th><th scope="col"><span class="kd-vh"><?= t('Watch') ?></span></th></tr></thead>
        <tbody>
        <?php foreach ($replays['list'] as $r): ?>
            <tr>
                <th scope="row"><code><?= $d->e($r['entry']) ?></code></th>
                <td><?= $this->dt->datetime((int) $r['started_at']) ?></td>
                <td><?= $d->duration(max(0, (int) $r['last_at'] - (int) $r['started_at'])) ?></td>
                <td><?= (int) $r['pages'] ?></td>
                <td><?= $d->e(ucfirst($r['device']).' · '.$r['browser'].($r['country'] !== '' ? ' · '.$r['country'] : '')) ?></td>
                <td><?= (int) $r['clicks'] ?><?= (int) $r['rage'] > 0 ? ' <span class="ff-rage">'.t('%d rage', (int) $r['rage']).'</span>' : '' ?></td>
                <td><a href="<?= $this->url->href('FootfallReplayController', 'watch', $siteRoute + ['id' => (int) $r['id']]) ?>"><?= t('Watch') ?></a></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php if ($replays['views'] !== []): ?>
        <?php
        $watchers = [];
        foreach ($replays['views'] as $v) {
            $who = $v['name'] ?: $v['username'];
            $watchers[$who] ??= ['n' => 0, 'last' => (int) $v['ts']];
            $watchers[$who]['n']++;
        }
        ?>
        <p class="ff-cardfoot"><?= t('Recently watched by') ?>
            <?php $i = 0; foreach ($watchers as $who => $w): ?><?= $i++ > 0 ? ', ' : ' ' ?><?= $d->e($who) ?><?= $w['n'] > 1 ? ' ×'.$w['n'] : '' ?> <small>(<?= $this->dt->datetime($w['last']) ?>)</small><?php endforeach ?>
        </p>
    <?php endif ?>
<?php endif ?>
<?= $d->card('replay', t('Session replays').($on && $replays !== null && $replays['total'] > 0 ? ' <small>'.t('masked, consenting visitors').'</small>' : ''), (string) ob_get_clean()) ?>
