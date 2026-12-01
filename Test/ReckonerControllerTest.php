<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Reckoner\Controller\ReckonerController;
use Kanboard\Plugin\Reckoner\Model\FixedClock;
use Kanboard\Plugin\Reckoner\Model\Limits;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;

class ReckonerControllerTest extends Base
{
    private int $project;
    private int $task;
    private int $member;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        $this->container['reckonerClock'] = static fn () => new FixedClock('2026-11-27');
        (new SchemaHandler($this->container))->loadSchema('Reckoner');

        $this->project = (int) $this->container['projectModel']->create(['name' => 'Workspace']);
        $this->task = $this->container['taskCreationModel']->create(['title' => 'Task', 'project_id' => $this->project]);
        $this->member = $this->addUser('member', Role::PROJECT_MEMBER);
        $this->loginAs($this->member);
        $this->token = $this->container['token']->getReusableCSRFToken();
    }

    public function testInvalidCsrfStopsBeforeResolvingEvaluatorOrSheetAccess(): void
    {
        foreach (['reckonerEvaluator', 'reckonerSheetAccess'] as $service) {
            $this->container[$service] = static fn () => throw new \LogicException('Resolved before CSRF validation');
        }

        foreach ([[], ['csrf_token' => 'bad'], ['csrf_token' => []]] as $headers) {
            $this->call('evaluate', $headers + ['expression' => '2+2'], 403);
            $this->call('saveTape', $headers + array_diff_key($this->tape(), ['csrf_token' => true]), 403);
        }
        $this->assertSame([], $this->container['reckonerSheetModel']->listForTask($this->task));
    }

    public function testGetIsForbiddenBeforeReadingTheBody(): void
    {
        $request = $this->createPartialMock(Request::class, ['isPost']);
        $request->method('isPost')->willReturn(false);
        $this->container['request'] = $request;

        foreach (['evaluate', 'saveTape'] as $action) {
            $controller = $this->controller();
            $controller->expects($this->never())->method('readJsonInput');
            try {
                $controller->$action();
                $this->fail("$action accepted GET");
            } catch (AccessForbiddenException) {
                $this->assertSame([], $this->container['reckonerSheetModel']->listForTask($this->task));
            }
        }
    }

    public function testBodyLimitAndMalformedRequests(): void
    {
        $this->call('evaluate', str_repeat('x', 200_000), 413);
        $this->call('saveTape', str_repeat('x', 200_000), 413);
        foreach (['[]', 'null', '{"x":"'.chr(255).'"}', '{"a":{"b":{"c":{"d":1}}}}'] as $body) {
            $this->call('evaluate', $body, 400);
        }
        foreach ([
            ['expression' => []],
            ['lines' => (object) ['0' => '1']],
            ['lines' => ['1', []]],
            ['lines' => array_fill(0, 201, '1')],
            ['expression' => '1', 'lines' => []],
            ['expression' => '1', 'unknown' => 1],
        ] as $body) {
            $this->call('evaluate', $body + ['csrf_token' => $this->token], 400);
        }
    }

    public function testEvaluatesTypedResultsAndSheetReferences(): void
    {
        $this->assertSame(
            ['kind' => 'duration', 'text' => '4.25 h', 'sub' => '4h 15m · decimal hours'],
            $this->call('evaluate', ['csrf_token' => $this->token, 'expression' => '1:45 + 2h30m'], 200)
        );

        foreach ([str_repeat('1', 501), '9^9^9', str_repeat('(', 500), '1e309', "1\0+2"] as $expression) {
            $result = $this->call('evaluate', ['csrf_token' => $this->token, 'expression' => $expression], 200);
            $this->assertSame('error', $result['kind']);
            $this->assertNotEmpty($result['error']);
        }

        $result = $this->call('evaluate', ['csrf_token' => $this->token, 'lines' => ['today + 10wd', '#1 + 1d']], 200);
        $this->assertSame(['2026-12-11', '2026-12-12'], array_column($result['lines'], 'text'));
    }

    public function testSaveTapeChecksViewerAndMismatchedProjectBeforeWriting(): void
    {
        $other = (int) $this->container['projectModel']->create(['name' => 'Other']);
        $this->container['projectUserRoleModel']->addUser($other, $this->member, Role::PROJECT_MEMBER);
        $this->loginAs($this->addUser('viewer', Role::PROJECT_VIEWER));
        $this->call('saveTape', $this->tape(), 403);
        $this->loginAs($this->member);
        $mismatch = $this->call('saveTape', $this->tape() + ['project_id' => $other], 404);
        $unknown = $this->call('saveTape', ['task_id' => 999999] + $this->tape(), 404);
        $this->assertSame($unknown, $mismatch);
        $this->assertSame([], $this->container['reckonerSheetModel']->listForTask($this->task));
    }

    public function testMemberSavesTaskAndProjectTapes(): void
    {
        foreach ([$this->tape(), ['project_id' => $this->project] + array_diff_key($this->tape(), ['task_id' => true])] as $body) {
            $result = $this->call('saveTape', $body, 200);
            $sheet = $this->container['reckonerSheetModel']->get($result['sheet_id']);
            $this->assertSame($body['task_id'] ?? null, $sheet['task_id']);
            $this->assertSame(empty($body['task_id']) ? $this->project : null, $sheet['project_id']);
            $this->assertSame($body['title'], $sheet['title']);
            $this->assertSame($body['lines'], $this->container['reckonerLineModel']->expressions($sheet['id']));
            $this->assertStringContainsString('plugin=Reckoner', $result['url']);
        }
    }

    public function testSaveTapeReturnsNotFoundWhenTaskMovesAfterAuthorization(): void
    {
        $other = (int) $this->container['projectModel']->create(['name' => 'Other']);
        $model = $this->container['reckonerSheetModel'];
        unset($this->container['reckonerSheetModel']);
        $this->container['reckonerSheetModel'] = function () use ($model, $other) {
            $this->assertTrue($this->container['db']->table('tasks')->eq('id', $this->task)
                ->update(['project_id' => $other]));
            return $model;
        };

        $this->assertSame(['error' => 'Page not found'], $this->call('saveTape', $this->tape(), 404));
        $this->assertSame([], $model->listForTask($this->task));
    }

    public function testSaveTapeReturnsFixedValidationMessages(): void
    {
        $this->assertSame(['error' => 'Check the sheet owner, title and expressions.'],
            $this->call('saveTape', ['title' => "bad\0title"] + $this->tape(), 400));
        $this->assertSame(['error' => 'Check the number of sheets and the length of the expressions.'],
            $this->call('saveTape', ['lines' => [str_repeat('x', 501)]] + $this->tape(), 400));
        $this->assertSame([], $this->container['reckonerSheetModel']->listForTask($this->task));
    }

    private function tape(): array
    {
        return ['csrf_token' => $this->token, 'task_id' => $this->task, 'title' => '<img src=x onerror=alert(1)>', 'lines' => ['1+2', '2+3']];
    }

    private function addUser(string $name, string $role): int
    {
        $user = $this->container['userModel']->create(['username' => $name, 'role' => Role::APP_USER]);
        $this->container['projectUserRoleModel']->addUser($this->project, $user, $role);
        return $user;
    }

    private function loginAs(int $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
    }

    private function controller(): ReckonerController
    {
        return $this->getMockBuilder(ReckonerController::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['readJsonInput'])->getMock();
    }

    private function call(string $action, array|string $body, int $status): array
    {
        $request = $this->createPartialMock(Request::class, ['isPost']);
        $request->method('isPost')->willReturn(true);
        $this->container['request'] = $request;
        $payload = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
        $result = [];
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('json')->with($this->isType('array'), $status)
            ->willReturnCallback(static function (array $data) use (&$result) { $result = $data; });
        $this->container['response'] = $response;

        $controller = $this->controller();
        $controller->expects($this->once())->method('readJsonInput')->with(Limits::BODY_MAX_BYTES + 1)
            ->willReturn(substr($payload, 0, Limits::BODY_MAX_BYTES + 1));
        $controller->$action();

        return $result;
    }
}
