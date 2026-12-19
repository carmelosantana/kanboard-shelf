<?php
namespace Kanboard\Plugin\Shelf\Test;

require_once __DIR__.'/McpTestCase.php';

use Kanboard\Core\Security\Role;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['shelf_links', 'shelf_tasks', 'shelf_reads', 'tasks'];
    private const GUIDE = ['url' => 'https://example.org/Guide?lang=en#start', 'title' => 'Orchard guide',
        'notes' => 'Plan 100% of the planting', 'tags' => 'fruit, Soil'];
    private int $project;
    private int $task;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Orchard']);
        $this->task = $this->task($this->project);
        $this->signInAs('member', $this->project, Role::PROJECT_MEMBER);
    }

    private function task(int $project): int
    {
        return (int) $this->container['taskCreationModel']->create(['title' => 'Plan beds', 'project_id' => $project]);
    }

    private function ask(string $handler, array $args = []): array
    {
        return $this->call($handler, $args + ['project_id' => $this->project]);
    }

    private function save(array $values = []): array
    {
        return $this->ask('saveLink', $values + self::GUIDE)['item'];
    }

    private function link(int $id): array
    {
        return $this->ask('getLink', ['link_id' => $id])['item'];
    }

    /** Another project that the member may also write to. */
    private function otherProject(): int
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Cabin']);
        $this->container['projectUserRoleModel']->addUser($project, $this->users['member'], Role::PROJECT_MEMBER);
        $this->container['memoryCache']->flush();
        return $project;
    }

    /** Catches: a second row for a known address, or one whose title and notes are replaced by the repeat. */
    public function testSaveKeepsAKnownAddress(): void
    {
        $saved = $this->ask('saveLink', self::GUIDE + ['task_id' => $this->task]);
        $item = ['id' => $saved['item']['id'], 'title' => 'Orchard guide', 'url' => self::GUIDE['url'], 'notes' => self::GUIDE['notes'],
            'tags' => ['fruit', 'soil'], 'read' => false, 'tasks' => [['id' => $this->task, 'title' => 'Plan beds']], 'revision' => 1];
        self::assertSame(['item' => $item, 'created' => true], $saved);
        self::assertSame($item, $this->link($item['id']));

        $again = $this->ask('saveLink', ['url' => ' HTTPS://EXAMPLE.org/Guide?lang=en#start', 'title' => 'Other']);
        self::assertSame(['item' => $item, 'created' => false], $again);
        self::assertSame(['', []], [($plain = $this->save(['url' => 'https://example.org/b', 'notes' => '', 'tags' => '']))['notes'], $plain['tags']]);
        self::assertCount(2, $this->ask('listLinks')['items']);
    }

    /** Catches: an address that is unsafe to open, and a field message lost on the way. */
    public function testBadValuesAreRefusedWithTheReason(): void
    {
        $id = $this->save()['id'];
        $before = $this->rows(...self::TABLES);
        foreach (['javascript:alert(1)', 'ftp://example.org/a', 'example.org', ''] as $url) {
            self::assertInvalid(fn () => $this->save(['url' => $url]), 'url: Enter a full address');
        }
        self::assertInvalid(fn () => $this->save(['url' => 'https://me:pw@example.org/']), 'url: Remove the login details');
        self::assertInvalid(fn () => $this->save(['url' => 'https://example.org/'.str_repeat('a', 2029)]), 'url: Addresses can be up to 2,048 bytes');
        self::assertInvalid(fn () => $this->save(['url' => '', 'title' => ' ']), 'http:// or https://.; title: Enter a title');
        foreach (['title' => ' ', 'notes' => str_repeat('x', 4001), 'tags' => str_repeat('x', 41)] as $field => $bad) {
            self::assertInvalid(fn () => $this->ask('updateLink', ['link_id' => $id, 'revision' => 1, $field => $bad]), $field.': ');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: an update that clears what was left out, or that takes any revision. */
    public function testUpdateMergesAndNeedsTheRevision(): void
    {
        $item = $this->save();
        $update = fn (int $revision, array $args) => $this->ask('updateLink', $args + ['link_id' => $item['id'], 'revision' => $revision])['item'];
        $item = array_replace($item, ['title' => 'Guide', 'revision' => 2]);
        self::assertSame($item, $update(1, ['title' => 'Guide']));
        $before = $this->rows(...self::TABLES);
        foreach ([1, 3] as $revision) {
            self::assertInvalid(fn () => $update($revision, ['title' => 'Late']), 'changed since that revision');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
        self::assertSame(array_replace($item, ['notes' => '', 'revision' => 3]), $update(2, ['notes' => '']));
        self::assertSame(array_replace($item, ['notes' => '', 'tags' => ['shade'], 'revision' => 4]), $update(3, ['tags' => 'Shade']));
    }

    /** Catches: read marks shared between people. */
    public function testReadStateIsTheCallersOwn(): void
    {
        $id = $this->save()['id'];
        self::assertTrue($this->ask('markRead', ['link_id' => $id])['item']['read']);
        self::assertTrue($this->ask('markRead', ['link_id' => $id])['item']['read']);
        $ids = fn (string $state) => array_column($this->ask('listLinks', ['state' => $state])['items'], 'id');
        self::assertSame([[$id], [], [$id]], [$ids('read'), $ids('unread'), $ids('all')]);

        $this->signInAs('viewer', $this->project, Role::PROJECT_VIEWER);
        self::assertFalse($this->link($id)['read']);
        $this->ask('markRead', ['link_id' => $id]);
        self::assertFalse($this->ask('markUnread', ['link_id' => $id])['item']['read']);
        $this->signIn('member');
        self::assertSame([[$id], []], [$ids('read'), $ids('unread')]);
    }

    /** Catches: filters that match too much, and links of another task or project. */
    public function testListFilters(): void
    {
        $guide = $this->save(['task_id' => $this->task])['id'];
        $cart = $this->save(['url' => 'https://example.org/cart', 'title' => 'Fruit cart', 'notes' => '', 'tags' => 'fruit stand'])['id'];
        $ids = fn (array $args) => array_column($this->ask('listLinks', $args)['items'], 'id');
        self::assertSame([$cart, $guide], $ids([]));
        self::assertSame([$guide], $ids(['tag' => 'Fruit']));
        self::assertSame([$guide], $ids(['query' => '100%']));
        self::assertSame([$cart], $ids(['query' => 'CART']));
        self::assertSame([$guide], $ids(['task_id' => $this->task]));
        $detached = $this->ask('detachTask', ['link_id' => $guide, 'task_id' => $this->task]);
        self::assertSame([[], []], [$detached['item']['tasks'], $ids(['task_id' => $this->task])]);
        self::assertSame([$this->task], array_column($this->ask('attachTask', ['link_id' => $cart, 'task_id' => $this->task])['item']['tasks'], 'id'));
        self::assertSame([$cart], $ids(['task_id' => $this->task]));
    }

    /** Catches: an id taken from another project, or told apart from one that does not exist. */
    public function testForeignIdsAreDenied(): void
    {
        $id = $this->save()['id'];
        $home = $this->project;
        $this->project = $this->otherProject();
        $foreignTask = $this->task($this->project);
        $foreignLink = $this->save()['id'];
        $this->project = $home;
        $before = $this->rows(...self::TABLES);
        foreach ([$foreignTask, 99999] as $task) {
            self::assertDenied(fn () => $this->save(['url' => 'https://example.org/new', 'task_id' => $task]), 'save');
            self::assertDenied(fn () => $this->ask('listLinks', ['task_id' => $task]), 'list');
            foreach (['attachTask', 'detachTask'] as $handler) {
                self::assertDenied(fn () => $this->ask($handler, ['link_id' => $id, 'task_id' => $task]), $handler);
            }
        }
        foreach ([$foreignLink, 99999] as $link) {
            foreach (['getLink', 'updateLink', 'markRead', 'markUnread', 'attachTask', 'detachTask'] as $handler) {
                self::assertDenied(fn () => $this->ask($handler, ['link_id' => $link, 'revision' => 1, 'title' => 'x', 'task_id' => $this->task]), $handler);
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a dropped or weakened project check on any action, for every role below the required one. */
    public function testRolesOnEveryAction(): void
    {
        $id = $this->save()['id'];
        $this->container['projectRoleModel']->create($this->project, 'helper');
        $any = ['listLinks', 'getLink', 'markRead', 'markUnread'];
        $member = ['saveLink', 'updateLink', 'attachTask', 'detachTask'];
        $on = fn (string $handler) => $this->ask($handler, ['link_id' => $id, 'task_id' => $this->task, 'revision' => $this->revision($id)]
            + ($handler === 'listLinks' ? [] : self::GUIDE));

        foreach (['manager' => Role::PROJECT_MANAGER, 'member' => Role::PROJECT_MEMBER] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            foreach ([...$any, ...$member] as $handler) {
                self::assertIsArray($on($handler), "$name $handler");
            }
        }
        $before = $this->rows(...self::TABLES);
        foreach (['viewer' => Role::PROJECT_VIEWER, 'helper' => 'helper'] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            foreach ($any as $handler) {
                self::assertIsArray($on($handler), "$name $handler");
            }
            foreach ($member as $handler) {
                self::assertDenied(fn () => $on($handler), "$name $handler");
            }
        }
        $refuseAll = function (string $why) use ($any, $member, $on): void {
            foreach ([...$any, ...$member] as $handler) {
                self::assertDenied(fn () => $on($handler), "$why $handler");
            }
        };
        foreach (['stranger', 'admin'] as $name) {
            $this->signIn($name);
            $refuseAll($name);
        }
        $this->signIn('manager');
        $home = $this->project;
        $this->project = 99999;
        $refuseAll('missing project');
        $this->project = $home;
        $this->container['projectModel']->disable($home);
        $refuseAll('disabled project');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    private function revision(int $id): int
    {
        return (int) $this->container['db']->table('shelf_links')->eq('id', $id)->findOneColumn('revision');
    }

    public function testListsArePagedBoundedAndWriteNothing(): void
    {
        foreach (range(1, 50) as $n) {
            $this->save(['url' => "https://example.org/$n"]);
        }
        $long = $this->save(['notes' => str_repeat('é', 301), 'task_id' => $this->task])['id'];
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->ask('listLinks', $args));
        $row = $this->ask('listLinks')['items'][0];
        self::assertSame([$long, 300, true], [$row['id'], mb_strlen($row['notes']), $row['truncated']]);
        self::assertSame(301, mb_strlen($this->link($long)['notes']));
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a stored address that Shelf no longer accepts ending the list early or repeating a link. */
    public function testAnUnusableStoredAddressDoesNotBreakPaging(): void
    {
        $ids = array_map(fn ($n) => $this->save(['url' => "https://example.org/$n"])['id'], range(1, 6));
        $this->container['db']->table('shelf_links')->eq('id', $ids[4])->update(['url' => 'gopher://old']);
        $seen = [];
        for ($offset = 0; $offset !== null; $offset = $page['next_offset']) {
            $page = $this->ask('listLinks', ['limit' => 2, 'offset' => $offset]);
            $seen = [...$seen, ...array_column($page['items'], 'id')];
        }
        self::assertSame([$ids[5], $ids[3], $ids[2], $ids[1], $ids[0]], $seen);
    }

    /** Catches: an unbounded list of tasks inside one link. */
    public function testLinkedTasksAreBounded(): void
    {
        $id = $this->save()['id'];
        foreach (range(1, 51) as $n) {
            $task = $this->task($this->project);
            $this->ask('attachTask', ['link_id' => $id, 'task_id' => $task]);
        }
        $item = $this->link($id);
        self::assertSame([50, true], [count($item['tasks']), $item['truncated']]);
    }
}
