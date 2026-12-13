<?php if ($this->user->hasAccess('ShelfController', 'index')): ?>
<li><?= $this->url->icon('bookmark', t('Shelf'), 'ShelfController', 'index', ['plugin'=>'Shelf']) ?></li>
<?php endif ?>
