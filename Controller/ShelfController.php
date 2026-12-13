<?php
namespace Kanboard\Plugin\Shelf\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\Shelf\Model\Bookmarks;

final class ShelfController extends BaseController
{
    private function filters(): array
    {
        $param = function (string $key, int $limit): string {
            $value = $this->request->getStringParam($key);
            return is_string($value) ? mb_substr(trim($value), 0, $limit) : '';
        };
        $state = $param('state', 8);
        return [
            'q'=>$param('q', 200), 'tag'=>$param('tag', 40),
            'state'=>in_array($state, Bookmarks::STATES, true) ? $state : 'all',
            'offset'=>min(2147483647, $this->request->getIntegerParam('offset')),
            'link_id'=>$this->request->getIntegerParam('link_id'),
            'choose'=>$this->request->getIntegerParam('choose'),
            'references'=>$this->request->getIntegerParam('references'),
        ];
    }

    public function index(): void
    {
        $this->library();
    }

    private function library(array $draft = []): void
    {
        $model = $this->shelfBookmarks;
        $projects = $model->projects();
        $project = $this->request->getIntegerParam('project_id', (int)array_key_first($projects));
        if ($project && (!isset($projects[$project]) || !$model->allowed($project))) {
            throw new AccessForbiddenException();
        }
        $filters = $this->filters();
        $taskId = $filters['choose'] ?: $filters['references'];
        $task = $taskId ? $model->task($project, $taskId) : [];
        $canEdit = $model->allowed($project, 'edit');
        $canDelete = $model->allowed($project, 'delete');
        if ($taskId && (!$task || ($filters['choose'] && !$canEdit))) {
            throw new AccessForbiddenException();
        }
        $rows = $model->page($project, $filters['q'], $filters['tag'], $filters['state'],
            $filters['offset'], $filters['references'], $filters['link_id'], $more);
        if ($filters['link_id'] && !$rows) {
            throw new PageNotFoundException();
        }
        $title = t('Shelf');
        $this->response->html($this->helper->layout->app('Shelf:index', compact(
            'title','projects','project','task','filters','canEdit','canDelete','rows','draft','more'
        )));
    }

    public function update(): void
    {
        $model = $this->shelfBookmarks;
        $project = $this->request->getIntegerParam('project_id');
        $field = function (string $key): string {
            $value = $this->request->getRawValue($key);
            return is_string($value) ? $value : '';
        };
        $action = $field('operation');
        if (!$this->request->isPost() || !$model->allowed($project, $action)) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $task = $this->request->getIntegerParam('target_task');
        if ($task && !$model->task($project, $task)) {
            throw new AccessForbiddenException();
        }
        $id = (int)$field('bookmark');
        $data = [];
        foreach (['url','title','notes','tags'] as $key) {
            $data[$key] = $field($key);
        }
        $duplicate = false;
        if ($action === 'save') {
            $id = $model->save($project, $data, $task, $duplicate);
            $ok = $id > 0;
        } else {
            $ok = $model->change($project, $id, $action, $task, (int)$field('revision'), $data);
        }
        if (!$ok && $action === 'save') {
            $this->library($data);
            return;
        }
        if (!$ok) {
            $this->flash->failure(t('No changes saved. Check your fields and reload the link.'));
        } elseif ($duplicate) {
            $this->flash->success(t('Already on Shelf. Kept the original title, notes and tags.'));
        }
        if ($task && in_array($action, ['save','attach','detach'], true)) {
            $this->response->redirect($this->helper->url->to('TaskViewController','show', [
                'project_id'=>$project, 'task_id'=>$task,
            ], 'shelf-task'));
            return;
        }
        $params = ['plugin'=>'Shelf','project_id'=>$project];
        if (!in_array($action, ['save','delete','edit'], true)) {
            $params += array_filter($this->filters(), static fn ($value) => $value !== '' && $value !== 0);
        }
        $anchor = $ok && $action !== 'delete' ? 'shelf-'.$id : '';
        $this->response->redirect($this->helper->url->to('ShelfController','index',$params,$anchor));
    }
}
