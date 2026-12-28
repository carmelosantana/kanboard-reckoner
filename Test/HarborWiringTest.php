<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\AuthenticationManager;
use Kanboard\Core\Security\Role;
use Kanboard\Event\AuthSuccessEvent;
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

    public function testDockActionWithOptionalHarborRegistry(): void
    {
        $member = $this->actor('member');
        $inactive = $this->actor('inactive', false);
        $expected = [
            'id' => 'reckoner.open',
            'label' => 'Reckoner',
            'slot' => 'dock',
            'key' => '=',
            'when' => '',
            'route' => ['ReckonerController', 'index', 'plugin' => 'Reckoner'],
            'panel' => ['ReckonerController', 'panel', 'plugin' => 'Reckoner'],
            'order' => 100,
            'risk' => 'read',
            'stepUp' => false,
            'icon' => 'calculator',
        ];

        $actions = ($this->listener('kit:actions'))();
        $this->assertSame(['reckoner.open'], array_column($actions, 'id'));
        $action = $actions[0];
        $this->assertSame($expected, array_diff_key($action, ['can' => true]));
        $this->assertIsCallable($action['can'] ?? null);
        $this->assertTrue($action['can']([], $member));
        $this->assertFalse($action['can']([], $inactive));
        $this->assertFalse($action['can']([], []));

        if (class_exists(ActionRegistry::class)) {
            $registry = new ActionRegistry($this->container);
            $this->assertCount(1, $dock = $registry->forSlot('dock', [], $member));
            $this->assertSame($expected + ['phone' => true, 'disabled' => false], array_diff_key($dock[0], ['can' => true]));
            $this->assertSame([], $registry->forSlot('dock', [], $inactive));
            $this->assertNotNull($registry->execute('reckoner.open', [], $member));
            $this->assertNull($registry->execute('reckoner.open', [], $inactive));
        }
    }

    public function testPageAndDockRenderTheSameKeypad(): void
    {
        $this->container['pluginLoader'] = $this->createStub(Loader::class);
        $template = $this->container['template'];
        $page = $template->render('Reckoner:reckoner/index', ['csrfToken' => 'token']);
        $panel = $template->render('Reckoner:reckoner/panel', ['csrfToken' => 'token']);

        preg_match_all('/data-reckoner-key="([^"]+)"/', $page, $pageKeys);
        preg_match_all('/data-reckoner-key="([^"]+)"/', $panel, $panelKeys);

        $this->assertSame(['7', '8', '9', '÷', '4', '5', '6', '×', '1', '2', '3', '−', '0', '.', '%', '+', '(', ')', '⌫', '='],
            $pageKeys[1]);
        $this->assertSame($pageKeys[1], $panelKeys[1]);
        foreach (['expression', 'title', 'owner', 'owner-id'] as $field) {
            $this->assertStringContainsString('id="reckoner-'.$field.'"', $page);
            $this->assertStringContainsString('id="reckoner-dock-'.$field.'"', $panel);
        }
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

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPhoneTabWithLegacyRegistry(): void
    {
        class_alias(HarborLegacyRegistryStub::class, ActionRegistry::class);
        $this->assertFalse(method_exists(ActionRegistry::class, 'forDock'));
        $this->assertSame([
            'id' => 'reckoner',
            'label' => 'Reckoner',
            'icon' => 'calculator',
            'url' => '?controller=ReckonerController&action=index&plugin=Reckoner',
            'order' => 50,
        ], ($this->listener('harbor:phone:tabs'))());
    }

    public static function dashboardSessions(): array
    {
        return ['existing session' => [false], 'first proxy login' => [true]];
    }

    /**
     * @dataProvider dashboardSessions
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDockReplacesPhoneTabAndLoadsAssetsOnOtherPages(bool $proxyLogin): void
    {
        class_alias(HarborDockRegistryStub::class, ActionRegistry::class);
        $this->container['harborActionRegistry'] = new HarborDockRegistryStub();
        $member = $this->actor('member');
        if (!$proxyLogin) {
            $this->container['userSession']->initialize($member);
        }
        $this->assertNull(($this->listener('harbor:phone:tabs'))());

        $this->container['request']->setParams(['controller' => 'DashboardController', 'action' => 'show']);
        $this->container['router']->dispatch();
        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');
        if ($proxyLogin) {
            $this->assertEmpty($this->container['hook']->getListeners('template:layout:js'));
            $this->container['userSession']->initialize($member);
            $this->dispatcher->dispatch(new AuthSuccessEvent('ReverseProxy'), AuthenticationManager::EVENT_SUCCESS);
        }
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

class HarborLegacyRegistryStub
{
}

class HarborDockRegistryStub
{
    public function forDock(array $user): array
    {
        return [];
    }
}
