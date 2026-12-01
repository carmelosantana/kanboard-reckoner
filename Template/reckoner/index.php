<?php

use Kanboard\Plugin\Reckoner\Model\Limits;

$harbor = $this->helper->reckoner->harbor();
$card = $harbor ? 'data-slot="float"' : 'class="panel"';
$plugin = ['plugin' => 'Reckoner'];
$examples = ['1:45 + 0:50', 'today + 10wd', '1240 + 18%', '5 mi to km', '72 f to c'];
$keys = ['7', '8', '9', '÷', '4', '5', '6', '×', '1', '2', '3', '−', '0', '.', '%', '+', '(', ')', '⌫', '='];
ob_start();
?>
<div class="reckoner-grid"
     data-reckoner-evaluate="<?= $this->url->href('ReckonerController', 'evaluate', $plugin) ?>"
     data-reckoner-save="<?= $this->url->href('ReckonerController', 'saveTape', $plugin) ?>"
     data-reckoner-csrf="<?= $this->text->e($csrfToken) ?>"
     data-reckoner-request-error="<?= $this->text->e(t('The request failed. Try again.')) ?>"
     data-reckoner-copy-error="<?= $this->text->e(t('Could not copy the result.')) ?>"
     data-reckoner-copied="<?= $this->text->e(t('Result copied.')) ?>">
    <div class="reckoner-main">
        <section <?= $card ?>>
            <form data-reckoner-calculate>
                <label for="reckoner-expression"><?= t('Expression') ?></label>
                <input type="text" id="reckoner-expression" autocomplete="off" spellcheck="false">
                <div class="reckoner-result" aria-live="polite">
                    <output for="reckoner-expression" data-reckoner-result></output>
                    <div class="reckoner-sub" data-reckoner-sub></div>
                </div>
                <div class="reckoner-actions">
                    <button type="button" class="btn" data-reckoner-copy disabled><?= t('Copy result') ?></button>
                    <button type="submit" class="btn btn-primary"><?= t('Add to tape') ?></button>
                </div>
                <p role="status" data-reckoner-copy-status></p>
            </form>
        </section>
        <div <?= $card ?> <?= $harbor ? 'data-kind="pill"' : '' ?>>
            <div class="reckoner-actions">
                <span><?= t('Try') ?></span>
                <?php foreach ($examples as $example): ?>
                    <button type="button" class="btn" data-reckoner-example="<?= $this->text->e($example) ?>">
                        <?= $this->text->e($example) ?>
                    </button>
                <?php endforeach ?>
            </div>
        </div>
        <section <?= $card ?>>
            <details data-reckoner-keypad>
                <summary><?= t('Keypad') ?></summary>
                <div class="reckoner-keys">
                    <?php foreach ($keys as $key): ?>
                        <button type="button" class="btn" data-reckoner-key="<?= $this->text->e($key) ?>"
                            <?php if ($key === '⌫'): ?>aria-label="<?= $this->text->e(t('Backspace')) ?>"<?php endif ?>>
                            <?= $this->text->e($key) ?>
                        </button>
                    <?php endforeach ?>
                </div>
            </details>
        </section>
    </div>
    <aside <?= $card ?>>
        <h2><?= t('Tape') ?></h2>
        <p data-reckoner-empty><?= t('Add a result to start your tape.') ?></p>
        <ol class="reckoner-tape" data-reckoner-tape></ol>
        <details data-reckoner-save-options hidden>
            <summary><?= t('Save tape as sheet…') ?></summary>
            <form data-reckoner-save-form>
                <label for="reckoner-title"><?= t('Sheet title') ?></label>
                <input type="text" id="reckoner-title" name="title" maxlength="<?= Limits::TITLE_MAX_CHARS ?>" required>
                <label for="reckoner-owner"><?= t('Save to') ?></label>
                <select id="reckoner-owner" name="owner">
                    <option value="task_id"><?= t('Task') ?></option>
                    <option value="project_id"><?= t('Project') ?></option>
                </select>
                <label for="reckoner-owner-id"><?= t('Task or project ID') ?></label>
                <input type="number" id="reckoner-owner-id" name="owner_id" min="1" step="1" required>
                <div class="reckoner-actions">
                    <button type="submit" class="btn btn-primary"><?= t('Save sheet') ?></button>
                    <a data-reckoner-saved-sheet hidden><?= t('Open sheet') ?></a>
                </div>
                <p role="status" data-reckoner-save-status></p>
            </form>
        </details>
    </aside>
</div>
<?php $content = ob_get_clean() ?>
<?= $harbor ? $this->kit->stage($content) : $content ?>
