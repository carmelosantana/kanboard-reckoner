<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Base as CoreBase;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Base as PluginBase;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Reckoner\Controller\ProjectSheetController;
use Kanboard\Plugin\Reckoner\Controller\SheetController;
use Kanboard\Plugin\Reckoner\Model\LineModel;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;

class ProjectSheetControllerTest extends Base
{
    private const TITLE = '<img src=x onerror=alert(1)>';
    private int $project;
    private int $otherProject;
    private int $task;
    private int $otherTask;
    private int $sheet;
    private int $taskSheet;
    private int $otherTaskSheet;
    private int $foreignSheet;
    private int $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        $this->setHarbor(null);
        $this->container['helper']->register('kit', ProjectSheetRecordingKit::class);
        (new SchemaHandler($this->container))->loadSchema('Reckoner');

        $this->project = $this->container['projectModel']->create(['name' => 'First']);
        $this->otherProject = $this->container['projectModel']->create(['name' => 'Second']);
        $this->task = $this->newTask('Estimate');
        $this->otherTask = $this->newTask(self::TITLE);
        $this->newTask('No sheets');
        $member = $this->newUser('member', Role::PROJECT_MEMBER);
        $this->viewer = $this->newUser('viewer', Role::PROJECT_VIEWER);
        $this->container['projectUserRoleModel']->addUser($this->otherProject, $member, Role::PROJECT_MEMBER);
        $this->login($member);

        $model = $this->container['reckonerSheetModel'];
        $this->sheet = $model->createWithLines(null, $this->project, self::TITLE, ['2+3', '// Note'], $member, $this->project);
        $this->taskSheet = $model->createWithLines($this->task, null, 'Estimate sheet', ['6*7'], $member, $this->project);
        $this->otherTaskSheet = $model->createForTask($this->otherTask, 'Other source', $member, $this->project);
        $this->foreignSheet = $model->createForProject($this->otherProject, 'Foreign sheet', $member, $this->otherProject);
    }

    public function testHarbor26ReceivesSourcesItemsReaderAndPhoneNavigation(): void
    {
        $this->setHarbor('2.6.0');
        $html = $this->page(['item' => $this->sheet]);
        [$key, $data, $options] = $this->kit()->call;
        $this->assertSame('reckoner.sheets', $key);
        $this->assertStringContainsString('<div data-slot="pane-page">', $html);
        $this->assertCount(1, $data['sources']);
        $sources = $data['sources'][0]['items'];
        $this->assertSame(['project', $this->task, $this->otherTask], array_column($sources, 'id'));
        $this->assertSame(['Project sheets', '#'.$this->task.' Estimate', '#'.$this->otherTask.' '.self::TITLE],
            array_column($sources, 'label'));
        foreach ($sources as $source) {
            $this->assertSame($this->pageParams(['source' => (string) $source['id']]), $this->query($source['url']));
            $this->assertSame($source['id'] === 'project', $source['current']);
        }
        $this->assertCount(1, $data['items']);
        $row = $data['items'][0];
        $this->assertSame($this->sheet, $row['id']);
        $this->assertSame(self::TITLE, $row['title']);
        $this->assertSame('Project sheet', $row['meta']);
        $this->assertSame('2 lines · 5', $row['snippet']);
        $record = $this->container['reckonerSheetModel']->get($this->sheet);
        $this->assertSame($this->container['helper']->dt->datetime((int) $record['updated_at']), $row['date']);
        $this->assertSame($this->pageParams(['source' => 'project', 'item' => (string) $this->sheet]),
            $this->query($row['url']));
        $this->assertArrayNotHasKey('pager', $data);
        $this->assertSame($this->sheet, $data['selected']);
        $withoutTokens = static fn (string $html): string => preg_replace(
            '/(data-reckoner-csrf|name="csrf_token" value)="[a-f0-9]{64}"/', '$1=""', $html
        );
        $this->assertSame($withoutTokens($this->read(['id' => $this->sheet])), $withoutTokens($data['readHtml']));
        $this->assertStringNotContainsString(self::TITLE, $data['readHtml']);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $data['readHtml']);
        $this->assertSame($this->readParams(), $this->query($data['read']));
        $this->assertSame($this->pageParams(['source' => 'project']), $this->query($options['backUrl']));
        $this->assertSame($this->pageParams(['source' => 'project', 'pane' => 'sources']), $this->query($options['sourcesUrl']));
        $this->assertSame('reader', $options['pane']);
        $this->page(['source' => $this->task, 'pane' => 'sources']);
        $this->assertSame('sources', $this->kit()->call[2]['pane']);
        $this->assertSame(['Estimate sheet'], array_column($this->kit()->call[1]['items'], 'title'));
        $this->assertSame($this->readParams(['task_id' => (string) $this->task]), $this->query($this->kit()->call[1]['read']));
    }

    public function testHarbor25UsesLegacyShellAndOrdinarySourceLinks(): void
    {
        $this->setHarbor('2.5.0');
        $html = $this->page(['source' => $this->task, 'item' => $this->taskSheet]);
        [$key, $data, $options] = $this->kit()->call;
        $this->assertSame('reckoner.sheets', $key);
        $this->assertSame(['sources', 'items', 'read'], array_keys($data));
        $this->assertSame([], $options);
        $this->assertStringNotContainsString('data-slot="pane-page"', $html);
        $this->assertSame([$this->taskSheet], array_column($data['items'], 'id'));
        $this->assertSame('Estimate sheet', $data['items'][0]['title']);
        $this->assertSame('#'.$this->task.' Estimate', $data['items'][0]['meta']);
        $this->assertSame('1 line · 42', $data['items'][0]['snippet']);
        foreach ($data['sources'][0]['items'] as $source) {
            $this->assertStringContainsString('href="'.htmlspecialchars($source['url']).'"', $html);
        }
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringNotContainsString(self::TITLE, $html);
    }

    public function testProjectListShowsPlaceholderAfterSummaryBudgetAndStillEvaluatesSelectedSheet(): void
    {
        $this->setHarbor('2.6.0');
        $model = $this->container['reckonerSheetModel'];
        $actor = $this->container['userSession']->getId();
        $model->remove($this->sheet, $this->project);
        $lines = [...array_fill(0, 199, '// note'), '40 + 2'];
        for ($i = 1; $i <= 11; $i++) {
            $sheet = $model->createWithLines(null, $this->project, 'Estimate '.$i, $lines, $actor, $this->project);
        }

        $this->page(['item' => $sheet]);
        [, $data] = $this->kit()->call;
        $this->assertSame(
            [...array_fill(0, 10, '200 lines · 42'), '200 lines · Open to calculate'],
            array_column($data['items'], 'snippet'),
        );
        $this->assertSame($sheet, $data['selected']);
        $this->assertStringContainsString('<th scope="row">200</th>', $data['readHtml']);
        $this->assertStringContainsString('<output>42</output>', $data['readHtml']);
    }

    public function testEmptyHarborListKeepsSourceLinksAndSkipsPaneShell(): void
    {
        $this->container['reckonerSheetModel']->remove($this->sheet, $this->project);

        foreach (['2.5.0', '2.6.0'] as $version) {
            $this->setHarbor($version);
            $this->kit()->call = [];
            $html = $this->page();

            $this->assertStringContainsString('<p data-test-empty>No sheets yet</p>', $html);
            $this->assertStringContainsString('source='.$this->task.'"', $html);
            $this->assertStringNotContainsString('data-slot="pane-page"', $html);
            $this->assertSame([], $this->kit()->call);
        }
    }

    public function testSelectionFromAnotherSourceOrProjectIsIgnored(): void
    {
        $this->setHarbor('2.6.0');
        foreach ([$this->otherTaskSheet, $this->foreignSheet, $this->sheet, 99999, ['invalid']] as $item) {
            $this->page(['source' => $this->task, 'item' => $item, 'pane' => 'reader']);
            [, $data, $options] = $this->kit()->call;
            $this->assertArrayNotHasKey('selected', $data);
            $this->assertArrayNotHasKey('readHtml', $data);
            $this->assertSame([$this->taskSheet], array_column($data['items'], 'id'));
            $this->assertSame('list', $options['pane']);
        }
        $this->page(['item' => $this->taskSheet]);
        $this->assertArrayNotHasKey('readHtml', $this->kit()->call[1]);
    }

    public function testPageDropsSummaryAndReaderWhenTaskMovesDuringLineRead(): void
    {
        unset($this->container['reckonerLineModel']);
        $lineModelReads = 0;
        $this->container['reckonerLineModel'] = $this->container->factory(function () use (&$lineModelReads) {
            // The first resolution counts lines for the list. Move just before reading expressions.
            if (++$lineModelReads === 2) {
                $this->assertTrue($this->container['db']->table('tasks')->eq('id', $this->task)
                    ->update(['project_id' => $this->otherProject]));
            }
            return new LineModel($this->container);
        });

        $html = $this->page(['source' => $this->task, 'item' => $this->taskSheet]);
        $this->assertStringNotContainsString('id="reckoner-sheet-editor"', $html);
        $this->assertStringNotContainsString('Estimate sheet', $html);
        $this->assertStringContainsString('No sheets yet', $html);
        $this->assertStringContainsString('Other source', $this->page(['source' => $this->otherTask]));
    }

    public function testFragmentRejectsForeignMismatchedAndUnknownIds(): void
    {
        foreach ([
            ['id' => $this->foreignSheet],
            ['id' => $this->taskSheet, 'task_id' => $this->otherTask],
            ['id' => $this->sheet, 'task_id' => $this->task],
            ['id' => 99999],
        ] as $query) {
            try {
                $this->read($query);
                $this->fail('Expected PageNotFoundException');
            } catch (PageNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCorePageEscapesTitlesAndOffersOnlyProjectOwnedCreation(): void
    {
        $html = $this->page(['item' => $this->sheet], ajax: false);
        $this->assertStringContainsString('table-striped', $html);
        $this->assertMatchesRegularExpression('~<td>2 lines</td>\s*<td>5</td>~', $html);
        $this->assertStringContainsString('name="lines"', $html);
        $this->assertStringNotContainsString(self::TITLE, $html);
        $this->assertGreaterThanOrEqual(2, substr_count($html, '&lt;img src=x onerror=alert(1)&gt;'));
        $this->assertMatchesRegularExpression('/href="([^"]+)"[^>]*>New sheet<\//', $html);
        preg_match('/href="([^"]+)"[^>]*>New sheet<\//', $html, $create);
        $this->assertSame($this->readParams([], 'create'), $this->query(htmlspecialchars_decode($create[1])));
        $this->assertStringContainsString('>Sheets</a>', $html);
        $this->assertStringContainsString('action=index&amp;plugin=Reckoner&amp;project_id='.$this->project, $html);
        $this->assertStringNotContainsString('Estimate sheet', $html);
    }

    public function testViewerHasNoWriteLinksAndNonMemberCannotOpenPage(): void
    {
        $this->login($this->viewer);
        $html = $this->page(['item' => $this->sheet]);
        $this->assertStringContainsString('Copy as Markdown', $html);
        foreach (['New sheet', 'Rename', 'Delete', 'name="lines"'] as $label) {
            $this->assertStringNotContainsString($label, $html);
        }
        $this->login($this->newUser('outsider'));
        $project = $this->container['projectModel']->getById($this->project);
        $this->assertSame('', $this->container['helper']->hook->render('template:project:sidebar', compact('project')));
        $this->expectException(AccessForbiddenException::class);
        $this->page();
    }

    public function testSourcesIncludeTasksBeyondFirstModelBatch(): void
    {
        $this->setHarbor('2.6.0');
        $model = $this->container['reckonerSheetModel'];
        $user = $this->container['userSession']->getId();
        for ($i = 1; $i < 50; ++$i) {
            $model->createForProject($this->project, 'Sheet '.$i, $user, $this->project);
        }
        $this->page(['source' => $this->otherTask]);
        [, $data] = $this->kit()->call;
        $this->assertSame(['project', $this->task, $this->otherTask], array_column($data['sources'][0]['items'], 'id'));
        $this->assertSame([$this->otherTaskSheet], array_column($data['items'], 'id'));
        $this->assertSame('#'.$this->otherTask.' '.self::TITLE, $data['items'][0]['meta']);
        $this->assertSame('0 lines', $data['items'][0]['snippet']);
        $this->assertArrayNotHasKey('pager', $data);
    }

    private function newTask(string $title): int
    {
        return $this->container['taskCreationModel']->create(['title' => $title, 'project_id' => $this->project]);
    }

    private function newUser(string $name, ?string $projectRole = null): int
    {
        $user = $this->container['userModel']->create(['username' => $name, 'role' => Role::APP_USER]);
        if ($projectRole !== null) {
            $this->container['projectUserRoleModel']->addUser($this->project, $user, $projectRole);
        }
        return $user;
    }

    private function login(int $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
    }

    private function setHarbor(?string $version): void
    {
        $plugin = $this->createStub(PluginBase::class);
        $plugin->method('getPluginVersion')->willReturn($version ?? '');
        $loader = $this->createStub(Loader::class);
        $loader->method('getPlugins')->willReturn($version === null ? [] : ['Harbor' => $plugin]);
        $this->container['pluginLoader'] = $loader;
    }

    private function kit(): ProjectSheetRecordingKit
    {
        return $this->container['helper']->kit;
    }

    private function query(string $url): array
    {
        $this->assertMatchesRegularExpression('~^(?:\?|/(?!/))~', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        return $query;
    }

    private function pageParams(array $params): array
    {
        return ['controller' => 'ProjectSheetController', 'action' => 'index', 'plugin' => 'Reckoner',
            'project_id' => (string) $this->project] + $params;
    }

    private function readParams(array $params = [], string $action = 'read'): array
    {
        return ['controller' => 'SheetController', 'action' => $action, 'plugin' => 'Reckoner',
            'project_id' => (string) $this->project] + $params;
    }

    private function page(array $query = [], bool $ajax = true): string
    {
        return $this->request(ProjectSheetController::class, 'index', $query, $ajax);
    }

    private function read(array $query): string
    {
        return $this->request(SheetController::class, 'read', $query, true);
    }

    private function request(string $controller, string $action, array $query, bool $ajax): string
    {
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET',
            'HTTP_X_REQUESTED_WITH' => $ajax ? 'XMLHttpRequest' : '',
        ], $query + ['project_id' => $this->project]);
        $html = '';
        $response = $this->createStub(Response::class);
        $response->method('html')->willReturnCallback(static function (string $body) use (&$html): void {
            $html = $body;
        });
        $this->container['response'] = $response;
        (new $controller($this->container))->$action();
        return $html;
    }
}

class ProjectSheetRecordingKit extends CoreBase
{
    public array $call = [];

    public function paneShell(string $view, array $data, array $options = []): string
    {
        $this->call = [$view, $data, $options];
        return '<div data-test-pane-shell></div>';
    }

    public function empty(string $title, string $description): string
    {
        return '<p data-test-empty>'.htmlspecialchars($title).'</p>';
    }
}
