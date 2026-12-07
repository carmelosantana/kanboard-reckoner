<?php

namespace Kanboard\Plugin\Reckoner\Test;

use JsonRPC\ProcedureHandler;
use JsonRPC\Response\ResponseBuilder;
use JsonRPC\Server;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Reckoner\Model\FixedClock;
use Kanboard\Plugin\Reckoner\Model\LineModel;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;

class ReckonerProcedureTest extends Base
{
    private const TITLE = '<img src=x onerror=alert(1)>';
    private const DENIED = ['code' => 403, 'message' => 'Forbidden'];

    private ProcedureHandler $procedures;
    private int $project;
    private int $task;
    private int $taskSheet;
    private int $projectSheet;
    private int $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['api'] = new Server();
        $this->procedures = $this->container['api']->getProcedureHandler();
        (new Plugin($this->container))->initialize();
        $this->container['reckonerClock'] = static fn () => new FixedClock('2026-11-27');
        (new SchemaHandler($this->container))->loadSchema('Reckoner');

        $this->project = $this->project('Workspace');
        $this->task = $this->task($this->project);
        $this->member = $this->user('member');
        $this->container['projectUserRoleModel']->addUser($this->project, $this->member, Role::PROJECT_MEMBER);

        $sheets = $this->container['reckonerSheetModel'];
        $this->projectSheet = $sheets->createForProject($this->project, 'Project sheet', $this->member, $this->project);
        $this->taskSheet = $sheets->createWithLines(
            $this->task, null, self::TITLE, ['today + 10wd', '#1 + 1d'], $this->member, $this->project
        );
        $this->loginAs($this->member);
    }

    public function testMemberAndViewerReadOnlyDocumentedFields(): void
    {
        $viewer = $this->user('viewer');
        $this->container['projectUserRoleModel']->addUser($this->project, $viewer, Role::PROJECT_VIEWER);

        foreach ([$this->member, $viewer] as $actor) {
            $this->loginAs($actor);

            $task = $this->procedureResult('getTaskSheets', ['task_id' => $this->task]);
            $this->assertCount(1, $task);
            $this->assertSame(['id', 'title', 'line_count', 'updated_at'], array_keys($task[0]));
            $this->assertSame($this->taskSheet, $task[0]['id']);
            $this->assertSame(self::TITLE, $task[0]['title']);
            $this->assertSame(2, $task[0]['line_count']);

            $project = $this->procedureResult('getProjectSheets', ['project_id' => $this->project]);
            $this->assertSame([$this->projectSheet], array_column($project, 'id'));
            $this->assertSame(['id', 'title', 'task_id', 'line_count', 'updated_at'], array_keys($project[0]));
            $this->assertNull($project[0]['task_id']);

            $sheet = $this->procedureResult('getSheet', ['sheet_id' => $this->taskSheet]);
            $this->assertSame(['id', 'title', 'project_id', 'task_id', 'lines'], array_keys($sheet));
            $this->assertSame($this->taskSheet, $sheet['id']);
            $this->assertSame(self::TITLE, $sheet['title']);
            $this->assertSame($this->project, $sheet['project_id']);
            $this->assertSame($this->task, $sheet['task_id']);
            $this->assertSame([
                ['n' => 1, 'expression' => 'today + 10wd', 'kind' => 'date', 'text' => '2026-12-11',
                    'sub' => 'Fri · in 14 days', 'error' => ''],
                ['n' => 2, 'expression' => '#1 + 1d', 'kind' => 'date', 'text' => '2026-12-12',
                    'sub' => 'Sat · in 15 days', 'error' => ''],
            ], $sheet['lines']);
        }
    }

    public function testProjectFlagAcceptsOnlyDocumentedValuesAndKeepsProjectScope(): void
    {
        $other = $this->project('Other');
        $this->container['projectUserRoleModel']->addUser($other, $this->member, Role::PROJECT_MEMBER);
        $this->container['reckonerSheetModel']->createForTask($this->task($other), 'Other task sheet', $this->member, $other);

        foreach ([true, 1, 'true'] as $flag) {
            $rows = $this->procedureResult('getProjectSheets', [$this->project, $flag]);
            $this->assertSame([$this->projectSheet, $this->taskSheet], array_column($rows, 'id'));
            $this->assertSame([null, $this->task], array_column($rows, 'task_id'));
        }
        foreach ([false, 0, 'false'] as $flag) {
            $rows = $this->procedureResult('getProjectSheets', [$this->project, $flag]);
            $this->assertSame([$this->projectSheet], array_column($rows, 'id'));
        }
        foreach ([null, [], 2, 'yes', 1.5] as $flag) {
            $this->assertSame(self::DENIED, $this->call('getProjectSheets', [$this->project, $flag])['error'] ?? null);
        }
    }

    public function testProjectListIsCappedAt500Rows(): void
    {
        $sheets = $this->container['reckonerSheetModel'];
        for ($group = 0; $group < 10; ++$group) {
            $task = $this->task($this->project);
            for ($position = 0; $position < 50; ++$position) {
                $sheets->createForTask($task, 'Sheet', $this->member, $this->project);
            }
        }

        $rows = $this->procedureResult('getProjectSheets', [$this->project, true]);
        $this->assertCount(500, $rows);
        $this->assertSame($this->projectSheet, $rows[0]['id']);
        $this->assertCount(500, array_unique(array_column($rows, 'id')));
    }

    /** @dataProvider sheetMethods */
    public function testUnknownForeignAndMalformedIdsReturnTheSameDenial(string $method): void
    {
        $other = $this->project('Other');
        $foreignTask = $this->task($other);
        $foreignSheet = $this->container['reckonerSheetModel']->createForTask($foreignTask, 'Other sheet', 1, $other);
        $foreignIds = ['getTaskSheets' => $foreignTask, 'getProjectSheets' => $other, 'getSheet' => $foreignSheet];

        foreach ([999999, $foreignIds[$method], '1; DROP', [], -1, true, 1.5] as $id) {
            $this->assertSame(self::DENIED, $this->call($method, [$id])['error'] ?? null, $method);
        }
    }

    public static function sheetMethods(): array
    {
        return [['getTaskSheets'], ['getProjectSheets'], ['getSheet']];
    }

    public function testOutsiderMissingSessionAndAppCredentialAreDenied(): void
    {
        $requests = [
            'getTaskSheets' => [$this->task],
            'getProjectSheets' => [$this->project, true],
            'getSheet' => [$this->taskSheet],
        ];
        $this->loginAs($this->user('outsider'));
        foreach ($requests as $method => $params) {
            $this->assertSame(self::DENIED, $this->call($method, $params)['error'] ?? null);
        }

        unset($_SESSION['user']);
        foreach ($requests as $method => $params) {
            $this->assertSame(self::DENIED, $this->call($method, $params)['error'] ?? null);
        }

        $this->loginAs($this->member);
        $this->assertSame($this->member, $this->container['userSession']->getId());
        foreach ($requests as $method => $params) {
            $this->assertSame(self::DENIED, $this->call($method, $params, 'jsonrpc')['error'] ?? null);
        }
    }

    public function testTaskSheetReadsFollowTheLiveTaskProject(): void
    {
        $destination = $this->project('Destination');
        $move = $this->container['taskProjectMoveModel'];
        $this->assertTrue($move->moveToProject($this->task, $destination));
        $this->assertSame(self::DENIED, $this->call('getTaskSheets', [$this->task])['error'] ?? null);
        $this->assertSame(self::DENIED, $this->call('getSheet', [$this->taskSheet])['error'] ?? null);
        $origin = $this->procedureResult('getProjectSheets', [$this->project, true]);
        $this->assertSame([$this->projectSheet], array_column($origin, 'id'));

        $this->container['projectUserRoleModel']->addUser($destination, $this->member, Role::PROJECT_MEMBER);
        $rows = $this->procedureResult('getProjectSheets', [$destination, true]);
        $this->assertSame([$this->taskSheet], array_column($rows, 'id'));
        $sheet = $this->procedureResult('getSheet', [$this->taskSheet]);
        $this->assertSame($destination, $sheet['project_id']);
    }

    public function testInternalMethodsAreUnregistered(): void
    {
        foreach (['requireUser', '__construct'] as $method) {
            $this->assertSame(['code' => -32601, 'message' => 'Method not found'], $this->call($method, [])['error']);
        }
    }

    public function testBatchStopsEvaluatingAfterTwoThousandLines(): void
    {
        $sheet = $this->container['reckonerSheetModel']->createWithLines(
            $this->task, null, 'Batch sheet', array_fill(0, 200, '2 + 3'), $this->member, $this->project
        );
        $requests = [];
        for ($id = 1; $id <= 11; $id++) {
            $requests[] = ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'getSheet', 'params' => [$sheet]];
        }

        $responses = $this->execute($requests);
        $this->assertSame(range(1, 11), array_column($responses, 'id'));
        foreach (array_slice($responses, 0, 10) as $response) {
            $this->assertCount(200, $response['result']['lines']);
            $this->assertSame('5', $response['result']['lines'][199]['text']);
        }
        $this->assertArrayNotHasKey('result', $responses[10]);
        $this->assertSame(['code' => -32000, 'message' => 'Too many sheets evaluated in one request'], $responses[10]['error']);
    }

    public function testMixedBatchStopsAfterTwentyCalls(): void
    {
        $calls = [
            ['getTaskSheets', [$this->task]],
            ['getProjectSheets', [$this->project, true]],
            ['getSheet', [$this->taskSheet]],
        ];
        $requests = [];
        for ($id = 1; $id <= 21; $id++) {
            [$method, $params] = $calls[($id - 1) % count($calls)];
            $requests[] = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
        }

        $responses = $this->execute($requests);
        $this->assertSame(range(1, 21), array_column($responses, 'id'));
        foreach (array_slice($responses, 0, 20) as $response) {
            $this->assertArrayHasKey('result', $response);
        }
        $this->assertArrayNotHasKey('result', $responses[20]);
        $this->assertSame(['code' => -32000, 'message' => 'Too many Reckoner calls in one request'], $responses[20]['error']);
    }

    public function testOverBudgetCallsNeverResolveTheDatabase(): void
    {
        $databaseResolved = false;
        $this->procedures->withCallback('watchDatabase', function () use (&$databaseResolved): bool {
            $db = $this->container['db'];
            unset($this->container['db']);
            $this->container['db'] = static function () use ($db, &$databaseResolved) {
                $databaseResolved = true;
                return $db;
            };
            return true;
        });

        $requests = [];
        for ($id = 1; $id <= 20; $id++) {
            $requests[] = ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'getSheet', 'params' => [$this->taskSheet]];
        }
        $requests[] = ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'watchDatabase'];
        foreach ([
            'getTaskSheets' => $this->task,
            'getProjectSheets' => $this->project,
            'getSheet' => $this->taskSheet,
        ] as $method => $target) {
            $requests[] = ['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => [$target]];
        }

        $responses = $this->execute($requests);
        $this->assertTrue($responses[20]['result']);
        $this->assertFalse($databaseResolved, 'The batch resolved the database');
        $this->assertSame(array_fill(0, 3, ['code' => -32000, 'message' => 'Too many Reckoner calls in one request']),
            array_column(array_slice($responses, 21), 'error'));
    }

    public function testGetSheetDeniesReadWhenTheTaskMovesAfterAuthorization(): void
    {
        $destination = $this->project('Destination');
        unset($this->container['reckonerLineModel']);
        $this->container['reckonerLineModel'] = function () use ($destination) {
            $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject($this->task, $destination));
            return new LineModel($this->container);
        };

        $this->assertSame(self::DENIED, $this->call('getSheet', [$this->taskSheet])['error'] ?? null);
    }

    private function procedureResult(string $method, array $params): array
    {
        $response = $this->call($method, $params);
        $this->assertArrayHasKey('result', $response, json_encode($response, JSON_THROW_ON_ERROR));
        return $response['result'];
    }

    private function call(string $method, array $params, string $username = 'personal-user'): array
    {
        return $this->execute(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $username);
    }

    private function execute(array $payload, string $username = 'personal-user'): array
    {
        // PHPUnit has already written CLI output, so suppress only HTTP header emission.
        $responseBuilder = $this->createPartialMock(ResponseBuilder::class, ['sendHeaders']);
        $this->container['api'] = new Server(
            json_encode($payload, JSON_THROW_ON_ERROR),
            ['PHP_AUTH_USER' => $username],
            responseBuilder: $responseBuilder,
            procedureHandler: $this->procedures
        );
        $response = $this->container['api']->execute();
        $this->assertStringNotContainsString(' 500 ', (string) $responseBuilder->getStatus());
        return json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    }

    private function loginAs(int $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
    }

    private function user(string $username): int
    {
        return $this->container['userModel']->create(['username' => $username, 'role' => Role::APP_USER]);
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
