<?php

use Kanboard\Plugin\Footfall\Model\Geo\Sources;

$e = $this->text->e(...);
$url = fn (string $action): string => $e($this->url->to('FootfallGeoController', $action, ['plugin' => 'Footfall']));
$options = Sources::options();
$steps = [
    'preflight' => t('Pre-checks'),
    'download' => t('Download'),
    'decompress' => t('Decompress'),
    'verify' => t('Verify'),
    'activate' => t('Activate'),
];
$marks = ['todo' => t('Pending'), 'now' => t('In progress'), 'done' => t('Done'), 'fail' => t('Failed')];
$running = $geo['status'] === 'running';
$failed = $geo['status'] === 'failed';
$bytes = sprintf('%.1F', $geo['bytes'] / 1048576);
$total = sprintf('%.1F', $geo['total'] / 1048576);
$format = t('%s of %s MB', '__bytes__', '__total__');
$unknownFormat = t('%s MB downloaded', '__bytes__');
$liveActions = ['check' => t('Check now')];
if ($geo['has_prev']) {
    $liveActions['rollback'] = t('Roll back');
}
$liveActions['remove'] = t('Remove');

?>
<div class="footfall footfall-geo" data-footfall-geo data-status="<?= $e($geo['status']) ?>"
     data-tick-url="<?= $url('tick') ?>" data-status-url="<?= $url('status') ?>" data-csrf="<?= $e($csrf) ?>">
    <section class="footfall-card" id="footfall-geo-source">
        <h2><?= t('Where should countries come from?') ?></h2>
        <form method="post" action="<?= $url('choose') ?>" class="footfall-geo-sources">
            <?= $this->form->csrf() ?>
            <?php foreach ($options as $id => $option): ?>
                <label class="footfall-geo-source">
                    <input type="radio" name="source" value="<?= $e($id) ?>"
                        <?= $geo['selected'] === $id ? 'checked' : '' ?> required>
                    <span>
                        <strong><?= $e($option['label']) ?></strong>
                        <small><?= $e($option['note']) ?></small>
                        <?php if ($id === 'header'): ?>
                            <small class="footfall-geo-warning" data-slot="callout" data-tone="warning"><?= t('Only safe when this server accepts traffic solely through the CDN.') ?></small>
                        <?php endif ?>
                    </span>
                </label>
            <?php endforeach ?>
            <div class="form-actions">
                <button type="submit" class="btn btn-blue">
                    <span class="footfall-geo-download"><?= t('Download and install') ?></span>
                    <span class="footfall-geo-save"><?= t('Save') ?></span>
                </button>
            </div>
        </form>
    </section>

    <?php if ($running || $failed): ?>
        <section class="footfall-card">
            <h2><?= t('Install') ?></h2>
            <ol class="footfall-geo-steps"
                <?php foreach ($marks as $mark => $label): ?>
                    data-<?= $mark ?>="<?= $e($label) ?>"
                <?php endforeach ?>>
                <?php foreach ($steps as $id => $label): ?>
                    <?php $mark = $geo['steps'][$id]; ?>
                    <li data-geo-step="<?= $e($id) ?>" data-state="<?= $e($mark) ?>"
                        <?= $mark === 'now' ? 'aria-current="step"' : '' ?>>
                        <strong><?= $e($label) ?></strong>
                        <span data-geo-mark data-slot="status"><?= $e($marks[$mark]) ?></span>
                        <?php if ($id === 'download'): ?>
                            <div class="footfall-geo-transfer">
                                <span data-geo-bytes data-format="<?= $e($format) ?>" data-unknown-format="<?= $e($unknownFormat) ?>">
                                    <?= $e(strtr($geo['total'] > 0 ? $format : $unknownFormat, ['__bytes__' => $bytes, '__total__' => $total])) ?>
                                </span>
                                <progress aria-label="<?= $e(t('Database download progress')) ?>"
                                    <?php if ($geo['total'] > 0): ?>
                                        max="<?= (int) $geo['total'] ?>" value="<?= (int) $geo['bytes'] ?>"
                                    <?php endif ?>></progress>
                            </div>
                        <?php endif ?>
                    </li>
                <?php endforeach ?>
            </ol>
            <p><?= t('You can leave this page and return to resume the install.') ?></p>
            <?php if ($running): ?>
                <form method="post" action="<?= $url('step') ?>" data-geo-continue>
                    <?= $this->form->csrf() ?>
                    <button type="submit" class="btn btn-blue"><?= t('Continue') ?></button>
                </form>
            <?php else: ?>
                <div data-slot="callout" data-tone="error" role="alert"><?= $e($geo['message']) ?></div>
                <div class="footfall-geo-actions">
                    <form method="post" action="<?= $url('start') ?>">
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="resume" value="1">
                        <button type="submit" class="btn btn-blue"><?= t('Retry (resume)') ?></button>
                    </form>
                    <a href="#footfall-geo-source"><?= t('Choose another source') ?></a>
                </div>
            <?php endif ?>
        </section>
    <?php endif ?>

    <?php if ($geo['has_live']): ?>
        <?php $credit = Sources::attribution($geo['active']); ?>
        <section class="footfall-card">
            <h2><?= t('Country database') ?></h2>
            <dl class="footfall-geo-details">
                <dt><?= t('Status') ?></dt>
                <dd><span data-slot="status"><?= in_array($geo['active'], ['dbip', 'sapics'], true) ? t('Installed') : t('Inactive') ?></span></dd>
                <dt><?= t('Active source') ?></dt>
                <dd><?= $e($options[$geo['active']]['label'] ?? $geo['active']) ?></dd>
                <dt><?= t('Build date (UTC)') ?></dt>
                <dd><?= $geo['build_epoch'] > 0 ? gmdate('Y-m-d', $geo['build_epoch']) : t('Unknown') ?></dd>
                <dt><?= t('Last check (UTC)') ?></dt>
                <dd><?= $geo['checked_at'] > 0 ? gmdate('Y-m-d H:i', $geo['checked_at']) : t('Never') ?></dd>
                <dt><?= t('Attribution') ?></dt>
                <dd>
                    <?php if ($credit): ?>
                        <a href="<?= $e($credit['url']) ?>"><?= $e($credit['text']) ?></a>
                    <?php else: ?>
                        <?= t('None required') ?>
                    <?php endif ?>
                </dd>
            </dl>
            <div class="footfall-geo-actions">
                <?php foreach ($liveActions as $action => $label): ?>
                    <form method="post" action="<?= $url($action) ?>">
                        <?= $this->form->csrf() ?>
                        <button type="submit" class="btn"><?= $e($label) ?></button>
                    </form>
                <?php endforeach ?>
            </div>
        </section>
    <?php endif ?>
</div>
