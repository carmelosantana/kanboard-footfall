<?php
$dropped = $arrival['dropped_7d'];
$reasons = $this->footfall->dropReasons();
?>
<?php if ($arrival['last_hit_at'] !== null): ?>
    <dl class="footfall-arrival">
        <div><dt><?= t('Last hit') ?></dt> <dd><?= $this->dt->datetime($arrival['last_hit_at']) ?></dd></div>
        <div><dt><?= t('Hits in the last 24 hours') ?></dt> <dd><?= number_format($arrival['hits_24h']) ?></dd></div>
    </dl>
<?php endif ?>
<?php if ($dropped !== []): ?>
    <p><?= t('Not counted in the last 7 days') ?></p>
    <dl class="footfall-arrival">
        <?php foreach ($dropped as $reason => $hits): ?>
            <div><dt><?= $this->text->e($reasons[$reason] ?? $reason) ?></dt> <dd><?= number_format($hits) ?></dd></div>
        <?php endforeach ?>
    </dl>
<?php endif ?>
