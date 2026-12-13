<?php
namespace Kanboard\Plugin\Shelf\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Shelf\Controller\ShelfController;
use Kanboard\Plugin\Shelf\Api\Procedure;
use Kanboard\Plugin\Shelf\Model\Bookmarks;
use Kanboard\Plugin\Shelf\Plugin;
use KanboardTests\units\Base;

final class BookmarksTest extends Base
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

    protected function setUp(): void
    {
        parent::setUp();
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

    public function testVersionAndRecommendations(): void
    {
        $meta = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($meta['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame(['Harbor','Switchboard'], array_column($meta['recommends'], 'plugin'));
        self::assertSame([], $meta['requires']);
    }

    public function testCaptureReuseAndExactSearch(): void
    {
        $a = $this->task($this->p);
        $b = $this->task($this->p);
        $id = $this->links->save($this->p, self::LINK, $a);
        self::assertGreaterThan(0, $id);
        $duplicate = false;
        $repeat = ['url'=>' HTTPS://EXAMPLE.ORG/Guide?lang=en#start ', 'title'=>'Changed'] + self::LINK;
        self::assertSame($id, $this->links->save($this->p, $repeat, $a, $duplicate));
        self::assertTrue($duplicate);
        self::assertSame($id, $this->links->save($this->p, $repeat, $b));
        self::assertTrue($this->links->change($this->p, $id, 'attach', $b));
        $rows = $this->api->getProjectBookmarks($this->p, 'PLANT', 'Soil', 'unread');
        self::assertCount(1, $rows);
        self::assertSame([
            'id'=>$id, 'title'=>'Orchard guide', 'url'=>self::LINK['url'], 'notes'=>self::LINK['notes'],
            'tags'=>['fruit','soil','soil science'], 'read'=>false,
            'tasks'=>[['id'=>$a,'title'=>'Plan beds'], ['id'=>$b,'title'=>'Plan beds']],
        ], $rows[0]);
        foreach (['Orchard', 'example.org', 'science', '100%'] as $query) {
            self::assertCount(1, $this->api->getProjectBookmarks($this->p, $query));
        }
        self::assertSame([], $this->api->getProjectBookmarks($this->p, '', 'sci'));
        self::assertSame([], $this->api->getProjectBookmarks($this->p, '_'));
        self::assertTrue($this->links->change($this->p, $id, 'detach', $b));
        self::assertSame([], $this->links->page($this->p, task: $b));
        self::assertCount(1, $this->links->page($this->p, task: $a));
        self::assertNotSame($id, $this->links->save($this->p, ['url'=>strtolower(self::LINK['url'])] + self::LINK));
    }

    public function testPersonalQueueAndRoles(): void
    {
        $member = $this->login('writer', Role::PROJECT_MEMBER);
        $id = $this->links->save($this->p, self::LINK);
        self::assertGreaterThan(0, $id);
        self::assertFalse($this->links->change($this->p, $id, 'delete', revision: 1));
        foreach (['read','read'] as $action) {
            self::assertTrue($this->links->change($this->p, $id, $action));
        }
        self::assertCount(1, $this->api->getProjectBookmarks($this->p, state:'read'));
        self::assertSame([], $this->api->getProjectBookmarks($this->p, state:'unread'));
        $this->login('viewer', Role::PROJECT_VIEWER);
        self::assertFalse($this->api->getProjectBookmarks($this->p)[0]['read']);
        self::assertSame(0, $this->links->save($this->p, self::LINK));
        foreach (['edit','delete','attach','detach','unknown'] as $action) {
            self::assertFalse($this->links->change($this->p, $id, $action, $this->task($this->p), 1, self::LINK));
        }
        self::assertTrue($this->links->change($this->p, $id, 'read'));
        self::assertTrue($this->links->change($this->p, $id, 'unread'));
        $this->container['db']->table('users')->eq('id', $member)->remove();
        self::assertSame(0, (int)$this->container['db']->table('shelf_reads')->count());
        self::assertCount(1, $this->links->page($this->p));
    }

    public function testProjectBoundaryAndMovedTask(): void
    {
        $other = $this->container['projectModel']->create(['name'=>'Farm']);
        $a = $this->task($this->p);
        $b = $this->task($other);
        self::assertSame(0, $this->links->save($this->p, self::LINK, $b));
        self::assertSame([], $this->links->page($this->p));
        $id = $this->links->save($this->p, self::LINK, $a);
        $this->container['projectUserRoleModel']->addUser($other, $this->owner, Role::PROJECT_MANAGER);
        self::assertFalse($this->links->change($other, $id, 'read'));
        self::assertFalse($this->links->change($this->p, $id, 'attach', $b));
        self::assertNotSame($id, $this->links->save($other, self::LINK));
        $this->container['db']->table('tasks')->eq('id',$a)->update(['project_id'=>$other]);
        self::assertSame([], $this->api->getProjectBookmarks($this->p)[0]['tasks']);
        self::assertSame([], $this->links->page($other, task: $a));
        $this->login('outsider');
        self::assertSame([], $this->links->page($this->p));
        self::assertSame([], $this->links->search('Orchard', null, 10)['entries']);
        self::assertFalse($this->links->change($this->p, $id, 'read'));
        $this->expectException(AccessDeniedException::class);
        $this->api->getProjectBookmarks($this->p);
    }

    public function testValidationAndToken(): void
    {
        foreach (['', 'javascript:alert(1)', '//example.org', 'ftp://example.org', 'https://a b', 'http://',
            'https://me:pass@example.org', "https://example.org/\nnew", 'https://example.org\\bad', 'data:text/html,test'] as $url) {
            self::assertSame(0, $this->links->save($this->p, ['url'=>$url] + self::LINK));
        }
        foreach (['title'=>' ', 'notes'=>str_repeat('a',4001), 'tags'=>str_repeat('t',41)] as $key=>$value) {
            self::assertSame(0, $this->links->save($this->p, [$key=>$value] + self::LINK));
        }
        self::assertGreaterThan(0, $this->links->save($this->p, ['url'=>'http://example.org'] + self::LINK));
        foreach ([0, -1, false, 1.2, [], '1a', 999999] as $bad) {
            try {
                $this->api->getProjectBookmarks($bad);
                self::fail('Invalid project accepted');
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $this->api->getProjectBookmarks($this->p);
    }

    public function testRevisionAndCascade(): void
    {
        $task = $this->task($this->p);
        $id = $this->links->save($this->p, self::LINK, $task);
        $edit = ['title'=>'Spring', 'notes'=>'Revised', 'tags'=>'planning'];
        self::assertTrue($this->links->change($this->p, $id, 'edit', 0, 1, $edit));
        self::assertFalse($this->links->change($this->p, $id, 'edit', 0, 1, self::LINK));
        self::assertFalse($this->links->change($this->p, $id, 'delete', revision:1));
        self::assertSame('Spring', $this->api->getProjectBookmarks($this->p)[0]['title']);
        $this->container['db']->table('tasks')->eq('id',$task)->remove();
        self::assertSame([], $this->api->getProjectBookmarks($this->p)[0]['tasks']);
        self::assertTrue($this->links->change($this->p, $id, 'delete', revision:2));
        self::assertSame([], $this->links->page($this->p));
        $id = $this->links->save($this->p, self::LINK, $this->task($this->p));
        self::assertTrue($this->links->change($this->p, $id, 'read'));
        $this->container['db']->table('projects')->eq('id',$this->p)->update(['is_active'=>0]);
        self::assertSame([], $this->links->page($this->p));
        self::assertFalse($this->links->change($this->p, $id, 'unread'));
        $this->container['db']->table('projects')->eq('id',$this->p)->remove();
        foreach (['shelf_links','shelf_tasks','shelf_reads'] as $table) {
            self::assertSame(0, (int)$this->container['db']->table($table)->count());
        }
    }

    public function testControllerGuardsEveryOperation(): void
    {
        $controller = new ShelfController($this->container);
        $id = $this->links->save($this->p, self::LINK);
        foreach (['save','read','unread','attach','detach','edit','delete'] as $op) {
            foreach (['GET','POST'] as $method) {
                $post = ['operation'=>$op, 'bookmark'=>(string)$id, 'revision'=>'1'] + self::LINK;
                if ($method === 'GET') {
                    $post['csrf_token'] = $this->container['token']->getCSRFToken();
                }
                $this->container['request'] = new Request($this->container, ['REQUEST_METHOD'=>$method],
                    ['project_id'=>$this->p], $post);
                try {
                    $controller->update();
                    self::fail('Expected a rejected operation');
                } catch (AccessForbiddenException) {
                    self::assertTrue(true);
                }
            }
        }
        self::assertCount(1, $this->links->page($this->p));
        $this->login('observer', Role::PROJECT_VIEWER);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD'=>'POST'], ['project_id'=>$this->p],
            ['operation'=>'delete','bookmark'=>(string)$id,'revision'=>'1','csrf_token'=>$this->container['token']->getCSRFToken()]);
        $this->expectException(AccessForbiddenException::class);
        $controller->update();
    }

    public function testGroupMembershipAndDisabledAccounts(): void
    {
        $this->links->save($this->p, self::LINK);
        $member = $this->login('groupreader');
        $group = $this->container['groupModel']->create('Volunteers');
        $this->container['groupMemberModel']->addUser($group, $member);
        $this->container['projectGroupRoleModel']->addGroup($this->p, $group, Role::PROJECT_VIEWER);
        self::assertCount(1, $this->api->getProjectBookmarks($this->p));
        self::assertCount(1, $this->links->search('guide',null,10)['entries']);
        $this->container['db']->table('users')->eq('id',$member)->update(['is_active'=>0]);
        self::assertSame([], $this->links->page($this->p));
        self::assertSame([], $this->links->search('guide',null,10)['entries']);
        $this->expectException(AccessDeniedException::class);
        $this->api->getProjectBookmarks($this->p);
    }

    public function testPagingAndPalette(): void
    {
        for ($i=0; $i<31; $i++) {
            $this->links->save($this->p, ['url'=>'https://example.org/'.$i]+self::LINK);
        }
        self::assertCount(30, $this->api->getProjectBookmarks($this->p));
        self::assertCount(1, $this->api->getProjectBookmarks($this->p, offset:30));
        $this->links->page($this->p, more:$more);
        self::assertTrue($more);
        $this->links->page($this->p, offset:1, more:$more);
        self::assertFalse($more);
        $result = $this->links->search('fruit', null, 10);
        self::assertCount(10, $result['entries']);
        self::assertSame('10', $result['cursor']);
        self::assertStringContainsString('ShelfController', $result['entries'][0]['url']);
        self::assertStringNotContainsString('example.org', $result['entries'][0]['url']);
        $this->container['projectUserRoleModel']->removeUser($this->p, $this->owner);
        self::assertSame([], $this->links->search('fruit', '10', 10)['entries']);
    }
}
