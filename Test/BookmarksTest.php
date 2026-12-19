<?php
namespace Kanboard\Plugin\Shelf\Test;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Shelf\Controller\ShelfController;
use Kanboard\Plugin\Shelf\Model\Bookmarks;
use Kanboard\Plugin\Shelf\Plugin;
use KanboardTests\units\Base;

final class BookmarksTest extends Base
{
    use ShelfHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShelf();
    }

    public function testVersionAndRecommendations(): void
    {
        $meta = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($meta['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame(['Harbor','Switchboard','McpServer'], array_column($meta['recommends'], 'plugin'));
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
        $rows = $this->rows('PLANT', 'Soil', 'unread');
        self::assertCount(1, $rows);
        self::assertSame([
            'id'=>$id, 'title'=>'Orchard guide', 'url'=>self::LINK['url'], 'notes'=>self::LINK['notes'],
            'tags'=>['fruit','soil','soil science'], 'read'=>false,
            'tasks'=>[['id'=>$a,'title'=>'Plan beds'], ['id'=>$b,'title'=>'Plan beds']],
        ], $rows[0]);
        foreach (['Orchard', 'example.org', 'science', '100%'] as $query) {
            self::assertCount(1, $this->rows($query));
        }
        self::assertSame([], $this->rows('', 'sci'));
        self::assertSame([], $this->rows('_'));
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
        self::assertCount(1, $this->rows(state:'read'));
        self::assertSame([], $this->rows(state:'unread'));
        $this->login('viewer', Role::PROJECT_VIEWER);
        self::assertFalse($this->rows()[0]['read']);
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
        self::assertSame([], $this->rows()[0]['tasks']);
        self::assertSame([], $this->links->page($other, task: $a));
        $this->login('outsider');
        self::assertSame([], $this->links->page($this->p));
        self::assertSame([], $this->links->search('Orchard', null, 10)['entries']);
        self::assertFalse($this->links->change($this->p, $id, 'read'));
        $this->expectException(AccessDeniedException::class);
        $this->rows();
    }

    public function testValidationAndToken(): void
    {
        $duplicate = false;
        foreach (['', 'javascript:alert(1)', 'JavaScript://example.org/%0Aalert(1)', '//example.org', 'ftp://example.org',
            'https://a b', 'http://', 'https://', 'https://me:pass@example.org', 'https://me@example.org', 'https://:pw@example.org/',
            "https://example.org/\nnew", "https://example.org/\tx", "https://example.org/\x7F", "https://example.org/\u{202E}gpj.exe",
            "https://example.org/a\u{00A0}b", "https://exa\u{200B}mple.org/", "https://example.org/\xFF", 'https://example.org\\bad',
            'data:text/html,test', 'data:text/html;base64,PHNjcmlwdD4=', 'https://example.org:99999/', 'https://example.org:x/',
            'https://exa*mple.org/', 'https://-bad.example.org/', 'https://example..org/', 'https://[::1/'] as $url) {
            $errors = [];
            self::assertSame(0, $this->links->save($this->p, ['url'=>$url] + self::LINK, 0, $duplicate, $errors), $url);
            self::assertArrayHasKey('url', $errors, $url);
        }
        $error = null;
        self::assertNull(Bookmarks::url('https://me:pass@example.org/', $error));
        self::assertStringContainsString('login details', $error);
        foreach (['title'=>' ', 'notes'=>str_repeat('a',4001), 'tags'=>str_repeat('t',41)] as $key=>$value) {
            $errors = [];
            self::assertSame(0, $this->links->save($this->p, [$key=>$value] + self::LINK, 0, $duplicate, $errors));
            self::assertSame([$key], array_keys($errors));
        }
        $errors = [];
        self::assertSame(0, $this->links->save($this->p, ['title'=>'', 'tags'=>str_repeat('t',41), 'url'=>'ftp://x'] + self::LINK,
            0, $duplicate, $errors));
        self::assertEqualsCanonicalizing(['url','title','tags'], array_keys($errors));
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
        $this->rows();
    }

    public function testRevisionAndCascade(): void
    {
        $task = $this->task($this->p);
        $id = $this->links->save($this->p, self::LINK, $task);
        $edit = ['title'=>'Spring', 'notes'=>'Revised', 'tags'=>'planning'];
        self::assertTrue($this->links->change($this->p, $id, 'edit', 0, 1, $edit));
        self::assertFalse($this->links->change($this->p, $id, 'edit', 0, 1, self::LINK));
        self::assertFalse($this->links->change($this->p, $id, 'delete', revision:1));
        self::assertSame('Spring', $this->rows()[0]['title']);
        $this->container['db']->table('tasks')->eq('id',$task)->remove();
        self::assertSame([], $this->rows()[0]['tasks']);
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
        self::assertCount(1, $this->rows());
        self::assertCount(1, $this->links->search('guide',null,10)['entries']);
        $this->container['db']->table('users')->eq('id',$member)->update(['is_active'=>0]);
        self::assertSame([], $this->links->page($this->p));
        self::assertSame([], $this->links->search('guide',null,10)['entries']);
        $this->expectException(AccessDeniedException::class);
        $this->rows();
    }

    public function testPagingAndPalette(): void
    {
        for ($i=0; $i<31; $i++) {
            $this->links->save($this->p, ['url'=>'https://example.org/'.$i]+self::LINK);
        }
        $first = $this->api->getProjectBookmarks($this->p);
        self::assertSame(['bookmarks','next_offset'], array_keys($first));
        self::assertCount(30, $first['bookmarks']);
        self::assertSame(30, $first['next_offset']);
        $last = $this->api->getProjectBookmarks($this->p, offset:30);
        self::assertCount(1, $last['bookmarks']);
        self::assertNull($last['next_offset']);
        self::assertSame(['id','title','url','notes','tags','read','tasks'], array_keys($last['bookmarks'][0]));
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

    public function testUnicodeUrlsAreNormalisedAndStable(): void
    {
        $cases = [
            'https://de.wikipedia.org/wiki/Straße' => 'https://de.wikipedia.org/wiki/Stra%C3%9Fe',
            'https://example.org/search?q=café#größe' => 'https://example.org/search?q=caf%C3%A9#gr%C3%B6%C3%9Fe',
            'https://my_host.example.org/x_y' => 'https://my_host.example.org/x_y',
            ' HTTP://Example.ORG:8080/A?B=%2F ' => 'http://example.org:8080/A?B=%2F',
            'https://[::1]:8443/' => 'https://[::1]:8443/',
            'https://example.org' => 'https://example.org',
            'https://xn--bcher-kva.de/' => 'https://xn--bcher-kva.de/',
        ];
        if (function_exists('idn_to_ascii')) {
            $cases['https://Bücher.de/Straße'] = 'https://xn--bcher-kva.de/Stra%C3%9Fe';
        }
        foreach ($cases as $input => $stored) {
            self::assertSame($stored, Bookmarks::url($input), $input);
            // The render-time check accepts everything the save-time check stores, with or without intl.
            self::assertSame($stored, Bookmarks::url($stored), $stored);
            self::assertSame($stored, Bookmarks::url($stored, intl: false), $stored);
        }
        $error = null;
        self::assertNull(Bookmarks::url('https://bücher.de/', $error, false));
        self::assertStringContainsString('xn--', $error);

        $id = $this->links->save($this->p, ['url'=>'https://de.wikipedia.org/wiki/Straße'] + self::LINK);
        self::assertGreaterThan(0, $id);
        $duplicate = false;
        self::assertSame($id, $this->links->save($this->p, ['url'=>'https://de.wikipedia.org/wiki/Stra%C3%9Fe'] + self::LINK,
            0, $duplicate));
        self::assertTrue($duplicate);
        self::assertSame('https://de.wikipedia.org/wiki/Stra%C3%9Fe', $this->rows()[0]['url']);
        self::assertCount(1, $this->rows('straße'));
    }

    public function testUnsafeStoredUrlsAreNeverRendered(): void
    {
        $id = $this->links->save($this->p, self::LINK);
        foreach (['javascript:alert(1)', 'data:text/html,x', 'https://me:pw@example.org/', "https://example.org/\nx"] as $i => $url) {
            $this->container['db']->table('shelf_links')->insert([
                'project_id'=>$this->p, 'url_hash'=>hash('sha256', 'bad'.$i), 'url'=>$url, 'title'=>'Bad '.$i,
                'notes'=>'', 'tags'=>',,', 'search_text'=>'bad',
            ]);
        }
        self::assertSame([$id], array_column($this->links->page($this->p), 'id'));
    }

    public function testUnicodeRoundTripAndLiteralSearch(): void
    {
        $data = ['url'=>'https://example.org/menu', 'title'=>'Café 🌱 東京', 'notes'=>"Заметки 🌿 naïve\nšpek", 'tags'=>'Café, 种子🌱'];
        $id = $this->links->save($this->p, $data);
        self::assertGreaterThan(0, $id);
        $plain = $this->links->save($this->p, ['url'=>'https://example.org/plain', 'title'=>'Cafe', 'notes'=>'', 'tags'=>'cafe']);
        $row = $this->rows('東京')[0];
        self::assertSame([$id, 'Café 🌱 東京', $data['notes'], ['café','种子🌱']], [$row['id'], $row['title'], $row['notes'], $row['tags']]);
        $ids = fn (...$args) => array_column($this->rows(...$args), 'id');
        self::assertSame([$plain], $ids('cafe'));
        self::assertSame([$id], $ids('CAFÉ'));
        self::assertSame([$id], $ids('🌱'));
        self::assertSame([$id], $ids('ŠPEK'));
        self::assertSame([$plain], $ids('', 'cafe'));
        self::assertSame([$id], $ids('', 'Café'));
        self::assertSame([$id], $ids('', '种子🌱'));
        self::assertSame([], $ids('', '种子'));
        self::assertSame([$id], array_column($this->links->search('naïve', null, 5)['entries'], 'id'));
    }

    public function testTagFilterTreatsWildcardsLiterally(): void
    {
        $special = $this->links->save($this->p, ['url'=>'https://example.org/1', 'tags'=>'100%, a_b, wow!'] + self::LINK);
        $plain = $this->links->save($this->p, ['url'=>'https://example.org/2', 'tags'=>'100x, axb, wow'] + self::LINK);
        $expected = ['100%'=>[$special], 'a_b'=>[$special], 'wow!'=>[$special], 'axb'=>[$plain], 'wow'=>[$plain],
            '%'=>[], '_'=>[], '!'=>[], '100_'=>[], 'a%'=>[], '!!'=>[], 'wow!!'=>[]];
        foreach ($expected as $tag => $ids) {
            self::assertSame($ids, array_column($this->rows('', $tag), 'id'), $tag);
        }
    }

    public function testCustomRolesReadButDoNotWrite(): void
    {
        $task = $this->task($this->p);
        $id = $this->links->save($this->p, self::LINK, $task);
        $this->container['projectRoleModel']->create($this->p, 'Gardener');
        $this->login('custom', 'Gardener');
        self::assertCount(1, $this->rows());
        self::assertTrue($this->links->change($this->p, $id, 'read'));
        self::assertSame(0, $this->links->save($this->p, ['url'=>'https://example.org/other'] + self::LINK));
        foreach (['edit','attach','detach','delete'] as $action) {
            self::assertFalse($this->links->change($this->p, $id, $action, $task, 1, self::LINK), $action);
        }
    }

    public function testRepeatedEditAndDeleteAreIdempotent(): void
    {
        $id = $this->links->save($this->p, self::LINK);
        $edit = ['title'=>'Spring', 'notes'=>'Revised', 'tags'=>'Planning, beds'];
        self::assertTrue($this->links->change($this->p, $id, 'edit', 0, 1, $edit));
        // A second submit of the same form finds the same text and reports success.
        self::assertTrue($this->links->change($this->p, $id, 'edit', 0, 1, $edit));
        $errors = [];
        self::assertFalse($this->links->change($this->p, $id, 'edit', 0, 1, ['title'=>'Other'] + $edit, $errors));
        self::assertSame(['stale'], array_keys($errors));
        $errors = [];
        self::assertFalse($this->links->change($this->p, $id, 'delete', revision: 1, errors: $errors));
        self::assertSame(['stale'], array_keys($errors));
        self::assertTrue($this->links->change($this->p, $id, 'delete', revision: 2));
        self::assertTrue($this->links->change($this->p, $id, 'delete', revision: 2));
        $errors = [];
        self::assertFalse($this->links->change($this->p, $id, 'edit', 0, 2, $edit, $errors));
        self::assertSame(['missing'], array_keys($errors));
        self::assertFalse($this->links->change($this->p, $id, 'read'));
    }

    public function testLauncherAndPaletteDescriptors(): void
    {
        $apps = $this->container['hook']->getListeners('kit:apps')[0]();
        self::assertSame(['shelf.links'], array_column($apps, 'id'));
        self::assertSame(['ShelfController', 'index', 'plugin'=>'Shelf'], $apps[0]['route']);
        self::assertSame(['label','icon'], array_keys(array_intersect_key($apps[0], ['label'=>1,'icon'=>1])));
        self::assertSame('bookmark', $apps[0]['icon']);
        self::assertTrue($apps[0]['can']($this->container['userSession']->getAll()));
        $providers = $this->container['hook']->getListeners('switchboard:search')[0]([]);
        self::assertSame(['shelf.bookmarks'], array_column($providers, 'id'));
        $provider = $providers[0];
        self::assertSame([Role::APP_USER, false, 35], [$provider['permission'], $provider['external'], $provider['order']([])]);
        $id = $this->links->save($this->p, self::LINK);
        $result = $provider['search']($this->container['userSession']->getAll(), 'orchard', null, 5);
        self::assertSame([$id], array_column($result['entries'], 'id'));
        self::assertSame('Orchard', $result['entries'][0]['subline']);
        self::assertStringContainsString('link_id='.$id, $result['entries'][0]['url']);
        self::assertNull($result['cursor']);
    }
}
