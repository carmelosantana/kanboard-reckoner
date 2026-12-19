<?php

namespace Kanboard\Plugin\Reckoner\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Reckoner\Model\FixedClock;
use Kanboard\Plugin\Reckoner\Model\LineModel;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;

class McpSheetsTest extends Base
{
    private const TITLE = '<img src=x onerror=alert(1)>';

    private Plugin $plugin;
    private string $timezone;
    private int $project;
    private int $task;
    private int $sheet;
    private array $users = ['admin' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezone = date_default_timezone_get();
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        $this->container['reckonerClock'] = static fn () => new FixedClock('2026-11-27');
        (new SchemaHandler($this->container))->loadSchema('Reckoner');

        $this->project = $this->project('Workspace');
        $this->task = $this->task($this->project);
        foreach (['manager' => Role::PROJECT_MANAGER, 'member' => Role::PROJECT_MEMBER, 'viewer' => Role::PROJECT_VIEWER, 'custom' => 'Contributor'] as $name => $role) {
            $this->users[$name] = $this->user($name);
            if ($name === 'custom') {
                $this->container['projectRoleModel']->create($this->project, $role);
            }
            $this->container['projectUserRoleModel']->addUser($this->project, $this->users[$name], $role);
        }
        // Manages a project, but not this one.
        $this->users['outsider'] = $this->user('outsider', Role::APP_MANAGER);
        $this->container['projectUserRoleModel']->addUser($this->project('Elsewhere'), $this->users['outsider'], Role::PROJECT_MANAGER);
        $this->users['disabled'] = $this->user('disabled');
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users['disabled'], Role::PROJECT_MANAGER);

        $this->sheet = $this->container['reckonerSheetModel']->createWithLines(
            $this->task, null, self::TITLE, ['today + 10wd', '#1 + 1d'], $this->users['member'], $this->project
        );
        $this->signIn('member');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        parent::tearDown();
    }

    // Catches a missing read check, a read that needs edit rights, and a denial that tells unknown ids apart.
    public function testReadersListAndGetAndNobodyElse(): void
    {
        foreach (['admin', 'manager', 'member', 'viewer', 'custom'] as $name) {
            $this->signIn($name);
            $list = $this->call('listSheets', ['task_id' => $this->task]);
            $this->assertSame(['sheets', 'next_offset'], array_keys($list));
            $this->assertNull($list['next_offset']);
            $this->assertSame(['sheet_id', 'title', 'task_id', 'line_count', 'updated_at'], array_keys($list['sheets'][0]));
            $this->assertSame([$this->sheet, self::TITLE, $this->task, 2], array_slice(array_values($list['sheets'][0]), 0, 4));
            $this->assertSame([], $this->call('listSheets', ['project_id' => $this->project])['sheets']);
            $this->assertSame($list, $this->call('listSheets', ['project_id' => $this->project, 'include_task_sheets' => true]));

            $this->assertSame([
                'sheet_id' => $this->sheet, 'title' => self::TITLE, 'project_id' => $this->project, 'task_id' => $this->task,
                'revision' => 1, 'can_edit' => $name !== 'viewer',
                'lines' => [
                    ['n' => 1, 'expression' => 'today + 10wd', 'kind' => 'date', 'text' => '2026-12-11', 'sub' => 'Fri · in 14 days', 'error' => ''],
                    ['n' => 2, 'expression' => '#1 + 1d', 'kind' => 'date', 'text' => '2026-12-12', 'sub' => 'Sat · in 15 days', 'error' => ''],
                ],
            ], $this->call('getSheet', ['sheet_id' => $this->sheet]), $name);
        }

        foreach (['outsider', 'disabled', 'signed_out'] as $name) {
            $this->signIn($name);
            $this->assertDenied('listSheets', ['task_id' => $this->task]);
            $this->assertDenied('listSheets', ['project_id' => $this->project]);
            $this->assertDenied('getSheet', ['sheet_id' => $this->sheet]);
        }
        $this->signIn('admin');
        $this->assertDenied('listSheets', ['task_id' => 999999]);
        $this->assertDenied('listSheets', ['project_id' => 999999]);
        $this->assertDenied('getSheet', ['sheet_id' => 999999]);
    }

    // Catches a viewer's write, a stranger's write, and a check made after the first row changed.
    public function testOnlyMembersAndUpWrite(): void
    {
        $before = $this->rows();
        foreach (['viewer', 'outsider', 'disabled', 'signed_out'] as $name) {
            $this->signIn($name);
            $this->assertDenied('createSheet', ['task_id' => $this->task, 'title' => 'New']);
            $this->assertDenied('createSheet', ['project_id' => $this->project, 'title' => 'New']);
            $this->assertDenied('replaceLines', ['sheet_id' => $this->sheet, 'revision' => 1, 'lines' => ['1']]);
            $this->assertDenied('renameSheet', ['sheet_id' => $this->sheet, 'title' => 'New']);
        }
        $this->signIn('admin');
        $this->assertDenied('createSheet', ['task_id' => 999999, 'title' => 'New']);
        $this->assertDenied('replaceLines', ['sheet_id' => 999999, 'revision' => 1, 'lines' => ['1']]);
        $this->assertDenied('renameSheet', ['sheet_id' => 999999, 'title' => 'New']);
        $this->assertSame($before, $this->rows());

        foreach (['member', 'manager', 'custom', 'admin'] as $i => $name) {
            $this->signIn($name);
            $made = $this->call('createSheet', ['project_id' => $this->project, 'title' => "By $name", 'lines' => ['2 + 3', '#1 * 2', '1 +']]);
            $this->assertSame(["By $name", $this->project, null, 1, true], [$made['title'], $made['project_id'], $made['task_id'], $made['revision'], $made['can_edit']]);
            $this->assertSame(['5', '10', ''], array_column($made['lines'], 'text'));
            $this->assertNotSame('', $made['lines'][2]['error']);
            $this->assertStringContainsString('sheet_id='.$made['sheet_id'], $made['url']);
            $this->assertSame($this->users[$name], (int) $this->container['reckonerSheetModel']->get($made['sheet_id'])['created_by']);
            $this->assertNull($this->call('createSheet', ['task_id' => $this->task, 'title' => "By $name"])['lines'][0] ?? null);

            $edited = $this->call('replaceLines', ['sheet_id' => $this->sheet, 'revision' => $i + 1, 'lines' => ["$i + 1"]]);
            $this->assertSame([$i + 2, [(string) ($i + 1)]], [$edited['revision'], array_column($edited['lines'], 'text')]);
            $renamed = $this->call('renameSheet', ['sheet_id' => $this->sheet, 'title' => "Named by $name"]);
            $this->assertSame(["Named by $name", $edited['lines']], [$renamed['title'], $renamed['lines']]);
        }
    }

    // Catches picking an owner when both or neither are given.
    public function testListAndCreateNeedExactlyOneOwner(): void
    {
        $before = $this->rows();
        foreach ([[], ['project_id' => $this->project, 'task_id' => $this->task]] as $owner) {
            $this->assertSame('Give either project_id or task_id.', $this->refusal('listSheets', $owner));
            $this->assertSame('Give either project_id or task_id.', $this->refusal('createSheet', $owner + ['title' => 'New']));
        }
        $this->assertSame($before, $this->rows());
    }

    // Catches overwriting a newer sheet, and a lost-update error that reaches the caller as "tool failed".
    public function testStaleRevisionIsRefused(): void
    {
        $this->call('replaceLines', ['sheet_id' => $this->sheet, 'revision' => 1, 'lines' => ['1']]);
        $before = $this->rows();
        foreach ([1, 3] as $revision) {
            $this->assertStringContainsString('changed', $this->refusal('replaceLines', ['sheet_id' => $this->sheet, 'revision' => $revision, 'lines' => ['2']]));
        }
        $this->assertSame($before, $this->rows());
        $this->assertSame(3, $this->call('replaceLines', ['sheet_id' => $this->sheet, 'revision' => 2, 'lines' => []])['revision']);
    }

    // Catches an off-by-one in each limit, and a limit that leaves a half-written sheet.
    public function testLimitsAreRefusedWithTheirReason(): void
    {
        $full = array_fill(0, 200, '1');
        $long = '//'.str_repeat('é', 498);
        $this->assertCount(200, $this->call('replaceLines', ['sheet_id' => $this->sheet, 'revision' => 1, 'lines' => $full])['lines']);
        $this->assertSame($long, $this->call('replaceLines', ['sheet_id' => $this->sheet, 'revision' => 2, 'lines' => [$long]])['lines'][0]['expression']);
        $this->assertSame([200, 1], [count($this->call('evaluateLines', ['lines' => $full])['lines']), count($this->call('evaluateLines', ['lines' => [$long]])['lines'])]);

        $before = $this->rows();
        foreach ([['Too many lines', [...$full, '1']], ['too long', ['1', $long.'x']]] as [$reason, $lines]) {
            $this->assertStringContainsString($reason, $this->refusal('replaceLines', ['sheet_id' => $this->sheet, 'revision' => 3, 'lines' => $lines]));
            $this->assertStringContainsString($reason, $this->refusal('createSheet', ['task_id' => $this->task, 'title' => 'New', 'lines' => $lines]));
            $this->assertStringContainsString($reason, $this->refusal('evaluateLines', ['lines' => $lines]));
        }
        $this->assertSame($before, $this->rows());

        for ($i = 1; $i < 50; ++$i) {
            $this->call('createSheet', ['task_id' => $this->task, 'title' => 'Sheet']);
        }
        $this->assertSame('Too many sheets for this owner.', $this->refusal('createSheet', ['task_id' => $this->task, 'title' => 'Sheet 51']));
    }

    // Catches an evaluate that stores something, differs from a saved sheet, or works signed out.
    public function testEvaluateMatchesASavedSheetAndWritesNothing(): void
    {
        $lines = ['// Budget', '240 + 15%', '#2 * 2', '', '#9', 'today + 10wd'];
        $before = $this->rows();
        $this->signIn('outsider');
        $evaluated = $this->call('evaluateLines', ['lines' => $lines])['lines'];
        $this->assertSame($before, $this->rows());
        $this->assertSame(['note', 'number', 'number', 'empty', 'error', 'date'], array_column($evaluated, 'kind'));

        $this->signIn('member');
        $this->assertSame($evaluated, $this->call('createSheet', ['task_id' => $this->task, 'title' => 'Saved', 'lines' => $lines])['lines']);
        foreach (['signed_out', 'disabled'] as $name) {
            $this->signIn($name);
            $this->assertDenied('evaluateLines', ['lines' => ['1']]);
        }
    }

    // Catches a lost last page: the model serves at most 50 rows, so asking it for 51 says nothing about a 51st.
    public function testListsPage(): void
    {
        $sheets = $this->container['reckonerSheetModel'];
        for ($i = 0; $i < 50; ++$i) {
            $ids[] = $sheets->createForProject($this->project, 'Sheet', 1, $this->project);
        }
        $first = $this->call('listSheets', ['project_id' => $this->project, 'include_task_sheets' => true]);
        $this->assertSame([$ids, 50], [array_column($first['sheets'], 'sheet_id'), $first['next_offset']]);
        $last = $this->call('listSheets', ['project_id' => $this->project, 'include_task_sheets' => true, 'offset' => 50]);
        $this->assertSame([[$this->sheet], null], [array_column($last['sheets'], 'sheet_id'), $last['next_offset']]);
        $this->assertNull($this->call('listSheets', ['project_id' => $this->project])['next_offset']);

        $second = $sheets->createForTask($this->task, 'Second', 1, $this->project);
        $page = $this->call('listSheets', ['task_id' => $this->task, 'limit' => 1]);
        $this->assertSame([[$this->sheet], 1], [array_column($page['sheets'], 'sheet_id'), $page['next_offset']]);
        $page = $this->call('listSheets', ['task_id' => $this->task, 'limit' => 1, 'offset' => 1]);
        $this->assertSame([[$second], null], [array_column($page['sheets'], 'sheet_id'), $page['next_offset']]);
    }

    // Catches reading the clock in the server's timezone.
    public function testTodayFollowsTheCallersTimezone(): void
    {
        // One of these two zones is always a day ahead of the other.
        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zone) {
            $this->container['userModel']->update(['id' => $this->users['member'], 'timezone' => $zone]);
            $this->signIn('member');
            date_default_timezone_set('UTC');
            // Each request builds its services again, the clock among them.
            foreach (preg_grep('/^reckoner/', $this->container->keys()) as $service) {
                unset($this->container[$service]);
            }
            $this->plugin->initialize();
            $now = new \DateTimeImmutable('now', new \DateTimeZone($zone));
            $this->assertSame($now->format('Y-m-d'), $this->call('evaluateLines', ['lines' => ['today']])['lines'][0]['text']);
            $updated = $this->call('listSheets', ['task_id' => $this->task])['sheets'][0]['updated_at'];
            $this->assertStringEndsWith($now->format('P'), $updated);
        }
    }

    // Catches returning lines, or writing, after the task left the project the caller was checked for.
    public function testATaskThatMovesMidCallIsDenied(): void
    {
        foreach (['getSheet' => [], 'replaceLines' => ['revision' => 1, 'lines' => ['9']]] as $handler => $args) {
            $task = $this->task($this->project);
            $sheet = $this->container['reckonerSheetModel']->createWithLines($task, null, 'Moving', ['1'], 1, $this->project);
            $destination = $this->project('Destination '.$handler);
            unset($this->container['reckonerLineModel']);
            $this->container['reckonerLineModel'] = function () use ($task, $destination) {
                $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject($task, $destination));
                return new LineModel($this->container);
            };
            $this->assertDenied($handler, ['sheet_id' => $sheet] + $args);
            $this->assertSame(['1'], $this->container['reckonerLineModel']->expressions($sheet));
        }
    }

    private function call(string $handler, array $args): array
    {
        return $this->plugin->getMcpHandlers()[$handler]($args);
    }

    private function assertDenied(string $handler, array $args): void
    {
        try {
            $this->call($handler, $args);
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail("$handler was not denied");
    }

    private function refusal(string $handler, array $args): string
    {
        try {
            $this->call($handler, $args);
        } catch (InvalidArgumentException $error) {
            return $error->getMessage();
        }
        $this->fail("$handler was not refused");
    }

    private function rows(): array
    {
        return [$this->container['db']->table('reckoner_sheets')->asc('id')->findAll(), $this->container['db']->table('reckoner_lines')->asc('id')->findAll()];
    }

    private function signIn(string $name): void
    {
        if ($name === 'signed_out') {
            unset($_SESSION['user']);
            return;
        }
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->users[$name]));
        if ($name === 'disabled') {
            $this->container['userModel']->disable($this->users[$name]);
        }
    }

    private function user(string $username, string $role = Role::APP_USER): int
    {
        return $this->container['userModel']->create(['username' => $username, 'role' => $role]);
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
