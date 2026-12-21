<div class="page-header"><h2><?= t('Analytics API keys') ?></h2></div>
<div class="footfall-keys">
    <p><?= t('A key reads the Footfall sites you can see, through the Umami-compatible API at') ?> <code><?= $this->text->e($apiBase) ?></code>.
        <?= t('Send it as') ?> <code>Authorization: Bearer &lt;key&gt;</code>.</p>
    <?php if ($error !== ''): ?>
        <p role="alert" data-slot="callout" data-tone="warning"><?= $this->text->e($error) ?></p>
    <?php endif ?>
    <?php if ($token !== ''): ?>
        <div role="status" data-slot="callout" data-tone="success">
            <p><?= t('Copy this key now. It is not shown again.') ?></p>
            <p><code id="footfall-new-key" class="footfall-key"><?= $this->text->e($token) ?></code></p>
        </div>
    <?php endif ?>
    <?php if ($keys !== []): ?>
        <table class="table-small">
            <thead><tr><th><?= t('Name') ?></th><th><?= t('Key') ?></th><th><?= t('Created') ?></th><th><?= t('Last used') ?></th><th><span class="footfall-visually-hidden"><?= t('Actions') ?></span></th></tr></thead>
            <tbody>
            <?php foreach ($keys as $key): ?>
                <tr>
                    <td><?= $this->text->e($key['name']) ?></td>
                    <td><code><?= $this->text->e($key['hint']) ?></code></td>
                    <td><?= $this->dt->date($key['created_at']) ?></td>
                    <td><?= $key['used_at'] > 0 ? $this->dt->datetime($key['used_at']) : t('Never') ?></td>
                    <td>
                        <form method="post" action="<?= $this->url->href('FootfallKeyController', 'remove', ['plugin' => 'Footfall', 'key_id' => $key['id']]) ?>">
                            <?= $this->form->csrf() ?>
                            <button type="submit" class="btn btn-red"><?= t('Revoke') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
    <form method="post" action="<?= $this->url->href('FootfallKeyController', 'save', ['plugin' => 'Footfall']) ?>">
        <?= $this->form->csrf() ?>
        <label for="footfall-key-name"><?= t('Key name') ?></label>
        <input type="text" name="name" id="footfall-key-name" maxlength="80" required placeholder="<?= t('Grafana') ?>">
        <div class="form-actions"><button class="btn btn-blue" type="submit"><?= t('Create key') ?></button></div>
    </form>
</div>
