<?php
namespace Kanboard\Plugin\Shelf\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use PDO;
use PDOStatement;

final class Bookmarks extends Base
{
    public const PAGE_SIZE = 30;
    public const STATES = ['all', 'unread', 'read'];

    public function projects(): array
    {
        $user = (int)$this->userSession->getId();
        return $user && $this->userModel->isActive($user)
            ? $this->projectUserRoleModel->getActiveProjectsByUser($user) : [];
    }

    public function allowed(int $project, string $action = 'view'): bool
    {
        $user = (int)$this->userSession->getId();
        if ($project < 1 || !$user || !$this->userModel->isActive($user)
            || empty($this->projectModel->getById($project)['is_active'])) {
            return false;
        }
        $role = $this->projectUserRoleModel->getUserRole($project, $user);
        return match ($action) {
            'view', 'read', 'unread' => !empty($role),
            'save', 'edit', 'attach', 'detach' => in_array($role, [Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true),
            'delete' => $role === Role::PROJECT_MANAGER,
            default => false,
        };
    }

    public static function url(string $value): ?string
    {
        $url = trim($value);
        if (strlen($url) > 2048 || str_contains($url, '\\') || !filter_var($url, FILTER_VALIDATE_URL)
            || !preg_match('~^https?://[^/?#]+~i', $url, $match) || parse_url($url, PHP_URL_USER) !== null) {
            return null;
        }
        return strtolower($match[0]).substr($url, strlen($match[0]));
    }

    private function metadata(array $data, string $url): ?array
    {
        $title = trim($data['title'] ?? '');
        $notes = trim($data['notes'] ?? '');
        $raw = $data['tags'] ?? '';
        if ($title === '' || mb_strlen($title) > 200 || mb_strlen($notes) > 4000 || mb_strlen($raw) > 600
            || !mb_check_encoding([$title, $notes, $raw]) || str_contains($title.$notes.$raw, "\0")) {
            return null;
        }
        $tags = [];
        foreach (explode(',', mb_strtolower($raw)) as $tag) {
            $tag = trim($tag);
            if (mb_strlen($tag) > 40 || preg_match('/[\r\n]/', $tag)) {
                return null;
            }
            if ($tag !== '' && !in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }
        // Comma boundaries let the exact-tag filter distinguish "art" and "cart".
        $list = ','.implode(',', $tags).',';
        return [$title, $notes, $list, mb_strtolower(implode("\n", [$title, $url, $notes, $list]))];
    }

    private function run(string $sql, array $args): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    // Only duplicate keys are a no-op. Foreign key failures must abort the transaction.
    private function insertOnce(string $sql, array $args, string $column): bool
    {
        $suffix = DB_DRIVER === 'mysql' ? " ON DUPLICATE KEY UPDATE $column=$column" : ' ON CONFLICT DO NOTHING';
        return $this->run($sql.$suffix, $args)->rowCount() === 1;
    }

    public function task(int $project, int $task): array
    {
        if ($task < 1 || !$this->allowed($project)) {
            return [];
        }
        return $this->db->table('tasks')->columns('id','title')->eq('id',$task)->eq('project_id',$project)->findOne() ?: [];
    }

    public function save(int $project, array $data, int $task = 0, bool &$duplicate = false): int
    {
        $url = self::url($data['url'] ?? '');
        if (!$this->allowed($project, 'save') || !$url || !($fields = $this->metadata($data, $url))
            || ($task && !$this->task($project, $task))) {
            return 0;
        }
        $hash = hash('sha256', $url);
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            // Write first so a competing insert is visible even under MySQL repeatable read.
            $duplicate = !$this->insertOnce('INSERT INTO shelf_links (project_id,url_hash,url,title,notes,tags,search_text)
                VALUES (?,?,?,?,?,?,?)', [$project, $hash, $url, ...$fields], 'id');
            $id = (int)$this->run('SELECT id FROM shelf_links WHERE project_id=? AND url_hash=?',
                [$project, $hash])->fetchColumn();
            if ($task) {
                $this->attach($id, $task);
            }
            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function attach(int $id, int $task): void
    {
        $this->insertOnce('INSERT INTO shelf_tasks (link_id,task_id) VALUES (?,?)', [$id,$task], 'link_id');
    }

    public function change(int $project, int $id, string $action, int $task = 0, int $revision = 0, array $data = []): bool
    {
        if (!$this->allowed($project, $action)) {
            return false;
        }
        $url = $this->run('SELECT url FROM shelf_links WHERE id=? AND project_id=?', [$id,$project])->fetchColumn();
        if (!$url) {
            return false;
        }
        $user = (int)$this->userSession->getId();
        switch ($action) {
            case 'read':
                $this->insertOnce('INSERT INTO shelf_reads (link_id,user_id) VALUES (?,?)', [$id,$user], 'link_id');
                return true;
            case 'unread':
                $this->run('DELETE FROM shelf_reads WHERE link_id=? AND user_id=?', [$id,$user]);
                return true;
            case 'attach':
            case 'detach':
                if (!$this->task($project, $task)) {
                    return false;
                }
                if ($action === 'attach') {
                    $this->attach($id, $task);
                } else {
                    $this->run('DELETE FROM shelf_tasks WHERE link_id=? AND task_id=?', [$id,$task]);
                }
                return true;
            case 'edit':
                $fields = $this->metadata($data, $url);
                return $fields && $this->run('UPDATE shelf_links SET title=?, notes=?, tags=?, search_text=?, revision=revision+1
                    WHERE id=? AND project_id=? AND revision=?', [...$fields,$id,$project,$revision])->rowCount() === 1;
            case 'delete':
                return $this->run('DELETE FROM shelf_links WHERE id=? AND project_id=? AND revision=?',
                    [$id,$project,$revision])->rowCount() === 1;
        }
        return false;
    }

    private static function pattern(string $term): string
    {
        return '%'.strtr(mb_strtolower(trim($term)), ['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    }

    public function page(int $project, string $query = '', string $tag = '', string $state = 'all',
        int $offset = 0, int $task = 0, int $id = 0, ?bool &$more = null): array
    {
        $more = false;
        if (!$this->allowed($project) || !in_array($state, self::STATES, true) || str_contains($tag, ',')) {
            return [];
        }
        $sql = 'SELECT l.id,l.title,l.url,l.notes,l.tags,l.revision,r.user_id
            FROM shelf_links l LEFT JOIN shelf_reads r ON r.link_id=l.id AND r.user_id=?
            WHERE l.project_id=?';
        $args = [$this->userSession->getId(), $project];
        if ($id) {
            $sql .= ' AND l.id=?';
            $args[] = $id;
        }
        if ($task) {
            $sql .= ' AND EXISTS (SELECT 1 FROM shelf_tasks x JOIN tasks t ON t.id=x.task_id
                WHERE x.link_id=l.id AND t.id=? AND t.project_id=l.project_id)';
            $args[] = $task;
        }
        if ($query !== '') {
            $sql .= " AND l.search_text LIKE ? ESCAPE '!'";
            $args[] = self::pattern($query);
        }
        if ($tag !== '') {
            $sql .= " AND l.tags LIKE ? ESCAPE '!'";
            $args[] = self::pattern(','.trim($tag).',');
        }
        if ($state !== 'all') {
            $sql .= $state === 'read' ? ' AND r.user_id IS NOT NULL' : ' AND r.user_id IS NULL';
        }
        $sql .= ' ORDER BY l.id DESC LIMIT '.(self::PAGE_SIZE + 1).' OFFSET '.max(0,$offset);
        $links = [];
        foreach ($this->run($sql, $args) as $row) {
            if (!self::url($row['url'])) {
                continue;
            }
            if (count($links) === self::PAGE_SIZE) {
                $more = true;
                break;
            }
            $links[(int)$row['id']] = [
                'id'=>(int)$row['id'], 'title'=>$row['title'], 'url'=>$row['url'], 'notes'=>$row['notes'],
                'tags'=>$row['tags'] === ',,' ? [] : explode(',', trim($row['tags'], ',')),
                'read'=>$row['user_id'] !== null, 'tasks'=>[], 'revision'=>(int)$row['revision'],
            ];
        }
        if ($links) {
            $ids = implode(',', array_keys($links));
            $tasks = $this->run("SELECT x.link_id,t.id,t.title FROM shelf_tasks x JOIN tasks t ON t.id=x.task_id
                WHERE t.project_id=? AND x.link_id IN ($ids) ORDER BY t.id", [$project]);
            foreach ($tasks as $t) {
                $links[$t['link_id']]['tasks'][] = ['id'=>(int)$t['id'], 'title'=>$t['title']];
            }
        }
        return array_values($links);
    }

    public function search(string $term, ?string $cursor, int $limit): array
    {
        $projects = $this->projects();
        if (!$projects || $limit < 1) {
            return ['entries'=>[], 'cursor'=>null];
        }
        $limit = min(self::PAGE_SIZE, $limit);
        $offset = ctype_digit($cursor ?? '') ? (int)$cursor : 0;
        $ids = implode(',', array_map('intval', array_keys($projects)));
        $rows = $this->run("SELECT id,title,project_id FROM shelf_links
            WHERE project_id IN ($ids) AND search_text LIKE ? ESCAPE '!'
            ORDER BY id DESC LIMIT ".($limit+1)." OFFSET $offset", [self::pattern($term)])->fetchAll(PDO::FETCH_ASSOC);
        $entries = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $entries[] = [
                'id'=>(int)$row['id'], 'title'=>$row['title'], 'icon'=>'bookmark',
                'subline'=>$projects[$row['project_id']],
                'url'=>$this->helper->url->to('ShelfController', 'index', [
                    'plugin'=>'Shelf', 'project_id'=>$row['project_id'], 'link_id'=>$row['id'],
                ]),
            ];
        }
        return ['entries'=>$entries, 'cursor'=>count($rows) > $limit ? (string)($offset+$limit) : null];
    }
}
