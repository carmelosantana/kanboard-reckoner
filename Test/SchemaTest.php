<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Plugin\SchemaHandler;
use KanboardTests\units\Base;
use PDOException;

class SchemaTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(SchemaHandler::hasSchema('Reckoner'), 'Reckoner should ship a schema for the active driver.');
        (new SchemaHandler($this->container))->loadSchema('Reckoner');
    }

    public function testPluginSchemaVersionAndTables(): void
    {
        $this->assertSame(1, \Kanboard\Plugin\Reckoner\Schema\VERSION);
        $this->assertSame(1, (new SchemaHandler($this->container))->getSchemaVersion('Reckoner'));

        $connection = $this->container['db']->getConnection();
        $this->assertSame(0, (int) $connection->query('SELECT COUNT(*) FROM reckoner_sheets')->fetchColumn());
        $this->assertSame(0, (int) $connection->query('SELECT COUNT(*) FROM reckoner_lines')->fetchColumn());
    }

    public function testRejectsUnknownTaskId(): void
    {
        $this->assertRejectedOwner(null, 999);
    }

    public function testRejectsMissingOwner(): void
    {
        $this->assertRejectedOwner(null, null);
    }

    public function testRejectsTwoOwners(): void
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Project']);
        $task = $this->container['taskCreationModel']->create(['title' => 'Task', 'project_id' => $project]);
        $this->assertGreaterThan(0, $task);
        $this->assertRejectedOwner($project, $task);
    }

    private function assertRejectedOwner(?int $project, ?int $task): void
    {
        $statement = $this->container['db']->getConnection()->prepare(
            'INSERT INTO reckoner_sheets (project_id, task_id, title, created_by, created_at, updated_by, updated_at)
             VALUES (?, ?, ?, 1, 0, 1, 0)'
        );
        $this->expectException(PDOException::class);
        $statement->execute([$project, $task, 'Invalid owner']);
    }
}
