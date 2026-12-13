<?php $max = max([0, ...array_column($rows, 'views')]); ?>
<section class="footfall-card">
    <h2><?= $heading ?></h2>
    <?php if ($rows === []): ?>
        <p><?= t('No data in this range.') ?></p>
    <?php else: ?>
        <div data-slot="data-table">
            <table>
                <thead><tr>
                    <th scope="col"><?= $label ?></th>
                    <th scope="col" class="footfall-num"><?= $countLabel ?></th>
                </tr></thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <th scope="row" class="footfall-bar" style="--pct:<?= $this->footfall->pct($row['views'], $max) ?>%"><?= $this->footfall->text($row['label']) ?></th>
                            <td class="footfall-num"><?= number_format($row['views']) ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
    <?php if ($attribution !== []): ?>
        <p><a href="<?= $this->text->e($attribution['url']) ?>"><?= $this->text->e($attribution['text']) ?></a></p>
    <?php endif ?>
</section>
