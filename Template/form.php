<?php
$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$editing = isset($item);
$values = $editing ? $item : ($draft ?? []);
$tags = $editing ? implode(', ', $item['tags']) : ($values['tags'] ?? '');
?>
<form class="shelf-form" method="post" action="<?= $this->url->href('ShelfController','update',$params) ?>">
    <?= $this->form->csrf() ?>
    <?php if ($editing): ?>
        <input type="hidden" name="bookmark" value="<?= $item['id'] ?>">
        <input type="hidden" name="revision" value="<?= $item['revision'] ?>">
    <?php else: ?>
        <label>URL
            <input type="url" name="url" required maxlength="2048" placeholder="https://example.org" value="<?= $e($values['url'] ?? '') ?>">
        </label>
    <?php endif ?>
    <label>Title
        <input type="text" name="title" required maxlength="200" value="<?= $e($values['title'] ?? '') ?>">
    </label>
    <label>Tags <small>Separate with commas</small>
        <input type="text" name="tags" maxlength="600" value="<?= $e($tags) ?>">
    </label>
    <label>Notes
        <textarea name="notes" maxlength="4000" rows="2"><?= $e($values['notes'] ?? '') ?></textarea>
    </label>
    <div class="shelf-line shelf-span">
        <button class="btn btn-blue" name="operation" value="<?= $editing ? 'edit' : 'save' ?>"><?= $editing ? 'Save changes' : 'Save link' ?></button>
        <small>Shared with this project</small>
    </div>
</form>
