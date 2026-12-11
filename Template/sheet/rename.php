<?php

use Kanboard\Plugin\Reckoner\Model\Limits;

$params = ['plugin' => 'Reckoner', 'project_id' => (int) $sheet['owner_project_id'], 'sheet_id' => (int) $sheet['id']];
$cancel = $params;
$controller = 'SheetController';
if ($sheet['task_id'] !== null) {
    $params['task_id'] = (int) $sheet['task_id'];
    $cancel = ['project_id' => $params['project_id'], 'task_id' => $params['task_id'], 'reckoner_sheet' => $params['sheet_id']];
    $controller = 'TaskViewController';
}
?>
<section class="reckoner-dialog" <?php if ($this->helper->reckoner->harbor()): ?>data-popup-preset="dialog" role="dialog" aria-labelledby="reckoner-rename-title"<?php endif ?>>
    <div class="page-header">
        <h2 id="reckoner-rename-title"><?= t('Rename sheet') ?></h2>
    </div>
    <form method="post" action="<?= $this->url->href('SheetController', 'rename', $params) ?>">
        <?= $this->form->csrf() ?>
        <label for="reckoner-rename-name"><?= t('Sheet title') ?></label>
        <input id="reckoner-rename-name" type="text" name="title" maxlength="<?= Limits::TITLE_MAX_CHARS ?>"
               value="<?= htmlspecialchars($sheet['title'], ENT_QUOTES, 'UTF-8') ?>">
        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Rename') ?></button>
            <?= $this->url->link(t('Cancel'), $controller, 'show', $cancel, false, 'btn') ?>
        </div>
    </form>
</section>
