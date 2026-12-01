<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\Reckoner\Model\LineModel;
use Kanboard\Plugin\Reckoner\Model\OwnerMovedException;
use Kanboard\Plugin\Reckoner\Model\SheetLimitException;
use Kanboard\Plugin\Reckoner\Model\SheetModel;
use Kanboard\Plugin\Reckoner\Model\StaleSheetException;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;

class SheetModelTest extends Base
{
    private SheetModel $sheets;
    private LineModel $lines;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        $this->assertTrue(
            isset($this->container['reckonerSheetModel'], $this->container['reckonerLineModel']),
            'Reckoner should register both model services.'
        );
        (new SchemaHandler($this->container))->loadSchema('Reckoner');
        $this->sheets = $this->container['reckonerSheetModel'];
        $this->lines = $this->container['reckonerLineModel'];
    }

    public function testListsByOwnerPositionAndIdWithCountsAndPagination(): void
    {
        $project = $this->project('Main');
        $otherProject = $this->project('Other');
        $task = $this->task($project);
        $laterTask = $this->task($project);

        $laterTaskSheet = $this->sheets->createForTask($laterTask, 'Later task', 7, $project);
        $taskSheet = $this->sheets->createForTask($task, 'Task', 7, $project);
        $earlierTaskSheet = $this->sheets->createForTask($task, 'First for task', 7, $project);
        $projectSheet = $this->sheets->createWithLines(null, $project, 'Project', ['4', '6'], 7, $project);
        $otherProjectSheet = $this->sheets->createForProject($project, 'Another project sheet', 7, $project);
        $this->sheets->createForProject($otherProject, 'Unrelated', 7, $otherProject);

        $this->container['db']->table('reckoner_sheets')->eq('id', $taskSheet)->update(['position' => 10]);

        $sheet = $this->sheets->get($taskSheet);
        $expected = [
            'id' => $taskSheet, 'project_id' => null, 'task_id' => $task, 'title' => 'Task',
            'position' => 10, 'revision' => 1, 'created_by' => 7, 'updated_by' => 7,
            'owner_project_id' => $project,
        ];
        foreach ($expected as $column => $value) {
            $this->assertSame($value, $sheet[$column], $column);
        }
        $this->assertGreaterThan(0, $sheet['created_at']);
        $this->assertSame($sheet['created_at'], $sheet['updated_at']);
        $this->assertNull($this->sheets->get(999));

        $this->assertSame([$earlierTaskSheet, $taskSheet], array_column($this->sheets->listForTask($task), 'id'));
        $this->assertSame([$projectSheet, $otherProjectSheet], array_column($this->sheets->listForProject($project, false), 'id'));
        $rows = $this->sheets->listForProject($project, true);
        $this->assertSame(
            [$projectSheet, $otherProjectSheet, $earlierTaskSheet, $taskSheet, $laterTaskSheet],
            array_column($rows, 'id')
        );
        $this->assertSame([2, 0, 0, 0, 0], array_column($rows, 'line_count'));
        $this->assertSame(
            [$otherProjectSheet, $earlierTaskSheet, $taskSheet],
            array_column($this->sheets->listForProject($project, true, 3, 1), 'id')
        );
        $this->assertSame(['4', '6'], $this->lines->expressions($projectSheet));
        $this->assertSame(1, $this->sheets->get($projectSheet)['revision']);
        $this->assertSame([$projectSheet => 2, $taskSheet => 0], $this->lines->counts([$projectSheet, $taskSheet]));
        $this->assertSame([], $this->lines->counts([]));
    }

    public function testCapsSheetsPerOwner(): void
    {
        $project = $this->project('Project');
        $task = $this->task($project);
        for ($i = 0; $i < 50; $i++) {
            $this->sheets->createForTask($task, 'Task sheet', 7, $project);
            $this->sheets->createForProject($project, 'Project sheet', 7, $project);
        }
        foreach ([$task, null] as $taskOwner) {
            try {
                $this->sheets->createWithLines($taskOwner, $taskOwner === null ? $project : null, 'Overflow', ['1'], 7, $project);
                $this->fail('The 51st sheet for an owner should be rejected.');
            } catch (SheetLimitException) {
                $ownerColumn = $taskOwner === null ? 'project_id' : 'task_id';
                $this->assertSame(50, $this->container['db']->table('reckoner_sheets')
                    ->eq($ownerColumn, $taskOwner ?? $project)->count());
            }
        }
    }

    public function testTaskSourcesAreGroupedOrderedAndBounded(): void
    {
        $project = $this->project('Project');
        $title = '<img src=x onerror=alert(1)>';
        $firstTask = $this->container['taskCreationModel']->create(['title' => $title, 'project_id' => $project]);
        $this->task($project); // Tasks without sheets do not appear.
        $tasks = [$firstTask];
        for ($i = 0; $i < 200; ++$i) {
            $tasks[] = $this->task($project);
            $this->sheets->createForTask($tasks[$i + 1], 'Sheet', 7, $project);
        }
        $this->sheets->createForTask($firstTask, 'First sheet', 7, $project);
        $this->sheets->createForTask($firstTask, 'Second sheet', 7, $project);
        $this->sheets->createForProject($project, 'Project sheet', 7, $project);

        $sources = $this->sheets->taskSources($project);
        $firstSource = ['task_id' => $firstTask, 'title' => $title, 'sheet_count' => 2];
        $this->assertSame(array_slice($tasks, 0, 200), array_column($sources, 'task_id'));
        $this->assertSame($firstSource, $sources[0]);
        $this->assertSame($sources, $this->sheets->taskSources($project, 500));
        $this->assertSame([$firstSource], $this->sheets->taskSources($project, 0));
    }

    /** @dataProvider projectPageBounds */
    public function testClampsProjectPagination(array $pagination, int $start, int $length): void
    {
        $project = $this->project('Project');
        $task = $this->task($project);
        $projectSheets = [];
        $taskSheets = [];
        for ($i = 0; $i < 30; $i++) {
            $projectSheets[] = $this->sheets->createForProject($project, 'Project sheet', 7, $project);
            $taskSheets[] = $this->sheets->createForTask($task, 'Task sheet', 7, $project);
        }

        $rows = $this->sheets->listForProject($project, true, ...$pagination);

        $this->assertSame(
            array_slice(array_merge($projectSheets, $taskSheets), $start, $length),
            array_column($rows, 'id')
        );
    }

    public static function projectPageBounds(): array
    {
        return [
            'default limit' => [[], 0, 50],
            'oversized limit' => [[500], 0, 50],
            'zero limit' => [[0], 0, 1],
            'negative limit' => [[-5], 0, 1],
            'second page' => [[50, 50], 50, 10],
            'past the end' => [[50, 1000], 1000, 0],
            'negative offset' => [[50, -5], 0, 50],
        ];
    }

    public function testCreationRejectsUnknownOwners(): void
    {
        foreach (['createForTask', 'createForProject'] as $create) {
            try {
                $this->sheets->$create(999999, 'Unknown owner', 7, 999999);
                $this->fail("$create should reject an unknown owner.");
            } catch (OwnerMovedException) {
                $this->assertSame(0, $this->container['db']->table('reckoner_sheets')->count());
            }
        }
    }

    public function testTitleRulesAndRename(): void
    {
        $project = $this->project('Project');
        $id = $this->sheets->createForProject($project, " \t\n ", 7, $project);
        $this->assertSame('Untitled sheet', $this->sheets->get($id)['title']);
        $this->assertTrue($this->sheets->rename($id, '  '.str_repeat('é', 192).'  ', 8, $project));
        $sheet = $this->sheets->get($id);
        $this->assertSame(str_repeat('é', 191), $sheet['title']);
        $this->assertSame(7, $sheet['created_by']);
        $this->assertSame(8, $sheet['updated_by']);
    }

    public function testReplaceAllRoundTripAndClear(): void
    {
        $project = $this->project('Project');
        $id = $this->sheets->createForProject($project, 'Sheet', 7, $project);
        $expressions = [9 => '4 + 15m', 2 => '  note  ', 10 => '', 11 => str_repeat('é', 500)];
        $this->assertSame(2, $this->lines->replaceAll($id, $expressions, 1, 8, $project));
        $this->assertSame(array_values($expressions), $this->lines->expressions($id));
        $this->assertSame(2, $this->sheets->get($id)['revision']);
        $this->assertSame(8, $this->sheets->get($id)['updated_by']);
        $this->assertSame(3, $this->lines->replaceAll($id, [], 2, 9, $project));
        $this->assertSame([], $this->lines->expressions($id));
    }

    public function testTaskTitleIsTrimmedAfterTruncation(): void
    {
        $project = $this->project('Project');
        $task = $this->task($project);
        $prefix = str_repeat('é', 190);
        $id = $this->sheets->createForTask($task, $prefix.' '.str_repeat('x', 9), 7, $project);

        $this->assertSame($prefix, $this->sheets->get($id)['title']);
    }

    public function testControlCharactersInTitleBecomeSpaces(): void
    {
        $project = $this->project('Project');
        $task = $this->task($project);
        $id = $this->sheets->createForTask($task, "Cost\tper\u{0085}unit", 7, $project);

        $this->assertSame('Cost per unit', $this->sheets->get($id)['title']);
    }

    public function testRenameKeepsOpenLineEditsValid(): void
    {
        $project = $this->project('Project');
        $id = $this->sheets->createWithLines(null, $project, 'Sheet', ['1'], 7, $project);
        $revision = $this->sheets->get($id)['revision'];
        $lines = $this->lines->expressions($id);
        $lines[] = '2';

        $this->assertTrue($this->sheets->rename($id, 'New title', 8, $project));
        $this->assertSame($revision + 1, $this->lines->replaceAll($id, $lines, $revision, 9, $project));
        $this->assertSame($lines, $this->lines->expressions($id));
        $this->assertSame('New title', $this->sheets->get($id)['title']);
    }

    public function testOversizedAndStaleReplacementsKeepOriginalState(): void
    {
        $project = $this->project('Project');
        $id = $this->sheets->createWithLines(null, $project, 'Sheet', ['1'], 7, $project);
        $this->assertSame(2, $this->lines->replaceAll($id, ['2'], 1, 8, $project));
        $before = $this->sheets->get($id);
        foreach ([array_fill(0, 201, '3'), [str_repeat('é', 501)]] as $expressions) {
            try {
                $this->lines->replaceAll($id, $expressions, 2, 9, $project);
                $this->fail('Oversized replacements should be rejected.');
            } catch (SheetLimitException) {
                $this->assertSame(['2'], $this->lines->expressions($id));
                $this->assertSame($before, $this->sheets->get($id));
            }
        }

        try {
            $this->lines->replaceAll($id, ['3'], 1, 9, $project);
            $this->fail('A stale revision should be rejected.');
        } catch (StaleSheetException) {
            $this->assertSame(['2'], $this->lines->expressions($id));
            $this->assertSame($before, $this->sheets->get($id));
        }
    }

    public function testCreateWithBadLineLeavesNoSheet(): void
    {
        $project = $this->project('Project');
        try {
            $this->sheets->createWithLines(null, $project, 'Sheet', ['1', str_repeat('x', 501)], 7, $project);
            $this->fail('A sheet with an oversized line should be rejected.');
        } catch (SheetLimitException) {
            $this->assertSame([], $this->sheets->listForProject($project, true));
            $this->assertSame(0, $this->container['db']->table('reckoner_lines')->count());
        }
    }

    public function testDeletesCascadeThroughSheetsAndLines(): void
    {
        $project = $this->project('Project');
        $task = $this->task($project);
        $taskSheet = $this->sheets->createWithLines($task, null, 'Task', ['1'], 7, $project);
        $projectSheet = $this->sheets->createWithLines(null, $project, 'Project', ['2'], 7, $project);
        $otherTaskSheet = $this->sheets->createWithLines($this->task($project), null, 'Other task', ['3'], 7, $project);
        $removedSheet = $this->sheets->createWithLines(null, $project, 'Removed directly', ['4'], 7, $project);

        $this->assertTrue($this->sheets->remove($removedSheet, $project));
        $this->assertNull($this->sheets->get($removedSheet));
        $this->assertSame([], $this->lines->expressions($removedSheet));

        $this->assertTrue($this->container['taskModel']->remove($task));
        $this->assertNull($this->sheets->get($taskSheet));
        $this->assertSame([], $this->lines->expressions($taskSheet));
        $this->assertSame(['2'], $this->lines->expressions($projectSheet));

        $this->assertTrue($this->container['projectModel']->remove($project));
        $this->assertNull($this->sheets->get($projectSheet));
        $this->assertNull($this->sheets->get($otherTaskSheet));
        $this->assertSame(0, $this->container['db']->table('reckoner_lines')->count());
    }

    public function testTaskSheetImmediatelyFollowsMovedTaskAndSurvivesOldProjectDeletion(): void
    {
        $origin = $this->project('Origin');
        $destination = $this->project('Destination');
        $task = $this->task($origin);
        $sheet = $this->sheets->createWithLines($task, null, 'Task sheet', ['1'], 7, $origin);
        $this->assertSame($origin, $this->sheets->get($sheet)['owner_project_id']);

        $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject($task, $destination));
        $this->assertSame($destination, $this->sheets->get($sheet)['owner_project_id']);
        $this->assertNull($this->sheets->get($sheet)['project_id']);
        $this->assertSame([], $this->sheets->listForProject($origin, true));
        $this->assertSame([$sheet], array_column($this->sheets->listForProject($destination, true), 'id'));
        $this->assertSame([], $this->sheets->taskSources($origin));
        $this->assertSame([['task_id' => $task, 'title' => 'Task', 'sheet_count' => 1]],
            $this->sheets->taskSources($destination));

        $this->assertTrue($this->container['projectModel']->remove($origin));
        $this->assertSame($destination, $this->sheets->get($sheet)['owner_project_id']);
        $this->assertSame(['1'], $this->lines->expressions($sheet));
    }

    /** @dataProvider movedOwnerMutations */
    public function testSheetMutationsRejectAnOwnerThatMovedAfterAuthorization(string $mutation): void
    {
        $origin = $this->project('Origin');
        $destination = $this->project('Destination');
        $task = $this->task($origin);
        $sheetId = $this->sheets->createWithLines($task, null, 'Original', ['1'], 7, $origin);
        $expectedProjectId = (int) $this->sheets->get($sheetId)['owner_project_id'];

        $this->assertTrue($this->container['db']->table('tasks')->eq('id', $task)
            ->update(['project_id' => $destination]));
        $original = $this->sheets->get($sheetId);
        $this->assertSame($destination, $original['owner_project_id']);

        try {
            match ($mutation) {
                'createWithLines' => $this->sheets->createWithLines($task, null, 'New', ['2'], 8, $expectedProjectId),
                'rename' => $this->sheets->rename($sheetId, 'Renamed', 8, $expectedProjectId),
                'remove' => $this->sheets->remove($sheetId, $expectedProjectId),
                'replaceAll' => $this->lines->replaceAll($sheetId, ['2'], 1, 8, $expectedProjectId),
            };
            $this->fail("$mutation accepted the former owner project.");
        } catch (OwnerMovedException) {
            $this->assertSame($original, $this->sheets->get($sheetId));
            $this->assertSame(['1'], $this->lines->expressions($sheetId));
            $this->assertSame([$sheetId], array_column($this->sheets->listForTask($task), 'id'));
        }
    }

    public static function movedOwnerMutations(): iterable
    {
        foreach (['createWithLines', 'rename', 'remove', 'replaceAll'] as $mutation) {
            yield $mutation => [$mutation];
        }
    }

    private function project(string $name): int
    {
        return (int) $this->container['projectModel']->create(['name' => $name]);
    }

    private function task(int $project): int
    {
        return $this->container['taskCreationModel']->create(['title' => 'Task', 'project_id' => $project]);
    }
}
