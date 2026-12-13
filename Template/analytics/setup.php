<?php $tag = $this->footfall->tag($site); ?>
<?php if ($tag === ''): ?>
    <p data-slot="callout" data-tone="warning">
        <?= t('Set the application URL to generate the script tag.') ?>
        <?= $this->url->link(t('Application settings'), 'ConfigController', 'application') ?>
    </p>
<?php else: ?>
    <div class="footfall-tag">
        <pre><code id="footfall-tag"><?= $this->footfall->text($tag) ?></code></pre>
        <div>
            <button class="btn" type="button" data-slot="copy-button" data-footfall-copy="footfall-tag"><?= t('Copy tag') ?></button>
            <span role="status" data-footfall-copy-status
                  data-copied="<?= $this->text->e(t('Copied')) ?>"
                  data-copy-failed="<?= $this->text->e(t('Select and copy the tag manually.')) ?>"></span>
        </div>
    </div>
    <p><?= t('Paste the tag before') ?> <code>&lt;/head&gt;</code> <?= t('on') ?> <strong><?= $this->footfall->text($site['domain']) ?></strong>.</p>
    <p><?= t('Track named events with') ?> <code>footfall('signup')</code> <?= t('or add') ?> <code>data-footfall-event="signup"</code> <?= t('to a link or button.') ?></p>
<?php endif ?>
