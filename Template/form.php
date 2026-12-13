<?php
// $item: the saved entry when editing. $values and $errors: a rejected submit to show again.
$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$editing = isset($item);
$values = $values ?? ($editing ? ['title'=>$item['title'], 'notes'=>$item['notes'], 'tags'=>implode(', ', $item['tags'])] : []);
$errors = $errors ?? [];
$revision = $revision ?? ($item['revision'] ?? 0);
$prefix = $editing ? 'shelf-'.(int)$item['id'] : 'shelf-new';
$invalid = static fn ($key) => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="'.$prefix.'-'.$key.'-error"' : '';
$message = static fn ($key) => isset($errors[$key])
    ? '<small class="shelf-error" id="'.$prefix.'-'.$key.'-error">'.$e($errors[$key]).'</small>' : '';
?>
<form class="shelf-form" method="post" action="<?= $this->url->href('ShelfController','update',$params) ?>">
    <?= $this->form->csrf() ?>
    <?php if (isset($errors['stale']) || isset($errors['form'])): ?>
        <p class="shelf-span shelf-error" role="alert"><?= $e($errors['stale'] ?? $errors['form']) ?></p>
    <?php endif ?>
    <?php if ($editing): ?>
        <input type="hidden" name="bookmark" value="<?= (int)$item['id'] ?>">
        <input type="hidden" name="revision" value="<?= (int)$revision ?>">
    <?php else: ?>
        <label>URL
            <input type="url" name="url" required maxlength="2048" placeholder="https://example.org" value="<?= $e($values['url'] ?? '') ?>"<?= $invalid('url') ?>>
            <?= $message('url') ?>
        </label>
    <?php endif ?>
    <label>Title
        <input type="text" name="title" required maxlength="200" value="<?= $e($values['title'] ?? '') ?>"<?= $invalid('title') ?>>
        <?= $message('title') ?>
    </label>
    <label>Tags <small>Separate with commas</small>
        <input type="text" name="tags" maxlength="600" value="<?= $e($values['tags'] ?? '') ?>"<?= $invalid('tags') ?>>
        <?= $message('tags') ?>
    </label>
    <label>Notes
        <textarea name="notes" maxlength="4000" rows="2"<?= $invalid('notes') ?>><?= $e($values['notes'] ?? '') ?></textarea>
        <?= $message('notes') ?>
    </label>
    <div class="shelf-line shelf-span">
        <button class="btn btn-blue" name="operation" value="<?= $editing ? 'edit' : 'save' ?>"><?= $editing ? 'Save changes' : 'Save link' ?></button>
        <small>Shared with this project</small>
    </div>
</form>
