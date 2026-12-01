<?php if ($canReadSheets): ?>
    <li <?= $this->app->checkMenuSelection('ProjectSheetController', 'index', 'Reckoner') ?>>
        <?= $this->url->link(t('Sheets'), 'ProjectSheetController', 'index', [
            'plugin' => 'Reckoner',
            'project_id' => (int) $project['id'],
        ]) ?>
    </li>
<?php endif ?>
