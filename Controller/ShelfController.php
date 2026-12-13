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

    /**
     * @param array $draft  a rejected new link: ['values'=>..., 'errors'=>...]
     * @param array $edit   a rejected edit: ['id'=>..., 'values'=>..., 'errors'=>..., 'revision'=>?int]
     */
    private function library(array $draft = [], array $edit = []): void
    {
        $model = $this->shelfBookmarks;
        $projects = $model->projects();
        $projectId = $this->request->getIntegerParam('project_id', (int)array_key_first($projects));
        if ($projectId && (!isset($projects[$projectId]) || !$model->allowed($projectId))) {
            throw new AccessForbiddenException();
        }
        $filters = $this->filters();
        $taskId = $filters['choose'] ?: $filters['references'];
        $taskRef = $taskId ? $model->task($projectId, $taskId) : [];
        $canEdit = $model->allowed($projectId, 'edit');
        $canDelete = $model->allowed($projectId, 'delete');
        if ($taskId && (!$taskRef || ($filters['choose'] && !$canEdit))) {
            throw new AccessForbiddenException();
        }
        $rows = $this->rows($projectId, $filters, $more);
        // A rejected edit must stay on screen: open the entry on its own if this view no longer lists it.
        if ($edit && !$filters['link_id'] && !in_array($edit['id'], array_column($rows, 'id'), true)) {
            $filters['link_id'] = $edit['id'];
            $rows = $this->rows($projectId, $filters, $more);
        }
        if ($filters['link_id'] && !$rows) {
            throw new PageNotFoundException();
        }
        $title = t('Shelf');
        // The layout reads $project and $task as core arrays, so pass these under other names.
        $this->response->html($this->helper->layout->app('Shelf:index', compact(
            'title','projects','projectId','taskRef','filters','canEdit','canDelete','rows','draft','edit','more'
        )));
    }

    /** One entry ignores the list filters, which stay in the URL for the way back. */
    private function rows(int $project, array $filters, ?bool &$more): array
    {
        $model = $this->shelfBookmarks;
        return $filters['link_id']
            ? $model->page($project, task: $filters['references'], id: $filters['link_id'], more: $more)
            : $model->page($project, $filters['q'], $filters['tag'], $filters['state'], $filters['offset'],
                $filters['references'], 0, $more);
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
        $revision = (int)$field('revision');
        $data = [];
        foreach (['url','title','notes','tags'] as $key) {
            $data[$key] = $field($key);
        }
        $duplicate = false;
        $errors = [];
        if ($action === 'save') {
            $id = $model->save($project, $data, $task, $duplicate, $errors);
            $ok = $id > 0;
        } else {
            $ok = $model->change($project, $id, $action, $task, $revision, $data, $errors);
        }
        if (!$ok && $action === 'save') {
            $this->library(['values'=>$data, 'errors'=>$errors]);
            return;
        }
        if (!$ok && $action === 'edit' && !isset($errors['missing'])) {
            $this->library([], ['id'=>$id, 'values'=>$data, 'errors'=>$errors, 'revision'=>isset($errors['stale']) ? null : $revision]);
            return;
        }
        if (!$ok) {
            $this->flash->failure(t(reset($errors) ?: 'No changes saved. Reload the page and try again.'));
        } elseif ($duplicate) {
            $this->flash->success(t('Already on Shelf. Kept the original title, notes and tags.'));
        }
        $filters = $this->filters();
        // Only the task panel and the chooser it opens return to the task.
        if ($task && $filters['choose'] === $task && in_array($action, ['save','attach','detach'], true)) {
            $this->response->redirect($this->helper->url->to('TaskViewController','show', [
                'project_id'=>$project, 'task_id'=>$task,
            ], 'shelf-task'));
            return;
        }
        // Return to the same filters and page. If a saved or edited entry would not be listed there, open it on its own.
        $params = ['plugin'=>'Shelf','project_id'=>$project]
            + array_filter($filters, static fn ($value) => $value !== '' && $value !== 0 && $value !== 'all');
        $gone = ($ok && in_array($action, ['delete','detach'], true)) || isset($errors['missing']);
        if ($gone) {
            unset($params['link_id']);
        }
        if ($id && !$gone && in_array($action, ['save','edit'], true) && empty($params['link_id'])
            && !in_array($id, array_column($this->rows($project, $this->filters(), $more), 'id'), true)) {
            $params['link_id'] = $id;
        }
        $this->response->redirect($this->helper->url->to('ShelfController','index',$params,$id && !$gone ? 'shelf-'.$id : ''));
    }
}
