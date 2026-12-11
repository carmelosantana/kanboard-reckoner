<?php

use Kanboard\Plugin\Reckoner\Model\Limits;

$params = ['project_id' => $projectId];
if ($taskId !== null) {
    $params['task_id'] = $taskId;
}
?>
<section class="reckoner-dialog" <?php if ($this->helper->reckoner->harbor()): ?>data-popup-preset="dialog" role="dialog" aria-labelledby="reckoner-create-title"<?php endif ?>>
    <div class="page-header">
        <h2 id="reckoner-create-title"><?= t('New sheet') ?></h2>
    </div>
    <form method="post" action="<?= $this->url->href('SheetController', 'create', $params + ['plugin' => 'Reckoner']) ?>">
        <?= $this->form->csrf() ?>
        <label for="reckoner-create-name"><?= t('Sheet title') ?></label>
        <input id="reckoner-create-name" type="text" name="title" maxlength="<?= Limits::TITLE_MAX_CHARS ?>">
        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Create sheet') ?></button>
            <?= $this->url->link(t('Cancel'), $taskId === null ? 'ProjectViewController' : 'TaskViewController', 'show', $params, false, 'btn') ?>
        </div>
    </form>
</section>
