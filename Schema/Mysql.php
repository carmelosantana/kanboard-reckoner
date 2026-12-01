<?php

namespace Kanboard\Plugin\Reckoner\Schema;

use PDO;

const VERSION = 1;

function version_1(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS reckoner_sheets (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            project_id INT,
            task_id INT,
            title VARCHAR(191) NOT NULL,
            position INT NOT NULL DEFAULT 0,
            revision INT NOT NULL DEFAULT 1,
            created_by INT NOT NULL,
            created_at BIGINT NOT NULL,
            updated_by INT NOT NULL,
            updated_at BIGINT NOT NULL,
            FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
            FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE,
            CHECK ((project_id IS NULL) <> (task_id IS NULL)),
            INDEX reckoner_sheets_project (project_id),
            INDEX reckoner_sheets_task (task_id)
        ) ENGINE=InnoDB CHARSET=utf8mb4
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS reckoner_lines (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            sheet_id INT NOT NULL,
            position INT NOT NULL,
            expression VARCHAR(500) NOT NULL,
            FOREIGN KEY (sheet_id) REFERENCES reckoner_sheets (id) ON DELETE CASCADE,
            INDEX reckoner_lines_sheet_position (sheet_id, position)
        ) ENGINE=InnoDB CHARSET=utf8mb4
        SQL);
}
