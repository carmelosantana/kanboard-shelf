<?php
namespace Kanboard\Plugin\Shelf;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Shelf\Api\Procedure;
use Kanboard\Plugin\Shelf\Model\Bookmarks;
use Kanboard\Plugin\Shelf\Model\McpTools;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['shelfBookmarks'] = static fn ($c) => new Bookmarks($c);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new Procedure($this->container));
        }
        if (!isset($this->container['hook'])) {
            return;
        }
        $this->hook->on('template:header:dropdown', ['template'=>'Shelf:link']);
        $this->hook->on('template:task:show:before-description', ['template'=>'Shelf:task']);
        $this->hook->on('kit:apps', fn () => [[
            'id' => 'shelf.links', 'label' => t('Shelf'), 'icon' => 'bookmark',
            'keywords' => ['reading', 'bookmarks', 'references', 'links'],
            'route' => ['ShelfController', 'index', 'plugin'=>'Shelf'],
            'can' => fn (array $user) => $this->helper->user->hasAccess('ShelfController', 'index'),
        ]]);
        $this->hook->on('switchboard:search', fn (array $ctx) => [[
            'id' => 'shelf.bookmarks', 'title' => t('Shelf'), 'prefix' => '',
            'permission' => Role::APP_USER, 'order' => static fn (array $ctx) => 35,
            'external' => false,
            'search' => fn (array $user, string $term, ?string $cursor, int $limit) =>
                $this->shelfBookmarks->search($term, $cursor, $limit),
        ]]);
    }

    public function onStartup()
    {
        if (strcasecmp((string)$this->router->getPlugin(), 'Shelf') === 0
            || strcasecmp((string)$this->router->getController(), 'TaskViewController') === 0) {
            foreach (['css', 'js'] as $type) {
                $this->hook->on('template:layout:'.$type, ['template'=>'plugins/Shelf/Assets/shelf.'.$type]);
            }
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Shelf'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Save project links, build a personal reading queue and connect references to tasks.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-shelf'; }
    public function getPluginLicense() { return 'MIT'; }
}
