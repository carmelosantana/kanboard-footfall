<?php
/** One recording: the sandboxed player beside what is known about the visit. */

$d = $this->footfallDash;
$length = max(0, (int) $recording['last_at'] - (int) $recording['started_at']);
?>
<section class="kd ff-watch" id="footfall">
    <p><a href="<?= $backUrl ?>">← <?= t('Experience') ?></a></p>
    <h2><?= t('Session replay') ?> <small><?= $this->text->e($site['name']) ?></small></h2>
    <div class="ff-player">
        <div class="ff-stage">
            <div class="ff-url"><i></i><i></i><i></i><span><?= $this->text->e($site['domain'].$recording['entry']) ?></span></div>
            <iframe class="ff-frame" sandbox="allow-scripts allow-same-origin" referrerpolicy="no-referrer" title="<?= t('Session replay') ?>" src="<?= $playerUrl ?>"></iframe>
        </div>
        <dl class="ff-facts">
            <dt><?= t('Started') ?></dt><dd><?= $this->dt->datetime((int) $recording['started_at']) ?></dd>
            <dt><?= t('Length') ?></dt><dd><?= $d->duration($length) ?></dd>
            <dt><?= t('Entry page') ?></dt><dd><code><?= $this->text->e($recording['entry']) ?></code></dd>
            <dt><?= t('Pages') ?></dt><dd><?= (int) $recording['pages'] ?></dd>
            <dt><?= t('Device') ?></dt><dd><?= $this->text->e(ucfirst($recording['device']).' · '.$recording['browser'].($recording['country'] !== '' ? ' · '.$recording['country'] : '')) ?></dd>
            <dt><?= t('Clicks') ?></dt><dd><?= (int) $recording['clicks'] ?><?= (int) $recording['rage'] > 0 ? ' · <span class="ff-rage">'.t('%d rage', (int) $recording['rage']).'</span>' : '' ?></dd>
        </dl>
    </div>
    <p class="ff-fine"><?= t('Text and form fields are masked in the browser before anything is sent. Images, video, canvas, SVG and embedded frames are left out. Your viewing is logged.') ?></p>
</section>
