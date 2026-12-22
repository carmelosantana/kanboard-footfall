<?php if ($site === null): ?>
    <section class="footfall">
        <?= $this->render('Footfall:analytics/empty', ['project' => $project, 'canManage' => $canManage]) ?>
    </section>
<?php else: ?>
    <?= $this->render('Footfall:dash/page', $this->footfall->only(get_defined_vars(), [
        'site', 'rail', 'siteLinks', 'liveUrl', 'formParams', 'arrival', 'hasData', 'page', 'attribution', 'canManage', 'siteRoute', 'projectRoute',
    ])) ?>
<?php endif ?>
