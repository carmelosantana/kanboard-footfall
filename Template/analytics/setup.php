<?php $tag = $this->footfall->tag($site); ?>
<?php $base = rtrim(trim($this->app->config('application_url')), '/'); ?>
<?php if (($site['kind'] ?? 'web') === 'app'): ?>
    <?php $endpoint = $base === '' ? '/footfall/api/app' : $base.'/footfall/api/app'; ?>
    <dl class="ff-dl">
        <dt><?= t('Endpoint') ?></dt><dd><code><?= $this->footfall->text($endpoint) ?></code></dd>
        <dt><?= t('App key') ?></dt><dd><code><?= $this->footfall->text($site['app_key']) ?></code></dd>
    </dl>
    <pre><code id="footfall-tag"><?= $this->footfall->text("Footfall.start({ endpoint: '$endpoint', appKey: '{$site['app_key']}' })\nFootfall.screen('/home')\nFootfall.event('purchase', { plan: 'pro' })") ?></code></pre>
    <p><?= t('The SDKs for JavaScript (React Native, Electron, Tauri), Swift, Kotlin and Dart ship in the plugin\'s sdk folder. They keep a short queue in memory only, send at most 25 events at a time, and keep no identifier between launches.') ?></p>
    <p><?= t('The key ships inside the app, so treat it as public. Rotate it in the site settings if builds you no longer trust keep sending.') ?></p>
<?php elseif ($tag === ''): ?>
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
    <p><?= t('Track named events with') ?> <code>footfall('signup', { plan: 'pro' })</code> <?= t('or add') ?> <code>data-footfall-event="signup"</code> <?= t('to a link or button.') ?></p>
    <?php if ((int) ($site['replay'] ?? 0) === 1): ?>
        <p><?= t('Session replay records only after your consent banner asks for it. Call') ?> <code>footfall.replay.start()</code> <?= t('when the visitor agrees, and') ?> <code>footfall.replay.stop()</code> <?= t('if they withdraw: that also deletes what was recorded.') ?></p>
    <?php endif ?>
    <p><?= t('Switching from Umami? The same tag also reads') ?> <code>data-website-id</code>, <code>data-umami-event</code> <?= t('and') ?> <code>umami.track()</code>. <?= t('Umami\'s own script works too: point it at') ?> <code><?= $this->footfall->text($base.'/footfall/api/send') ?></code>.</p>
<?php endif ?>
