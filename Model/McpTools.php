<?php
namespace Kanboard\Plugin\Shelf\Model;

/** The handlers behind mcp-tools.json. Every call checks the caller's role in the project, as the Shelf page does. */
final class McpTools extends McpBase
{
    private const TASKS = 50;

    public function handlers(): array
    {
        return [
            'listLinks' => $this->listLinks(...),
            'getLink' => $this->getLink(...),
            'saveLink' => $this->saveLink(...),
            'updateLink' => $this->updateLink(...),
            'markRead' => fn (array $args) => $this->change($args, 'read'),
            'markUnread' => fn (array $args) => $this->change($args, 'unread'),
            'attachTask' => fn (array $args) => $this->change($args, 'attach'),
            'detachTask' => fn (array $args) => $this->change($args, 'detach'),
        ];
    }

    private function listLinks(array $args): array
    {
        $project = $this->project($args);
        $this->page([], $args); // Refuses a bad limit or offset. The model reads the page itself.
        [$limit, $offset] = [$args['limit'] ?? 25, $args['offset'] ?? 0];
        $rows = $this->shelfBookmarks->page($project, $args['query'] ?? '', $args['tag'] ?? '', $args['state'] ?? 'all',
            $offset, $this->task($project, $args), 0, $more, $limit);
        return ['items' => array_map(static fn ($row) => self::clip(self::row($row)), $rows), 'next_offset' => $more ? $offset + $limit : null];
    }

    private function getLink(array $args): array
    {
        return ['item' => $this->link($this->project($args), $args['link_id'])];
    }

    private function saveLink(array $args): array
    {
        $project = $this->project($args, 'save');
        $known = false;
        $errors = [];
        $id = $this->shelfBookmarks->save($project, $args, $this->task($project, $args), $known, $errors);
        $this->check($errors);
        return ['item' => $this->link($project, $id), 'created' => !$known];
    }

    private function updateLink(array $args): array
    {
        $project = $this->project($args, 'edit');
        $link = $this->link($project, $args['link_id']);
        $errors = [];
        $data = $args + ['tags' => implode(',', $link['tags'])] + $link;
        if (!$this->shelfBookmarks->change($project, $link['id'], 'edit', 0, $args['revision'], $data, $errors)) {
            if (isset($errors['stale'])) {
                $this->refuse('The link has changed since that revision, so nothing was saved. Read it again first.');
            }
            $this->check($errors);
        }
        return ['item' => $this->link($project, $link['id'])];
    }

    private function change(array $args, string $action): array
    {
        $project = $this->project($args, $action);
        if (!$this->shelfBookmarks->change($project, $args['link_id'], $action, $this->task($project, $args))) {
            $this->deny();
        }
        return ['item' => $this->link($project, $args['link_id'])];
    }

    /** The project's id, once the caller may do $action in it. */
    private function project(array $args, string $action = 'view'): int
    {
        $this->caller();
        return $this->shelfBookmarks->allowed($args['project_id'], $action) ? $args['project_id'] : $this->deny();
    }

    /** The task_id argument, once it is a task of this project, or 0 without one. */
    private function task(int $project, array $args): int
    {
        return isset($args['task_id']) ? (int) ($this->shelfBookmarks->task($project, $args['task_id'])['id'] ?? $this->deny()) : 0;
    }

    private function link(int $project, int $id): array
    {
        return self::row($this->shelfBookmarks->page($project, id: $id)[0] ?? $this->deny());
    }

    private static function row(array $row): array
    {
        if (count($row['tasks']) > self::TASKS) {
            $row['tasks'] = array_slice($row['tasks'], 0, self::TASKS);
            $row['truncated'] = true;
        }
        return $row;
    }
}
