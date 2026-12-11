<?php
$newSheet = $editable ? $this->url->link(t('New sheet'), 'SheetController', 'create', $context, false, 'btn') : '';
$items = $data['items'];
?>
<div class="page-header reckoner-header">
    <h2><?= t('Sheets') ?></h2>
    <?= $newSheet ?>
</div>

<?php if (!$serverPanes || $items === []): ?>
    <nav class="reckoner-sources" aria-label="<?= $this->text->e(t('Sheet sources')) ?>">
        <ul>
            <?php foreach ($data['sources'][0]['items'] as $source): ?>
                <li>
                    <a href="<?= $this->text->e($source['url']) ?>"<?= $source['current'] ? ' aria-current="page"' : '' ?>>
                        <?= $this->text->e($source['label']) ?>
                    </a>
                </li>
            <?php endforeach ?>
        </ul>
    </nav>
<?php endif ?>

<?php if ($items === []): ?>
    <?php if ($harbor): ?>
        <?= $this->kit->empty(t('No sheets yet'), '') ?>
    <?php else: ?>
        <p><?= t('No sheets yet') ?></p>
    <?php endif ?>
<?php elseif ($serverPanes): ?>
    <div data-slot="pane-page">
        <?= $this->kit->paneShell('reckoner.sheets', $data, $options) ?>
    </div>
<?php elseif ($harbor): ?>
    <?= $this->kit->paneShell('reckoner.sheets', $data) ?>
<?php else: ?>
    <table class="table-striped table-scrolling">
        <thead>
            <tr>
                <th scope="col"><?= t('Title') ?></th>
                <th scope="col"><?= t('Lines') ?></th>
                <th scope="col"><?= t('Last result') ?></th>
                <th scope="col"><?= t('Updated') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><a href="<?= $this->text->e($item['url']) ?>"><?= $this->text->e($item['title']) ?></a></td>
                    <td><?= $this->text->e($item['meta']) ?></td>
                    <td><?= $this->text->e($item['snippet']) ?></td>
                    <td><?= $this->text->e($item['date']) ?></td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    <?= $readHtml ?? '' ?>
<?php endif ?>
