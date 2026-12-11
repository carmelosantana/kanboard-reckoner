<?php

use Kanboard\Plugin\Reckoner\Model\Limits;

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$params = ['plugin' => 'Reckoner', 'project_id' => (int) $sheet['owner_project_id'], 'sheet_id' => (int) $sheet['id']];
if ($sheet['task_id'] !== null) {
    $params['task_id'] = (int) $sheet['task_id'];
}
$expressions = array_column($lines, 'expression');
?>
<section id="reckoner-sheet-editor" aria-labelledby="reckoner-sheet-title" data-reckoner-editor
         data-reckoner-copy-error="<?= $escape(t('Could not copy the sheet.')) ?>"
         data-reckoner-copied="<?= $escape(t('Sheet copied.')) ?>">
    <div class="page-header">
        <h2 id="reckoner-sheet-title"><?= $escape($sheet['title']) ?></h2>
    </div>

    <?php if ($editable): ?>
        <form method="post" action="<?= $this->url->href('SheetController', 'save', $params) ?>"
              data-reckoner-sheet-form
              data-reckoner-id="<?= (int) $sheet['id'] ?>"
              data-reckoner-csrf="<?= $escape($csrfToken) ?>"
              data-reckoner-max-lines="<?= Limits::SHEET_LINES_MAX ?>"
              data-reckoner-line-label="<?= $escape(t('Line')) ?>"
              data-reckoner-request-error="<?= $escape(t('The request failed. Try again.')) ?>"
              data-reckoner-saved="<?= $escape(t('Sheet saved.')) ?>">
            <?= $this->form->csrf() ?>
            <input type="hidden" name="revision" value="<?= (int) $sheet['revision'] ?>">
    <?php endif ?>

    <div class="form-columns">
    <?php if ($editable): ?>
        <div class="form-column" data-reckoner-textarea>
            <label for="reckoner-sheet-lines"><?= t('Expressions, one per line') ?></label>
            <textarea id="reckoner-sheet-lines" name="lines" rows="8" spellcheck="false"><?= "\n".$escape(implode("\n", $expressions)) ?></textarea>
        </div>
    <?php endif ?>
    <div class="form-column">
    <table class="table-striped table-scrolling" data-reckoner-line-table>
        <thead>
            <tr>
                <th scope="col">#</th>
                <th scope="col"><?= t('Expression') ?></th>
                <th scope="col"><?= t('Result') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($lines as $line): ?>
                <tr>
                    <th scope="row"><?= (int) $line['n'] ?></th>
                    <td data-reckoner-source="<?= $escape(json_encode($line['expression'], JSON_THROW_ON_ERROR)) ?>">
                        <?php if ($line['kind'] === 'note'): ?>
                            <em><?= $escape($line['expression']) ?></em>
                        <?php else: ?>
                            <?= $escape($line['expression']) ?>
                        <?php endif ?>
                    </td>
                    <td>
                        <output><?= $escape($line['kind'] === 'error' ? $line['error'] : $line['text']) ?></output>
                        <div class="reckoner-sub"><?= $escape($line['sub']) ?></div>
                    </td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    </div>
    </div>

    <?php if ($editable): ?>
            <div class="reckoner-actions">
                <button type="button" class="btn" data-reckoner-add-line hidden><?= t('New line') ?></button>
                <button type="submit" class="btn btn-primary"><?= t('Save sheet') ?></button>
                <span role="status" data-reckoner-sheet-status></span>
            </div>
        </form>
    <?php endif ?>

    <div class="reckoner-actions">
        <a class="btn" href="<?= $this->url->href('SheetController', 'markdown', $params) ?>" data-reckoner-copy-markdown><?= t('Copy as Markdown') ?></a>
        <?php if ($editable): ?>
            <?= $this->url->link(t('Rename'), 'SheetController', 'rename', $params, false, 'btn') ?>
            <?= $this->url->link(t('Delete'), 'SheetController', 'confirm', $params, false, 'btn') ?>
        <?php endif ?>
        <span role="status" data-reckoner-markdown-status></span>
    </div>
</section>
