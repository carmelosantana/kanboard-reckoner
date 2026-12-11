<?php
$params = ['plugin' => 'Reckoner', 'project_id' => (int) $sheet['owner_project_id'], 'sheet_id' => (int) $sheet['id']];
$cancel = $params;
$controller = 'SheetController';
if ($sheet['task_id'] !== null) {
    $params['task_id'] = (int) $sheet['task_id'];
    $cancel = ['project_id' => $params['project_id'], 'task_id' => $params['task_id'], 'reckoner_sheet' => $params['sheet_id']];
    $controller = 'TaskViewController';
}
?>
<section class="confirm reckoner-dialog" <?php if ($this->helper->reckoner->harbor()): ?>data-popup-preset="dialog" role="dialog" aria-labelledby="reckoner-remove-title"<?php endif ?>>
    <div class="page-header">
        <h2 id="reckoner-remove-title"><?= t('Delete sheet') ?></h2>
    </div>
    <p><?= t('Do you really want to delete this sheet?') ?></p>
    <p><strong><?= htmlspecialchars($sheet['title'], ENT_QUOTES, 'UTF-8') ?></strong></p>
    <form method="post" action="<?= $this->url->href('SheetController', 'remove', $params) ?>">
        <?= $this->form->csrf() ?>
        <div class="form-actions">
            <button type="submit" class="btn btn-red"><?= t('Delete sheet') ?></button>
            <?= $this->url->link(t('Cancel'), $controller, 'show', $cancel, false, 'btn') ?>
        </div>
    </form>
</section>
