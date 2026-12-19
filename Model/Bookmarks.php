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

    /**
     * Normalises a user-supplied address to the ASCII form Shelf stores and renders, or returns null.
     *
     * Only absolute http and https addresses without login details are accepted. International host
     * names become their xn-- form (this needs intl) and non-ASCII bytes in the path, query and fragment
     * are percent-encoded, so a stored address passes this check again on any server.
     */
    public static function url(string $value, ?string &$error = null, ?bool $intl = null): ?string
    {
        $error = 'Enter a full address that starts with http:// or https://.';
        $url = trim($value);
        if (!mb_check_encoding($url, 'UTF-8') || preg_match('/[\\\\\s\p{Cc}\p{Cf}\p{Z}]/u', $url)
            || !preg_match('~^(https?)://([^/?#]*)(.*)$~is', $url, $part)) {
            return null;
        }
        [, $scheme, $authority, $rest] = $part;
        if (str_contains($authority, '@')) {
            $error = 'Remove the login details from the address.';
            return null;
        }
        if (!preg_match('/^(\[[0-9a-f:.]+\]|[^:\[\]]+)(:[0-9]{1,5})?$/iD', $authority, $part)
            || (int)substr($part[2] ?? '', 1) > 65535) {
            return null;
        }
        $host = $part[1];
        if ($host[0] === '[') {
            if (!filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return null;
            }
        } else {
            if (preg_match('/[^\x00-\x7F]/', $host)) {
                if (!($intl ?? function_exists('idn_to_ascii'))) {
                    $error = 'This server cannot convert international domain names. Enter the host in its xn-- form.';
                    return null;
                }
                $host = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            }
            $label = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';
            if (!is_string($host) || strlen($host) > 253 || !preg_match("/^$label(?:\\.$label)*\\.?$/iD", $host)) {
                return null;
            }
        }
        $rest = preg_replace_callback('/[\x80-\xFF]/', static fn ($m) => sprintf('%%%02X', ord($m[0])), $rest);
        $url = strtolower($scheme.'://'.$host).($part[2] ?? '').$rest;
        $parsed = parse_url($url);
        if (strlen($url) > 2048) {
            $error = 'Addresses can be up to 2,048 bytes.';
            return null;
        }
        if (!is_array($parsed) || !in_array($parsed['scheme'] ?? '', ['http', 'https'], true) || ($parsed['host'] ?? '') === ''
            || isset($parsed['user']) || isset($parsed['pass']) || preg_match('/[^\x21-\x7E]|\\\\/', $url)) {
            return null;
        }
        $error = null;
        return $url;
    }

    private function metadata(array $data, string $url, array &$errors): ?array
    {
        $title = trim($data['title'] ?? '');
        $notes = trim($data['notes'] ?? '');
        $raw = $data['tags'] ?? '';
        if (!mb_check_encoding([$title, $notes, $raw]) || str_contains($title.$notes.$raw, "\0")) {
            $errors['form'] = 'Remove the unsupported characters and try again.';
            return null;
        }
        if ($title === '' || mb_strlen($title) > 200) {
            $errors['title'] = 'Enter a title of up to 200 characters.';
        }
        if (mb_strlen($notes) > 4000) {
            $errors['notes'] = 'Notes can be up to 4,000 characters.';
        }
        $tags = [];
        foreach (explode(',', mb_strtolower($raw)) as $tag) {
            $tag = trim($tag);
            if (mb_strlen($tag) > 40 || preg_match('/[\r\n]/', $tag)) {
                $tags = null;
                break;
            }
            if ($tag !== '' && !in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }
        if ($tags === null || mb_strlen($raw) > 600) {
            $errors['tags'] = 'Each tag can be up to 40 characters, with 600 characters in total.';
        }
        if ($errors) {
            return null;
        }
        // Comma boundaries let the exact-tag filter distinguish "art" and "cart".
        $list = ','.implode(',', $tags).',';
        // Search the readable address too, so "straße" finds .../Stra%C3%9Fe.
        $decoded = mb_scrub(rawurldecode($url), 'UTF-8');
        $text = [$title, $url, ...($decoded !== $url ? [$decoded] : []), $notes, $list];
        return [$title, $notes, $list, mb_strtolower(implode("\n", $text))];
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

    public function save(int $project, array $data, int $task = 0, bool &$duplicate = false, array &$errors = []): int
    {
        $errors = [];
        if (!$this->allowed($project, 'save') || ($task && !$this->task($project, $task))) {
            $errors['form'] = 'You cannot add links here.';
            return 0;
        }
        $url = self::url($data['url'] ?? '', $error);
        if (!$url) {
            $errors['url'] = $error;
        }
        $fields = $this->metadata($data, (string)$url, $errors);
        if (!$url || !$fields) {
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

    public function change(int $project, int $id, string $action, int $task = 0, int $revision = 0, array $data = [],
        array &$errors = []): bool
    {
        $errors = [];
        if (!$this->allowed($project, $action)) {
            return false;
        }
        $row = $this->run('SELECT url,title,notes,tags,revision FROM shelf_links WHERE id=? AND project_id=?', [$id,$project])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            // A repeated delete finds nothing left to remove.
            if ($action === 'delete') {
                return true;
            }
            $errors['missing'] = 'This link was deleted.';
            return false;
        }
        $user = (int)$this->userSession->getId();
        $stale = 'Someone changed this link after you opened it. The entry shows the saved version.';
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
                $fields = $this->metadata($data, $row['url'], $errors);
                if (!$fields) {
                    return false;
                }
                if ($this->run('UPDATE shelf_links SET title=?, notes=?, tags=?, search_text=?, revision=revision+1
                    WHERE id=? AND project_id=? AND revision=?', [...$fields,$id,$project,$revision])->rowCount() === 1) {
                    return true;
                }
                // A repeated submit of the same form already saved this text.
                if ((int)$row['revision'] > $revision && [$row['title'], $row['notes'], $row['tags']] === array_slice($fields, 0, 3)) {
                    return true;
                }
                $errors['stale'] = $stale.' Your text is in the form. Save again to replace it.';
                return false;
            case 'delete':
                if ($this->run('DELETE FROM shelf_links WHERE id=? AND project_id=? AND revision=?',
                    [$id,$project,$revision])->rowCount() === 1) {
                    return true;
                }
                $errors['stale'] = $stale.' Review it, then delete again.';
                return false;
        }
        return false;
    }

    private static function pattern(string $term): string
    {
        return '%'.strtr(mb_strtolower(trim($term)), ['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    }

    public function page(int $project, string $query = '', string $tag = '', string $state = 'all',
        int $offset = 0, int $task = 0, int $id = 0, ?bool &$more = null, int $size = self::PAGE_SIZE): array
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
        $sql .= ' ORDER BY l.id DESC LIMIT '.($size + 1).' OFFSET '.max(0,$offset);
        $rows = $this->run($sql, $args)->fetchAll(PDO::FETCH_ASSOC);
        // Counted before any row is skipped, so offset plus size is always where the next page starts.
        $more = count($rows) > $size;
        $links = [];
        foreach (array_slice($rows, 0, $size) as $row) {
            if (!self::url($row['url'])) {
                continue;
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
