<?php
/** The weekly email. Inline styles and tables only: mail clients drop style sheets. */
use Kanboard\Plugin\Footfall\Model\Display;

$rows = [
    [t('Views'), $totals['views'], Display::delta($totals['views'], $before['views'])],
    [t('Visitors'), $totals['visitors'], Display::delta($totals['visitors'], $before['visitors'])],
    [t('Visits'), $totals['visits'], Display::delta($totals['visits'], $before['visits'])],
    [t('Bounce rate'), $totals['bounce_rate'].'%', Display::delta($totals['bounce_rate'], $before['bounce_rate']), true],
    [t('Time per visit'), $this->footfallDash->duration($totals['visit_seconds']), Display::delta($totals['visit_seconds'], $before['visit_seconds'])],
];
$cell = 'padding:6px 12px;border-bottom:1px solid #e5e5e5;';
$colors = ['good' => '#18794e', 'bad' => '#b42318', 'flat' => '#6b6b6b'];
$lists = [t('Top pages') => $pages, t('Top sources') => $sources];
?>
<div style="font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f1f1f;max-width:560px">
    <h2 style="margin:0 0 4px;font-size:20px"><?= $this->text->e($site['name']) ?></h2>
    <p style="margin:0 0 16px;color:#6b6b6b"><?= $this->text->e($span) ?> · <?= t('compared with the week before') ?></p>
    <table cellspacing="0" cellpadding="0" style="border-collapse:collapse;width:100%;margin-bottom:20px">
        <?php foreach ($rows as $row): $d = $row[2]; ?>
        <tr>
            <td style="<?= $cell ?>"><?= $this->text->e($row[0]) ?></td>
            <td style="<?= $cell ?>text-align:right;font-weight:600"><?= $this->text->e((string) $row[1]) ?></td>
            <td style="<?= $cell ?>text-align:right;color:<?= $colors[Display::tone($d['dir'], !empty($row[3]))] ?>"><?= $this->text->e(Display::fmtDelta($d)) ?></td>
        </tr>
        <?php endforeach ?>
    </table>
    <?php foreach ($lists as $title => $list): if ($list === []) continue; ?>
    <h3 style="margin:0 0 6px;font-size:15px"><?= $this->text->e($title) ?></h3>
    <table cellspacing="0" cellpadding="0" style="border-collapse:collapse;width:100%;margin-bottom:20px">
        <?php foreach ($list as $item): ?>
        <tr>
            <td style="<?= $cell ?>word-break:break-all"><?= $this->text->e($item['label'] === '' ? '(direct)' : $item['label']) ?></td>
            <td style="<?= $cell ?>text-align:right"><?= (int) $item['views'] ?></td>
        </tr>
        <?php endforeach ?>
    </table>
    <?php endforeach ?>
    <p style="margin:0 0 16px"><a href="<?= $this->text->e($url) ?>" style="color:#1f6feb"><?= t('Open the dashboard') ?></a></p>
    <p style="margin:0;color:#8a8a8a;font-size:12px"><?= t('You get this because you manage the project and the weekly email is on in the site\'s settings.') ?></p>
</div>
