<?php
use Kanboard\Plugin\Shelf\Model\Bookmarks;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$active = array_filter($filters, static fn ($v) => $v !== '' && $v !== 0);
$href = fn ($extra) => $this->url->href('ShelfController', 'index', $extra + $context);
$params = $context + $active;
$update = $this->url->href('ShelfController', 'update', $params);
$offset = $filters['offset'];
?>
<?php if (!$filters['link_id']): ?>
    <nav class="shelf-line shelf-filters" aria-label="Reading status">
        <?php foreach (Bookmarks::STATES as $state): ?>
            <a data-state="<?= $state ?>" aria-current="<?= $filters['state']===$state ? 'page' : 'false' ?>"
               href="<?= $href(['state'=>$state,'offset'=>0] + $active) ?>"><?= ucfirst($state) ?></a>
        <?php endforeach ?>
        <?php if ($filters['tag'] !== ''): ?>
            <a class="shelf-tag" href="<?= $href(['tag'=>'','offset'=>0]+$active) ?>"><?= $e($filters['tag']) ?> ×</a>
        <?php endif ?>
        <?php if ($filters['q']!=='' || $filters['tag']!=='' || $filters['state']!=='all'): ?>
            <a class="shelf-clear" href="<?= $href([]) ?>">Clear filters</a>
        <?php endif ?>
    </nav>
<?php endif ?>
<?php if (!$rows): ?>
    <p class="shelf-empty"><?= $filters['q']!=='' || $filters['tag']!=='' || $filters['state']!=='all' || $offset
        ? 'No links match these filters.' : 'No links saved here yet.' ?></p>
<?php endif ?>
<?php foreach ($rows as $item): ?>
    <article class="shelf-entry" id="shelf-<?= $item['id'] ?>">
        <div class="shelf-line shelf-between">
            <span class="shelf-source"><i class="fa <?= $item['read'] ? 'fa-check' : 'fa-circle' ?>" aria-hidden="true"></i>
                <?= $item['read'] ? 'Read' : 'Unread' ?> · <?= $e(parse_url($item['url'], PHP_URL_HOST)) ?>
            </span>
            <form method="post" action="<?= $update ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="bookmark" value="<?= $item['id'] ?>">
                <button class="btn" name="operation" value="<?= $item['read'] ? 'unread' : 'read' ?>"><?= $item['read'] ? 'Mark unread' : 'Mark read' ?></button>
            </form>
        </div>
        <h2><a class="shelf-external" href="<?= $e($item['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($item['title']) ?> <i class="fa fa-external-link" aria-hidden="true"></i></a></h2>
        <?php if ($item['notes'] !== ''): ?><p class="shelf-notes"><?= $e($item['notes']) ?></p><?php endif ?>
        <div class="shelf-line shelf-meta">
            <?php foreach ($item['tags'] as $tag): ?>
                <a class="shelf-tag" href="<?= $href(['tag'=>$tag,'offset'=>0,'link_id'=>0] + $active) ?>"><?= $e($tag) ?></a>
            <?php endforeach ?>
            <?php foreach ($item['tasks'] as $ref): ?>
                <a class="shelf-backlink" href="<?= $this->url->href('TaskViewController','show',[
                    'task_id'=>$ref['id'], 'project_id'=>$context['project_id'],
                ],false,'shelf-task') ?>">#<?= $ref['id'] ?> <?= $e($ref['title']) ?></a>
            <?php endforeach ?>
        </div>
        <?php if ($filters['choose'] && $canEdit): ?>
            <?php if (in_array($filters['choose'],array_column($item['tasks'],'id'),true)): ?>
                <small>Already attached</small>
            <?php else: ?>
                <form method="post" action="<?= $this->url->href('ShelfController','update',$context + ['target_task'=>$filters['choose']]) ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="bookmark" value="<?= $item['id'] ?>">
                    <button class="btn btn-blue" name="operation" value="attach">Attach to #<?= $filters['choose'] ?></button>
                </form>
            <?php endif ?>
        <?php elseif ($filters['references'] && $canEdit): ?>
            <form method="post" action="<?= $this->url->href('ShelfController','update',$context + ['target_task'=>$filters['references']]) ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="bookmark" value="<?= $item['id'] ?>">
                <button class="btn" name="operation" value="detach">Detach from #<?= $filters['references'] ?></button>
            </form>
        <?php elseif ($canEdit): ?>
            <?php $rejected = ($edit['id'] ?? 0) === $item['id'] ? $edit : null ?>
            <details class="shelf-edit" <?= $rejected ? 'open' : '' ?>>
                <summary>Edit link</summary>
                <small><?= $e($item['url']) ?></small>
                <?= $this->render('Shelf:form', ['params'=>$params, 'item'=>$item] + ($rejected ? [
                    'values'=>$rejected['values'], 'errors'=>$rejected['errors'],
                    'revision'=>$rejected['revision'] ?? $item['revision'],
                ] : [])) ?>
                <?php if ($canDelete): ?>
                    <details class="shelf-delete">
                        <summary>Delete link</summary>
                        <form method="post" action="<?= $update ?>">
                            <?= $this->form->csrf() ?>
                            <input type="hidden" name="bookmark" value="<?= $item['id'] ?>">
                            <input type="hidden" name="revision" value="<?= $item['revision'] ?>">
                            <p>This removes the link and all its task references for everyone in the project.</p>
                            <button class="btn btn-red" name="operation" value="delete">Delete permanently</button>
                        </form>
                    </details>
                <?php endif ?>
            </details>
        <?php endif ?>
    </article>
<?php endforeach ?>
<nav class="shelf-line" aria-label="Link pages">
    <?php if ($offset > 0): ?>
        <a href="<?= $href(['offset'=>max(0,$offset-Bookmarks::PAGE_SIZE)]+$active) ?>">← Newer links</a>
    <?php endif ?>
    <?php if ($more): ?>
        <a href="<?= $href(['offset'=>$offset+Bookmarks::PAGE_SIZE]+$active) ?>">Older links →</a>
    <?php endif ?>
</nav>
