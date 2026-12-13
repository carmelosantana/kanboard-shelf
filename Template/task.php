<?php
$model = $this->app->shelfBookmarks;
$pid = (int)$project['id'];
$tid = (int)$task['id'];
if (!$model->task($pid, $tid)) {
    return;
}
$base = ['plugin'=>'Shelf','project_id'=>$pid];
$params = $base + ['target_task'=>$tid, 'choose'=>$tid];
$canEdit = $model->allowed($pid, 'edit');
$links = $model->page($pid, task:$tid, more:$more);
?>
<section id="shelf-task" class="shelf shelf-task">
    <div class="shelf-line">
        <a class="shelf-open" href="<?= $this->url->href('ShelfController','index',$base) ?>"><i class="fa fa-bookmark" aria-hidden="true"></i> Shelf</a>
        <?php if ($canEdit): ?>
            <a class="shelf-choose" href="<?= $this->url->href('ShelfController','index',$base + ['choose'=>$tid]) ?>">Choose saved link</a>
        <?php endif ?>
    </div>
    <?php if ($canEdit): ?>
        <details class="shelf-new">
            <summary>Add a link</summary>
            <?= $this->render('Shelf:form',compact('params')) ?>
        </details>
    <?php endif ?>
    <?php foreach ($links as $link): ?>
        <div class="shelf-reference shelf-line">
            <a class="shelf-external" href="<?= htmlspecialchars($link['url'], ENT_QUOTES, 'UTF-8') ?>" rel="noopener noreferrer" target="_blank"><?= htmlspecialchars($link['title'], ENT_QUOTES, 'UTF-8') ?> <i class="fa fa-external-link" aria-hidden="true"></i></a>
            <small><?= $this->text->e(parse_url($link['url'], PHP_URL_HOST)) ?></small>
            <?php if ($canEdit): ?>
                <form method="post" action="<?= $this->url->href('ShelfController','update',$params) ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="bookmark" value="<?= $link['id'] ?>">
                    <button class="btn" name="operation" value="detach">Detach</button>
                </form>
            <?php endif ?>
        </div>
    <?php endforeach ?>
    <?php if ($more): ?>
        <a href="<?= $this->url->href('ShelfController','index',$base + ['references'=>$tid]) ?>">Browse all references</a>
    <?php endif ?>
</section>
