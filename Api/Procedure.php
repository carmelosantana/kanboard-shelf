<?php
namespace Kanboard\Plugin\Shelf\Api;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Shelf\Model\Bookmarks;
use Pimple\Container;

final class Procedure
{
    public function __construct(private Container $container) {}

    public function getProjectBookmarks(mixed $project_id, mixed $query = '', mixed $tag = '',
        mixed $state = 'all', mixed $offset = 0): array
    {
        $links = $this->container['shelfBookmarks'];
        if ($this->container['api']->getUsername() === 'jsonrpc'
            || !(is_string($project_id) || is_int($project_id))
            || !preg_match('/^[1-9][0-9]*$/D', (string)$project_id)
            || !filter_var($project_id, FILTER_VALIDATE_INT)
            || !is_string($query) || mb_strlen($query) > 200
            || !is_string($tag) || mb_strlen($tag) > 40
            || !in_array($state, Bookmarks::STATES, true)
            || !is_int($offset) || $offset < 0 || !$links->allowed((int)$project_id)) {
            throw new AccessDeniedException();
        }
        $fields = array_flip(['id','title','url','notes','tags','read','tasks']);
        return array_map(static fn (array $row) => array_intersect_key($row, $fields),
            $links->page((int)$project_id, $query, $tag, $state, $offset));
    }
}
