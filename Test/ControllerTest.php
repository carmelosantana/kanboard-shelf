<?php
namespace Kanboard\Plugin\Shelf\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Shelf\Controller\ShelfController;
use KanboardTests\units\Base;

final class ControllerTest extends Base
{
    use ShelfHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShelf();
    }

    /** Runs one controller action and returns [body, redirect location]. PHP warnings fail the test. */
    private function call(string $action, array $query, ?array $post = null): array
    {
        if ($post !== null) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php',
        ], $query + ['plugin'=>'Shelf', 'project_id'=>$this->p], $post ?? []);
        $this->container['response'] = $response = new class ($this->container) extends Response {
            public string $body = '';
            public ?string $location = null;
            public function withBody($body) { $this->body = $body; return parent::withBody($body); }
            public function withHeader($header, $value)
            {
                if ($header === 'Location') {
                    $this->location = $value;
                }
                return parent::withHeader($header, $value);
            }
            public function send() {}
        };
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ($level & (E_DEPRECATED | E_USER_DEPRECATED)) {
                return true;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            (new ShelfController($this->container))->$action();
        } finally {
            restore_error_handler();
        }
        return [$response->body, $response->location];
    }

    private function query(?string $location): array
    {
        parse_str((string)parse_url((string)$location, PHP_URL_QUERY), $params);
        return $params + ['#' => parse_url((string)$location, PHP_URL_FRAGMENT)];
    }

    public function testLibraryRendersInTheLayoutWithoutWarnings(): void
    {
        $task = $this->task($this->p);
        $id = $this->links->save($this->p, self::LINK, $task);
        foreach ([[], ['link_id'=>$id], ['references'=>$task], ['choose'=>$task]] as $query) {
            [$body] = $this->call('index', $query);
            self::assertStringContainsString('shelf-library', $body);
            self::assertStringContainsString('Orchard guide', $body);
        }
    }

    public function testLibraryGuards(): void
    {
        $other = $this->container['projectModel']->create(['name'=>'Farm']);
        try {
            $this->call('index', ['project_id'=>$other]);
            self::fail('A project the user is not in was shown');
        } catch (AccessForbiddenException) {
            self::assertTrue(true);
        }
        try {
            $this->call('index', ['link_id'=>999999]);
            self::fail('An unknown link was shown');
        } catch (PageNotFoundException) {
            self::assertTrue(true);
        }
        $task = $this->task($this->p);
        $this->links->save($this->p, self::LINK, $task);
        $this->login('viewer', Role::PROJECT_VIEWER);
        [$body] = $this->call('index', ['references'=>$task]);
        self::assertStringContainsString('References for', $body);
        self::assertStringNotContainsString('value="detach"', $body);
        $this->expectException(AccessForbiddenException::class);
        $this->call('index', ['choose'=>$task]);
    }

    public function testSaveRedirectsWhereTheEntryIsVisible(): void
    {
        [, $location] = $this->call('update', ['tag'=>'fruit'], ['operation'=>'save'] + self::LINK);
        $id = (int)$this->rows()[0]['id'];
        $target = $this->query($location);
        self::assertSame(['ShelfController', 'fruit', 'shelf-'.$id], [$target['controller'], $target['tag'], $target['#']]);
        self::assertArrayNotHasKey('link_id', $target);
        self::assertEmpty($this->container['flash']->getMessage('success'));

        // A repeat save finds the original. It is outside this search, so the entry opens on its own.
        [, $location] = $this->call('update', ['q'=>'nothing like it', 'offset'=>'30'], ['operation'=>'save'] + self::LINK);
        $target = $this->query($location);
        self::assertSame([(string)$id, 'nothing like it', '30', 'shelf-'.$id],
            [$target['link_id'], $target['q'], $target['offset'], $target['#']]);
        self::assertStringStartsWith('Already on Shelf', $this->container['flash']->getMessage('success'));
        [$body] = $this->call('index', $target);
        self::assertStringContainsString('Orchard guide', $body);
        self::assertMatchesRegularExpression('/href="[^"]*q=nothing\+like\+it[^"]*offset=30[^"]*">← All links/', $body);
    }

    public function testInvalidSaveKeepsTheDraft(): void
    {
        $draft = ['operation'=>'save', 'url'=>'https://example.org/beds', 'title'=>'Raised beds & paths',
            'notes'=>'Line two', 'tags'=>'beds, '.str_repeat('x', 41)];
        [$body, $location] = $this->call('update', [], $draft);
        self::assertNull($location);
        self::assertStringContainsString('value="https://example.org/beds"', $body);
        self::assertStringContainsString('value="Raised beds &amp; paths"', $body);
        self::assertStringContainsString('>Line two</textarea>', $body);
        self::assertMatchesRegularExpression('/name="tags"[^>]*aria-invalid="true"/', $body);
        self::assertStringContainsString('Each tag can be up to 40 characters', $body);
        self::assertDoesNotMatchRegularExpression('/name="title"[^>]*aria-invalid/', $body);
        self::assertSame([], $this->rows());
    }

    public function testFailedEditReRendersTheForm(): void
    {
        $id = $this->links->save($this->p, self::LINK);
        $edit = ['operation'=>'edit', 'bookmark'=>(string)$id, 'revision'=>'1', 'title'=>' ', 'notes'=>'Kept note',
            'tags'=>'kept, tags'];
        [$body, $location] = $this->call('update', ['tag'=>'fruit'], $edit);
        self::assertNull($location);
        self::assertStringContainsString('<details class="shelf-edit" open', $body);
        self::assertStringContainsString('value="kept, tags"', $body);
        self::assertStringContainsString('>Kept note</textarea>', $body);
        self::assertMatchesRegularExpression('/name="title"[^>]*aria-invalid="true"/', $body);
        self::assertStringContainsString('Enter a title', $body);
        self::assertStringNotContainsString('changed this link', $body);

        // Someone else saves first: keep the text and point at the newer version.
        self::assertTrue($this->links->change($this->p, $id, 'edit', 0, 1, ['title'=>'Theirs'] + self::LINK));
        [$body, $location] = $this->call('update', [], ['title'=>'Mine'] + $edit);
        self::assertNull($location);
        self::assertStringContainsString('changed this link', $body);
        self::assertStringContainsString('value="Mine"', $body);
        self::assertStringContainsString('name="revision" value="2"', $body);
        self::assertStringNotContainsString('name="revision" value="1"', $body);
        self::assertSame('Theirs', $this->rows()[0]['title']);
    }

    public function testEditAndDeleteKeepTheView(): void
    {
        $id = $this->links->save($this->p, self::LINK);
        $edit = ['operation'=>'edit', 'bookmark'=>(string)$id, 'revision'=>'1', 'title'=>'Spring', 'notes'=>'', 'tags'=>'fruit'];
        [, $location] = $this->call('update', ['tag'=>'fruit', 'state'=>'unread'], $edit);
        $target = $this->query($location);
        self::assertSame(['fruit', 'unread', 'shelf-'.$id], [$target['tag'], $target['state'], $target['#']]);
        self::assertArrayNotHasKey('link_id', $target);
        [, $location] = $this->call('update', ['tag'=>'fruit', 'state'=>'unread', 'link_id'=>$id], $edit);
        self::assertEmpty($this->container['flash']->getMessage('failure'), 'a repeated edit is not an error');
        self::assertSame((string)$id, $this->query($location)['link_id']);

        $delete = ['operation'=>'delete', 'bookmark'=>(string)$id, 'revision'=>'2'];
        foreach ([1, 2] as $attempt) {
            [, $location] = $this->call('update', ['tag'=>'fruit', 'link_id'=>$id, 'offset'=>'30'], $delete);
            self::assertEmpty($this->container['flash']->getMessage('failure'), 'delete attempt '.$attempt);
            $target = $this->query($location);
            self::assertSame(['fruit', '30', null], [$target['tag'], $target['offset'], $target['#']]);
            self::assertArrayNotHasKey('link_id', $target);
        }
        self::assertSame([], $this->rows());
    }

    public function testDetachReturnsToTheTaskOnlyFromTheTaskPanel(): void
    {
        $task = $this->task($this->p);
        $id = $this->links->save($this->p, self::LINK, $task);
        [, $location] = $this->call('update', ['references'=>$task, 'target_task'=>$task],
            ['operation'=>'detach', 'bookmark'=>(string)$id]);
        $target = $this->query($location);
        self::assertSame(['ShelfController', (string)$task], [$target['controller'], $target['references']]);
        self::assertTrue($this->links->change($this->p, $id, 'attach', $task));
        [, $location] = $this->call('update', ['choose'=>$task, 'target_task'=>$task],
            ['operation'=>'detach', 'bookmark'=>(string)$id]);
        $target = $this->query($location);
        self::assertSame(['TaskViewController', (string)$task, 'shelf-task'], [$target['controller'], $target['task_id'], $target['#']]);
        self::assertSame([], $this->links->page($this->p, task: $task));
    }
}
