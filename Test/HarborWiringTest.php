<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Harbor\Action\ActionRegistry;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

class HarborWiringTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
    }

    public function testActionDescriptorsAndExecutionAgainstHarborRegistry(): void
    {
        (new SchemaHandler($this->container))->loadSchema('Reckoner');
        $project = $this->container['projectModel']->create(['name' => 'Workspace']);
        $foreignProject = $this->container['projectModel']->create(['name' => 'Other workspace']);
        $task = $this->container['taskCreationModel']->create(['title' => 'Task', 'project_id' => $project]);
        $member = $this->actor('member');
        $viewer = $this->actor('viewer');
        $inactive = $this->actor('inactive', false);
        $roles = $this->container['projectUserRoleModel'];
        $roles->addUser($project, $member['id'], Role::PROJECT_MEMBER);
        $roles->addUser($project, $viewer['id'], Role::PROJECT_VIEWER);
        $roles->addUser($foreignProject, $member['id'], Role::PROJECT_MEMBER);
        $sheets = $this->container['reckonerSheetModel'];
        $sheet = $sheets->createForTask($task, 'Estimate', $member['id']);
        $foreignSheet = $sheets->createForProject($foreignProject, 'Other estimate', $member['id']);
        $registry = new ActionRegistry($this->container);

        $plugin = ['plugin' => 'Reckoner'];
        $context = ['task_id' => $task, 'project_id' => $project];
        $row = ['sheet_id' => $sheet] + $context;
        $this->assertCount(1, $dock = $registry->forSlot('dock', [], $member));
        $this->assertEquals([
            'id' => 'reckoner.open',
            'label' => 'Reckoner',
            'slot' => 'dock',
            'key' => '=',
            'when' => '',
            'route' => ['ReckonerController', 'index', $plugin],
            'panel' => ['ReckonerController', 'panel', $plugin],
            'order' => 100,
            'risk' => 'read',
            'stepUp' => false,
            'icon' => 'calculator',
            'disabled' => false,
        ], array_diff_key($dock[0], ['can' => true]));
        $this->assertSame([], $registry->forSlot('dock', [], $inactive));
        $this->assertNull($registry->execute('reckoner.open', [], []));

        $this->assertCount(1, $new = $registry->forSlot('reckoner.task', $context, $member));
        $this->assertEquals([
            'id' => 'reckoner.sheet.new',
            'label' => 'New sheet',
            'slot' => 'reckoner.task',
            'key' => null,
            'when' => '',
            'route' => ['SheetController', 'create', $plugin] + $context,
            'risk' => 'reversible',
            'stepUp' => false,
            'icon' => 'calculator',
            'disabled' => false,
        ], array_diff_key($new[0], ['can' => true]));
        $this->assertCount(1, $delete = $registry->forSlot('reckoner.sheet.row', $row, $member));
        $this->assertEquals([
            'id' => 'reckoner.sheet.delete',
            'label' => 'Delete sheet',
            'slot' => 'reckoner.sheet.row',
            'key' => null,
            'when' => '',
            'route' => ['SheetController', 'confirm', $plugin] + $context,
            'risk' => 'consequential',
            'stepUp' => false,
            'disabled' => false,
        ], array_diff_key($delete[0], ['can' => true]));

        foreach (['reckoner.sheet.new' => $context, 'reckoner.sheet.delete' => $row] as $id => $entity) {
            $this->assertNotNull($registry->execute($id, $entity, $member));
            $this->assertNull($registry->execute($id, $entity, $viewer));
            $this->assertNull($registry->execute($id, ['project_id' => $foreignProject] + $entity, $member));
        }
        $this->assertNull($registry->execute('reckoner.sheet.delete', ['sheet_id' => $foreignSheet] + $row, $member));
        $this->assertNull($registry->execute('reckoner.sheet.delete', $context, $member));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testModulesAndInitializationWithoutHarbor(): void
    {
        $this->assertFalse(class_exists(ActionRegistry::class, false));
        $modules = $this->listener('kit:modules');
        $this->assertSame(['float', 'panes'], $modules('ReckonerController', 'Reckoner'));
        $this->assertSame(['float', 'panes'], $modules('SheetController', 'Reckoner'));
        $this->assertSame([], $modules('TaskViewController', null));
        $this->assertSame([], $modules('DashboardController', null));
        $this->assertSame([], $modules('ReckonerController', 'Other'));
        $this->assertCount(1, $this->container['hook']->getListeners('kit:actions'));
        $this->assertCount(1, $this->container['hook']->getListeners('harbor:phone:tabs'));
    }

    public function testPhoneTabWithLegacyRegistry(): void
    {
        $this->assertFalse(method_exists(ActionRegistry::class, 'forDock'));
        $this->assertSame([
            'id' => 'reckoner',
            'label' => 'Reckoner',
            'icon' => 'calculator',
            'url' => '?controller=ReckonerController&action=index&plugin=Reckoner',
            'order' => 50,
        ], ($this->listener('harbor:phone:tabs'))());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDockReplacesPhoneTabAndLoadsAssetsOnOtherPages(): void
    {
        class_alias(HarborDockRegistryStub::class, ActionRegistry::class);
        $this->container['harborActionRegistry'] = new HarborDockRegistryStub();
        $this->container['userSession']->initialize($this->actor('member'));
        $this->assertNull(($this->listener('harbor:phone:tabs'))());

        $this->container['request']->setParams(['controller' => 'DashboardController', 'action' => 'show']);
        $this->container['router']->dispatch();
        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');
        foreach (['css', 'js'] as $type) {
            $this->assertContains(['template' => "plugins/Reckoner/Assets/$type/reckoner.$type"],
                $this->container['hook']->getListeners("template:layout:$type"));
        }
    }

    public function testPanelReturnsOnlyCalculatorFragmentForActiveUser(): void
    {
        $this->container['userSession']->initialize($this->actor('member'));
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $html, int $status = 200): void {
            $this->assertSame(200, $status);
            foreach (['data-reckoner-calculate', 'data-reckoner-result', 'data-reckoner-tape', 'data-reckoner-keypad'] as $element) {
                $this->assertStringContainsString($element, $html);
            }
            $this->assertDoesNotMatchRegularExpression('/<!doctype|<(?:html|head|body|script)\b|data-slot="stage"/i', $html);
        });
        $this->dispatchPanel($response);
    }

    /** @dataProvider forbiddenPanelRequests */
    public function testPanelRejectsUnauthorizedOrNonGetRequests(?bool $active, string $method): void
    {
        if ($active !== null) {
            $this->container['userSession']->initialize($this->actor('member', $active));
        }
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('json')->with($this->isType('array'), 403);
        $response->expects($this->never())->method('html');
        $this->dispatchPanel($response, $method);
    }

    public static function forbiddenPanelRequests(): array
    {
        return [
            'logged out' => [null, 'GET'],
            'inactive' => [false, 'GET'],
            'POST' => [true, 'POST'],
        ];
    }

    private function dispatchPanel(Response $response, string $method = 'GET'): void
    {
        $request = $this->getMockBuilder(Request::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['getMethod', 'isAjax'])->getMock();
        $request->method('getMethod')->willReturn($method);
        $request->method('isAjax')->willReturn(true);
        $request->setParams(['controller' => 'ReckonerController', 'action' => 'panel', 'plugin' => 'Reckoner']);
        $this->container['request'] = $request;
        $this->container['response'] = $response;
        $this->container['router']->dispatch();
        $runner = $this->getMockBuilder(Runner::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['executeMiddleware'])->getMock();
        $runner->execute();
    }

    private function actor(string $name, bool $active = true): array
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username' => $name, 'role' => Role::APP_USER, 'is_active' => (int) $active]);
        return $users->getById($id);
    }

    private function listener(string $hook): callable
    {
        $listeners = $this->container['hook']->getListeners($hook);
        $this->assertCount(1, $listeners);
        return $listeners[0];
    }
}

class HarborDockRegistryStub
{
    public function forDock(array $user): array
    {
        return [];
    }
}
