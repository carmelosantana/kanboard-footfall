<?php /** A shared site's analytics, read-only. */ ?>
<div class="ff-shared">
    <?= $this->render('Footfall:dash/page', $this->footfall->only(get_defined_vars(), [
        'site', 'rail', 'siteLinks', 'liveUrl', 'formParams', 'arrival', 'hasData', 'page', 'attribution', 'canManage', 'siteRoute', 'projectRoute', 'shared',
    ])) ?>
    <p class="kd-foot"><?= t('A read-only view shared from Kanboard. Counted by Footfall, with no cookies.') ?></p>
</div>
