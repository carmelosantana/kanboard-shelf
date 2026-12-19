<?php
namespace Kanboard\Plugin\Shelf\Schema;

const VERSION = 1;

function version_1(\PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS shelf_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        url_hash CHAR(64) NOT NULL,
        url TEXT NOT NULL,
        title VARCHAR(200) NOT NULL,
        notes TEXT NOT NULL,
        tags TEXT NOT NULL,
        search_text TEXT NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        UNIQUE (project_id, url_hash),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS shelf_recent ON shelf_links (project_id, id)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS shelf_tasks (
        link_id INTEGER NOT NULL,
        task_id INTEGER NOT NULL,
        PRIMARY KEY (link_id, task_id),
        FOREIGN KEY (link_id) REFERENCES shelf_links(id) ON DELETE CASCADE,
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS shelf_task_lookup ON shelf_tasks (task_id, link_id)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS shelf_reads (
        link_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        PRIMARY KEY (link_id, user_id),
        FOREIGN KEY (link_id) REFERENCES shelf_links(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
}
