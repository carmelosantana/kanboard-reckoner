<?php

namespace Kanboard\Plugin\Reckoner\Schema;

use PDO;

const VERSION = 1;

function version_1(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS reckoner_sheets (
            id INTEGER PRIMARY KEY,
            project_id INTEGER,
            task_id INTEGER,
            title VARCHAR(191) NOT NULL,
            position INTEGER NOT NULL DEFAULT 0,
            revision INTEGER NOT NULL DEFAULT 1,
            created_by INTEGER NOT NULL,
            created_at INTEGER NOT NULL,
            updated_by INTEGER NOT NULL,
            updated_at INTEGER NOT NULL,
            FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
            FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE,
            CHECK ((project_id IS NULL) <> (task_id IS NULL))
        )
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS reckoner_lines (
            id INTEGER PRIMARY KEY,
            sheet_id INTEGER NOT NULL,
            position INTEGER NOT NULL,
            expression VARCHAR(500) NOT NULL,
            FOREIGN KEY (sheet_id) REFERENCES reckoner_sheets (id) ON DELETE CASCADE
        )
        SQL);

    $pdo->exec('CREATE INDEX IF NOT EXISTS reckoner_sheets_project ON reckoner_sheets (project_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS reckoner_sheets_task ON reckoner_sheets (task_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS reckoner_lines_sheet_position ON reckoner_lines (sheet_id, position)');
}
