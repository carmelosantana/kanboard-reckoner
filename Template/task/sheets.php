<?php if ($sheets === null) {
    return;
}
$owner = ['task_id' => (int) $task['id'], 'project_id' => (int) $project['id']];
$routes = ['plugin' => 'Reckoner'] + $owner;
$newSheet = $editable ? $this->url->link(t('New sheet'), 'SheetController', 'create', $routes, false, 'btn') : '';
?>
<details id="reckoner-sheets" class="accordion-section" open>
    <summary class="accordion-title"><?= t('Sheets') ?></summary>
    <div class="accordion-content">
        <?php if ($sheets === []): ?>
            <?php if ($this->helper->reckoner->harbor()): ?>
                <?= $this->kit->empty(t('No sheets yet'), '', static fn () => $newSheet) ?>
            <?php else: ?>
                <p><?= t('No sheets yet') ?></p>
                <?= $newSheet ?>
            <?php endif ?>
        <?php else: ?>
            <?php if ($newSheet !== ''): ?><div class="reckoner-actions"><?= $newSheet ?></div><?php endif ?>
            <table class="table-striped table-scrolling">
                <thead>
                    <tr>
                        <th scope="col"><?= t('Title') ?></th>
                        <th scope="col"><?= t('Lines') ?></th>
                        <th scope="col"><?= t('Last result') ?></th>
                        <th scope="col"><?= t('Updated') ?></th>
                        <?php if ($editable): ?><th scope="col"><?= t('Actions') ?></th><?php endif ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sheets as $sheet): ?>
                        <?php $params = $routes + ['sheet_id' => (int) $sheet['id']] ?>
                        <tr>
                            <td><?= $this->url->link(
                                htmlspecialchars($sheet['title'], ENT_QUOTES, 'UTF-8'),
                                'TaskViewController', 'show', $owner + ['reckoner_sheet' => (int) $sheet['id']],
                                anchor: 'reckoner-sheet-editor'
                            ) ?></td>
                            <td><?= (int) $sheet['line_count'] ?></td>
                            <td><?= $this->text->e($sheet['last_result']) ?></td>
                            <td><?= $this->text->e($this->dt->datetime((int) $sheet['updated_at'])) ?></td>
                            <?php if ($editable): ?>
                                <td class="reckoner-row-actions">
                                    <?= $this->url->link(t('Rename'), 'SheetController', 'rename', $params) ?>
                                    <?= $this->url->link(t('Delete'), 'SheetController', 'confirm', $params) ?>
                                </td>
                            <?php endif ?>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
        <?php if ($selected !== null): ?>
            <?= $this->render('Reckoner:sheet/editor', [
                'sheet' => $selected, 'lines' => $lines, 'editable' => $editable, 'csrfToken' => $csrfToken ?? '',
            ]) ?>
        <?php endif ?>
    </div>
</details>
