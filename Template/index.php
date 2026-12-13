<?php
$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = ['plugin'=>'Shelf', 'project_id'=>$projectId];
$context = $base + array_filter(array_intersect_key($filters, array_flip(['choose','references'])));
$href = fn ($extra = []) => $this->url->href('ShelfController', 'index', $extra + $context);
// The list position a save or "All links" returns to.
$position = array_filter(array_intersect_key($filters, array_flip(['q','tag','state','offset'])),
    static fn ($v) => $v !== '' && $v !== 0 && $v !== 'all');
$params = $context + $position + ['target_task'=>$filters['choose']];
$empty = !$rows && !$filters['q'] && !$filters['tag'] && $filters['state']==='all' && !$filters['offset'];
?>
<div class="shelf shelf-library">
    <div class="shelf-line shelf-heading">
        <h1><i class="fa fa-bookmark" aria-hidden="true"></i> Shelf</h1>
        <?php if (count($projects) > 1): ?>
            <details class="shelf-project"><summary><?= $e($projects[$projectId] ?? 'Choose project') ?></summary>
            <?php foreach ($projects as $pid=>$name): ?>
                <a href="<?= $this->url->href('ShelfController','index',['plugin'=>'Shelf','project_id'=>$pid]) ?>"><?= $e($name) ?></a>
            <?php endforeach ?>
            </details>
        <?php else: ?>
            <strong><?= $e($projects[$projectId] ?? '') ?></strong>
        <?php endif ?>
    </div>
    <?php if (!$projectId): ?>
        <p>Join an active project to see its reading list.</p>
    <?php else: ?>
        <?php if ($taskRef): ?>
            <p><?= $filters['choose'] ? 'Choose a reference for' : 'References for' ?>
                <a href="<?= $this->url->href('TaskViewController','show',['task_id'=>$taskRef['id'],'project_id'=>$projectId]) ?>">#<?= (int)$taskRef['id'] ?> <?= $e($taskRef['title']) ?></a>
            </p>
        <?php endif ?>
        <?php if ($filters['link_id']): ?>
            <a href="<?= $href($position) ?>">← All links</a>
        <?php else: ?>
            <?php if ($canEdit && !$filters['references']): ?>
                <details class="shelf-new" <?= $empty || $draft ? 'open' : '' ?>>
                    <summary>Add a link</summary>
                    <?php if ($draft): ?>
                        <p role="alert">Link not saved. Check the marked fields.</p>
                    <?php endif ?>
                    <?= $this->render('Shelf:form', ['params'=>$params, 'values'=>$draft['values'] ?? [], 'errors'=>$draft['errors'] ?? []]) ?>
                </details>
            <?php endif ?>
            <form class="shelf-search shelf-line" method="get" action="<?= $e($this->url->dir()) ?>">
                <?php foreach ($context + ['controller'=>'ShelfController','action'=>'index','state'=>$filters['state'],'tag'=>$filters['tag']] as $key=>$value): ?>
                    <input type="hidden" name="<?= $key ?>" value="<?= $e($value) ?>">
                <?php endforeach ?>
                <input type="search" name="q" aria-label="Search links" maxlength="200" placeholder="Search links, tags and notes" value="<?= $e($filters['q']) ?>">
                <button class="btn">Search</button>
            </form>
        <?php endif ?>
        <div class="shelf-results" aria-live="polite">
            <?= $this->render('Shelf:results',compact('filters','context','rows','canEdit','canDelete','more','edit')) ?>
        </div>
    <?php endif ?>
</div>
