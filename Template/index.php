<?php
$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = ['plugin'=>'Shelf', 'project_id'=>$project];
$context = $base + array_filter(array_intersect_key($filters, array_flip(['choose','references'])));
$href = fn ($extra = []) => $this->url->href('ShelfController', 'index', $extra + $context);
$params = $context + ['target_task'=>$filters['choose']];
$empty = !$rows && !$filters['q'] && !$filters['tag'] && $filters['state']==='all' && !$filters['offset'];
?>
<div class="shelf shelf-library">
    <div class="shelf-line shelf-heading">
        <h1><i class="fa fa-bookmark" aria-hidden="true"></i> Shelf</h1>
        <?php if (count($projects) > 1): ?>
            <details class="shelf-project"><summary><?= $e($projects[$project] ?? 'Choose project') ?></summary>
            <?php foreach ($projects as $pid=>$name): ?>
                <a href="<?= $this->url->href('ShelfController','index',['plugin'=>'Shelf','project_id'=>$pid]) ?>"><?= $e($name) ?></a>
            <?php endforeach ?>
            </details>
        <?php else: ?>
            <strong><?= $e($projects[$project] ?? '') ?></strong>
        <?php endif ?>
    </div>
    <?php if (!$project): ?>
        <p>Join an active project to see its reading list.</p>
    <?php else: ?>
        <?php if ($task): ?>
            <p><?= $filters['choose'] ? 'Choose a reference for' : 'References for' ?>
                <a href="<?= $this->url->href('TaskViewController','show',['task_id'=>$task['id'],'project_id'=>$project]) ?>">#<?= (int)$task['id'] ?> <?= $e($task['title']) ?></a>
            </p>
        <?php endif ?>
        <?php if ($filters['link_id']): ?>
            <a href="<?= $href() ?>">← All links</a>
        <?php else: ?>
            <?php if ($canEdit && !$filters['references']): ?>
                <details class="shelf-new" <?= $empty || $draft ? 'open' : '' ?>>
                    <summary>Add a link</summary>
                    <?php if ($draft): ?>
                        <p role="alert">Enter an HTTP or HTTPS address without login details, a title and tags of up to 40 characters each.</p>
                    <?php endif ?>
                    <?= $this->render('Shelf:form', compact('params','draft')) ?>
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
            <?= $this->render('Shelf:results',compact('filters','context','rows','canEdit','canDelete','more')) ?>
        </div>
    <?php endif ?>
</div>
