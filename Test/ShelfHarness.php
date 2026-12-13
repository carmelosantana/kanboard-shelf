<?php
namespace Kanboard\Plugin\Shelf\Test;

use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Shelf\Api\Procedure;
use Kanboard\Plugin\Shelf\Model\Bookmarks;
use Kanboard\Plugin\Shelf\Plugin;

trait ShelfHarness
{
    private Bookmarks $links;
    private Procedure $api;
    private int $p;
    private int $owner;
    private const LINK = [
        'url' => 'https://example.org/Guide?lang=en#start',
        'title' => 'Orchard guide',
        'notes' => 'Plan 100% of the planting',
        'tags' => 'fruit, Soil, fruit, , soil science',
    ];

    private function setUpShelf(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Shelf\Schema\version_1($this->container['db']->getConnection());
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'reader'; }
        };
        (new Plugin($this->container))->initialize();
        $this->links = $this->container['shelfBookmarks'];
        $this->api = new Procedure($this->container);
        $this->p = $this->container['projectModel']->create(['name' => 'Orchard']);
        $this->owner = $this->login('lead', Role::PROJECT_MANAGER);
    }

    private function login(string $name, string $role = ''): int
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username' => $name, 'role' => Role::APP_USER]);
        if ($role !== '') {
            $this->container['projectUserRoleModel']->addUser($this->p, $id, $role);
        }
        $this->container['userSession']->initialize($users->getById($id));
        return $id;
    }

    private function task(int $project): int
    {
        return $this->container['taskCreationModel']->create(['title'=>'Plan beds', 'project_id'=>$project]);
    }

    /** The bookmarks of one RPC page. */
    private function rows(...$args): array
    {
        return $this->api->getProjectBookmarks($this->p, ...$args)['bookmarks'];
    }
}
