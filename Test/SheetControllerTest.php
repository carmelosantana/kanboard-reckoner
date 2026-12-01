<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Base as PluginBase;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Authorization;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Reckoner\Controller\SheetController;
use Kanboard\Plugin\Reckoner\Model\LineModel;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;

class SheetControllerTest extends Base
{
    private const TITLE = '<img src=x onerror=alert(1)>';
    private const HOOK = 'template:task:show:before-internal-links';
    private int $project;
    private int $otherProject;
    private int $task;
    private int $otherTask;
    private int $sheet;
    private int $foreignSheet;
    private int $member;
    private int $viewer;
    private array $response;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        $this->container['pluginLoader'] = $this->createStub(Loader::class);
        (new SchemaHandler($this->container))->loadSchema('Reckoner');

        $this->project = $this->container['projectModel']->create(['name' => 'First']);
        $this->otherProject = $this->container['projectModel']->create(['name' => 'Second']);
        $this->task = $this->newTask($this->project);
        $this->otherTask = $this->newTask($this->project);
        $foreignTask = $this->newTask($this->otherProject);
        $this->member = $this->newUser('member', Role::PROJECT_MEMBER);
        $this->viewer = $this->newUser('viewer', Role::PROJECT_VIEWER);
        $this->container['projectUserRoleModel']->addUser($this->otherProject, $this->member, Role::PROJECT_MEMBER);
        $this->login($this->member);

        $model = $this->container['reckonerSheetModel'];
        $this->sheet = $model->createWithLines($this->task, null, self::TITLE, [self::TITLE, '2+3', '// Note'], $this->member, $this->project);
        $this->foreignSheet = $model->createForTask($foreignTask, 'Foreign sheet', $this->member, $this->otherProject);
    }

    public function testTaskHookUsesCoreTableAndRendersEscapedInlineEditor(): void
    {
        $html = $this->taskSection($this->sheet);
        $this->assertStringContainsString('table-striped', $html);
        foreach (['Lines', 'Last result', 'Updated', '>3<', '>5<', 'New sheet', 'Rename', 'Delete', 'name="lines"', 'name="revision"', 'name="csrf_token"'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('reckoner_sheet='.$this->sheet, $html);
        $this->assertSafeHtml($html, 3);
    }

    public function testTaskHookOmitsSheetsThatMovedAfterAuthorization(): void
    {
        $model = $this->container['reckonerSheetModel'];
        unset($this->container['reckonerSheetModel']);
        $this->container['reckonerSheetModel'] = function () use ($model) {
            $this->moveTask();
            return $model;
        };

        $html = $this->taskSection($this->sheet);
        $this->assertSame($this->otherProject, $model->get($this->sheet)['owner_project_id']);
        $this->assertStringNotContainsString('reckoner_sheet='.$this->sheet, $html);
        $this->assertStringNotContainsString('&lt;img src=x', $html);
    }

    public function testTaskHookShowsPlaceholderAfterSummaryBudgetAndStillEvaluatesSelectedSheet(): void
    {
        $model = $this->container['reckonerSheetModel'];
        $task = $this->newTask($this->project);
        $lines = [...array_fill(0, 199, '// note'), '40 + 2'];
        for ($i = 1; $i <= 11; $i++) {
            $sheet = $model->createWithLines($task, null, 'Estimate '.$i, $lines, $this->member, $this->project);
        }

        $html = $this->taskSection($sheet, $task);
        $this->assertSame(1, substr_count($html, '<td>Open to calculate</td>'));
        $this->assertSame(10, substr_count($html, '<td>42</td>'));
        $this->assertStringContainsString('<h2 id="reckoner-sheet-title">Estimate 11</h2>', $html);
        $this->assertStringContainsString('<th scope="row">200</th>', $html);
        $this->assertStringContainsString('<output>42</output>', $html);
    }

    public function testTaskHookDropsUnselectedSummaryWhenTaskMovesDuringLineRead(): void
    {
        $this->moveTaskWhenLineModelResolves();

        $html = $this->taskSection(0);
        $this->assertStringNotContainsString('reckoner_sheet='.$this->sheet, $html);
        $this->assertStringNotContainsString('>5<', $html);
    }

    public function testTaskHookClearsSelectionWhenTaskMovesAfterAuthorization(): void
    {
        $authorization = $this->container['projectAuthorization'];
        $readChecks = 0;
        $stub = $this->createMock(Authorization::class);
        $stub->method('isAllowed')->willReturnCallback(function ($controller, $method, $role) use ($authorization, &$readChecks) {
            if ($controller === 'ProjectViewController' && $method === 'show' && ++$readChecks === 2) {
                $this->moveTask();
            }
            return $authorization->isAllowed($controller, $method, $role);
        });
        unset($this->container['projectAuthorization']);
        $this->container['projectAuthorization'] = $stub;

        $html = $this->taskSection($this->sheet);
        $this->assertStringNotContainsString('id="reckoner-sheet-editor"', $html);
        $this->assertStringNotContainsString('>5<', $html);
    }

    /** @dataProvider sheetReadActions */
    public function testSheetReadReturnsNotFoundWhenTaskMovesDuringLineRead(string $action): void
    {
        $this->moveTaskWhenLineModelResolves();

        $this->assertDenied(PageNotFoundException::class,
            fn () => $this->call($action, $this->context() + ['id' => $this->sheet]));
    }

    public static function sheetReadActions(): array
    {
        return [['show'], ['read'], ['markdown']];
    }

    public function testEditReturnsNotFoundWhenTaskMovesBetweenReadAndEditChecks(): void
    {
        $authorization = $this->container['projectAuthorization'];
        unset($this->container['projectAuthorization']);
        $this->container['projectAuthorization'] = function () use ($authorization): Authorization {
            $this->moveTask();
            return $authorization;
        };

        $this->assertDenied(PageNotFoundException::class, fn () => $this->call('rename', $this->context()));
    }

    public function testFullPageAndReaderUseSameEscapedEditor(): void
    {
        $full = $this->call('show', $this->context(), ajax: false);
        $fragment = $this->call('read', ['id' => $this->sheet, 'project_id' => $this->project]);
        $this->assertStringContainsString('<!DOCTYPE html>', $full[1]);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $fragment[1]);
        foreach ([$full, $fragment] as $response) {
            $this->assertSame('html', $response[0]);
            $this->assertStringContainsString('name="lines"', $response[1]);
            $this->assertSafeHtml($response[1], 2);
        }
    }

    public function testViewerCanReadButCannotEdit(): void
    {
        $this->login($this->viewer);
        $html = $this->taskSection($this->sheet);
        foreach (['New sheet', 'Rename', 'Delete', 'name="lines"'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
        $this->assertSafeHtml($html, 3);
        foreach (['save', 'remove'] as $action) {
            $this->assertDenied(AccessForbiddenException::class, fn () =>
                $this->call($action, $this->context(), $this->form(['lines' => '9', 'revision' => '1'])));
        }
        $this->assertSame(['json', ['error' => 'Access Forbidden'], 403], $this->call('save', $this->context(), json: $this->json()));
        $this->assertOriginalSheet();
    }

    public function testMismatchedAndUnknownIdsHaveTheSameResponse(): void
    {
        $contexts = [
            $this->context() + ['task_id' => $this->otherTask],
            ['sheet_id' => $this->foreignSheet, 'project_id' => $this->project],
            ['sheet_id' => 9999, 'project_id' => $this->project],
            ['sheet_id' => $this->sheet, 'project_id' => ['invalid']],
        ];
        foreach ($contexts as $params) {
            foreach (['show', 'save', 'confirm', 'remove', 'markdown', 'read'] as $action) {
                $query = $params;
                if ($action === 'read') {
                    $query['id'] = $query['sheet_id'];
                    unset($query['sheet_id']);
                }
                $post = in_array($action, ['save', 'remove'], true) ? $this->form(['lines' => '9', 'revision' => '1']) : null;
                $this->assertDenied(PageNotFoundException::class, fn () => $this->call($action, $query, $post));
            }
            $body = $this->json();
            $body['sheet_id'] = $params['sheet_id'];
            unset($params['sheet_id']);
            $this->assertSame(['json', ['error' => 'Page not found'], 404], $this->call('save', $params, json: $body));
        }

        $this->assertSame($this->taskSection(9999), $this->taskSection($this->foreignSheet));
        $this->assertSame($this->taskSection(9999, $this->otherTask), $this->taskSection($this->sheet, $this->otherTask));
        $this->assertOriginalSheet();
    }

    public function testGetAndInvalidCsrfDoNotResolveTargets(): void
    {
        $this->container['reckonerSheetAccess'] = static fn () => throw new \LogicException('Target resolved before CSRF validation');
        foreach (['save', 'remove'] as $action) {
            $this->assertDenied(AccessForbiddenException::class, fn () => $this->call($action, $this->context()));
        }
        foreach (['create', 'rename', 'save', 'remove'] as $action) {
            foreach ([[], ['csrf_token' => 'bad'], ['csrf_token' => []]] as $post) {
                $this->assertDenied(AccessForbiddenException::class, fn () => $this->call($action, $this->context(), $post));
            }
        }
        foreach ([null, 'bad', []] as $token) {
            $body = $this->json();
            unset($body['csrf_token']);
            if ($token !== null) {
                $body['csrf_token'] = $token;
            }
            $this->assertSame(['json', ['error' => 'Access Forbidden'], 403], $this->call('save', [], json: $body));
        }
        $this->assertOriginalSheet();
    }

    public function testCreateAndRenameFormsAndPostOnlyRemoval(): void
    {
        $owner = ['task_id' => $this->task, 'project_id' => $this->project];
        $this->assertStringContainsString('method="post"', $this->call('create', $owner + ['title' => 'ignored'])[1]);
        $this->assertCount(1, $this->container['reckonerSheetModel']->listForTask($this->task));
        $this->assertDenied(PageNotFoundException::class, fn () =>
            $this->call('create', ['task_id' => $this->task, 'project_id' => $this->otherProject], $this->form(['title' => 'Wrong owner'])));
        $this->assertSame('redirect', $this->call('create', $owner, $this->form(['title' => 'New sheet']))[0]);
        $sheets = $this->container['reckonerSheetModel']->listForTask($this->task);
        $this->assertSame([self::TITLE, 'New sheet'], array_column($sheets, 'title'));
        $this->assertNull($sheets[1]['project_id']);
        $this->assertSame('redirect', $this->call('create', ['project_id' => $this->project], $this->form(['title' => 'Project sheet']))[0]);
        $this->assertSame(['Project sheet'], array_column($this->container['reckonerSheetModel']->listForProject($this->project, false), 'title'));

        $this->assertSafeHtml($this->call('rename', $this->context())[1], 1);
        $this->assertSame('redirect', $this->call('rename', $this->context(), $this->form(['title' => 'Renamed']))[0]);
        $this->assertSame('Renamed', $this->container['reckonerSheetModel']->get($this->sheet)['title']);
        $this->assertStringContainsString('method="post"', $this->call('confirm', $this->context())[1]);
        $this->assertSame('redirect', $this->call('remove', $this->context(), $this->form())[0]);
        $this->assertNull($this->container['reckonerSheetModel']->get($this->sheet));
    }

    public function testStaleRevisionCannotOverwriteFormOrJsonAndValidSavesEvaluate(): void
    {
        $stale = $this->call('save', $this->context(), $this->form(['lines' => '9', 'revision' => '2']));
        $this->assertSame(409, $stale[2]);
        $this->assertStringContainsString('This sheet changed; reload', $stale[1]);
        $this->assertSame(['json', ['error' => 'This sheet changed; reload.'], 409],
            $this->call('save', $this->context(), json: array_replace($this->json(), ['revision' => 2])));
        $this->assertOriginalSheet();

        $saved = $this->call('save', $this->context() + ['task_id' => $this->task], $this->form(['lines' => "1+2\r\n#1*2", 'revision' => '1']));
        $this->assertSame('redirect', $saved[0]);
        $this->assertStringContainsString('reckoner_sheet='.$this->sheet, $saved[1]);
        $this->assertSame(['1+2', '#1*2'], $this->container['reckonerLineModel']->expressions($this->sheet));
        $saved = $this->call('save', $this->context(), json: array_replace($this->json(), ['revision' => 2]));
        $this->assertSame(200, $saved[2]);
        $this->assertSame(3, $saved[1]['revision']);
        $this->assertSame(['4', '8'], array_column($saved[1]['lines'], 'text'));
        $markdown = $this->call('markdown', $this->context());
        $this->assertSame('text', $markdown[0]);
        $this->assertStringContainsString('| 2\\+2 | 4 |', $markdown[1]);
    }

    public function testJsonSaveReturnsNotFoundWhenTaskMovesAfterAuthorization(): void
    {
        $this->moveTaskWhenLineModelResolves();

        $response = $this->call('save', $this->context(), json: $this->json());
        $this->assertSame(['json', ['error' => 'Page not found'], 404], $response);
        $this->assertOriginalSheet();
    }

    public function testSheetMutationsReturnFixedValidationMessages(): void
    {
        $owner = ['task_id' => $this->task, 'project_id' => $this->project];
        foreach (['create' => $owner, 'rename' => $this->context()] as $action => $context) {
            $this->assertSame(['text', 'Enter a valid sheet title.', 400],
                $this->call($action, $context, $this->form(['title' => "bad\0title"])));
        }
        foreach ([
            'bad'."\0" => 'Expressions must be valid UTF-8 text without NUL bytes.',
            str_repeat('x', 501) => 'Reduce the number or length of the expressions.',
        ] as $expression => $message) {
            $this->assertSame(['text', $message, 400], $this->call('save', $this->context(),
                $this->form(['lines' => $expression, 'revision' => '1'])));
            $this->assertSame(['json', ['error' => $message], 400], $this->call('save', $this->context(),
                json: array_replace($this->json(), ['lines' => [$expression]])));
        }
        $this->assertCount(1, $this->container['reckonerSheetModel']->listForTask($this->task));
        $this->assertOriginalSheet();
    }

    public function testHarborConfirmationUsesKitDialog(): void
    {
        $plugin = $this->createMock(PluginBase::class);
        $plugin->method('getPluginVersion')->willReturn('2.5.0');
        $loader = $this->createMock(Loader::class);
        $loader->method('getPlugins')->willReturn(['Harbor' => $plugin]);
        $this->container['pluginLoader'] = $loader;
        $html = $this->call('confirm', $this->context())[1];
        $this->assertStringContainsString('data-popup-preset="dialog"', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertSafeHtml($html, 1);
        $this->assertOriginalSheet();
    }

    private function moveTaskWhenLineModelResolves(): void
    {
        unset($this->container['reckonerLineModel']);
        $this->container['reckonerLineModel'] = function () {
            $this->moveTask();
            return new LineModel($this->container);
        };
    }

    private function moveTask(): void
    {
        $this->assertTrue($this->container['db']->table('tasks')->eq('id', $this->task)
            ->update(['project_id' => $this->otherProject]));
    }

    private function assertSafeHtml(string $html, int $occurrences): void
    {
        $this->assertStringNotContainsString(self::TITLE, $html);
        $this->assertGreaterThanOrEqual($occurrences, substr_count($html, '&lt;img src=x onerror=alert(1)&gt;'));
    }

    private function assertDenied(string $exception, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected $exception");
        } catch (AccessForbiddenException | PageNotFoundException $error) {
            $this->assertInstanceOf($exception, $error);
        }
    }

    private function assertOriginalSheet(): void
    {
        $this->assertSame(1, (int) $this->container['reckonerSheetModel']->get($this->sheet)['revision']);
        $this->assertSame([self::TITLE, '2+3', '// Note'], $this->container['reckonerLineModel']->expressions($this->sheet));
    }

    private function newTask(int $project): int
    {
        return $this->container['taskCreationModel']->create(['title' => 'Task', 'project_id' => $project]);
    }

    private function newUser(string $name, string $projectRole): int
    {
        $user = $this->container['userModel']->create(['username' => $name, 'role' => Role::APP_USER]);
        $this->container['projectUserRoleModel']->addUser($this->project, $user, $projectRole);
        return $user;
    }

    private function login(int $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
    }

    private function context(): array
    {
        return ['sheet_id' => $this->sheet, 'project_id' => $this->project];
    }

    private function form(array $fields = []): array
    {
        return $fields + ['csrf_token' => $this->container['token']->getCSRFToken()];
    }

    private function json(): array
    {
        return ['csrf_token' => $this->container['token']->getReusableCSRFToken(), 'sheet_id' => $this->sheet, 'revision' => 1, 'lines' => ['2+2', '#1*2']];
    }

    private function taskSection(int $selected, ?int $taskId = null): string
    {
        $this->request(['reckoner_sheet' => $selected]);
        $task = $this->container['taskFinderModel']->getById($taskId ?? $this->task);
        $project = $this->container['projectModel']->getById($this->project);
        return $this->container['helper']->hook->render(self::HOOK, compact('task', 'project'));
    }

    private function request(array $query, ?array $post = null, bool $json = false, bool $ajax = true): void
    {
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post !== null || $json ? 'POST' : 'GET',
            'CONTENT_TYPE' => $json ? 'application/json; charset=UTF-8' : '',
            'HTTP_X_REQUESTED_WITH' => $ajax ? 'XMLHttpRequest' : '',
        ], $query, $post ?? []);
    }

    private function call(string $action, array $query, ?array $post = null, ?array $json = null, bool $ajax = true): array
    {
        $this->request($query, $post, $json !== null, $ajax);
        $this->response = [];
        $response = $this->createMock(Response::class);
        foreach (['html', 'json', 'text', 'redirect'] as $method) {
            $response->method($method)->willReturnCallback(function ($data, $status = 200) use ($method): void {
                $this->response = [$method, $data, $status];
            });
        }
        $this->container['response'] = $response;
        $controller = $this->getMockBuilder(SheetController::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['readJsonInput'])->getMock();
        $controller->method('readJsonInput')->willReturn($json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR));
        $controller->$action();
        return $this->response;
    }
}
