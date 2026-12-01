<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Core\Base as CoreBase;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Base as PluginBase;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\Reckoner\Controller\ReckonerController;
use Kanboard\Plugin\Reckoner\Plugin;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

class ReckonerHelperTest extends Base
{
    public function testHarborCapabilityTracksLoadedVersion(): void
    {
        (new Plugin($this->container))->initialize();
        $helper = $this->container['helper']->reckoner;

        foreach (['' => false, '2.4.9' => false, '2.5.0' => true, '2.6.0' => true] as $version => $supported) {
            $this->setHarbor($version);
            $this->assertSame($supported, $helper->harbor());
        }
    }

    public function testHarborPanesRequiresHarbor26(): void
    {
        (new Plugin($this->container))->initialize();
        $helper = $this->container['helper']->reckoner;

        foreach (['' => false, '2.5.0' => false, '2.6.0' => true] as $version => $supported) {
            $this->setHarbor($version);
            $this->assertSame($supported, $helper->harborPanes());
        }
    }

    public function testPageRendersWithHarborAndWithCorePanels(): void
    {
        (new Plugin($this->container))->initialize();
        $this->container['helper']->register('kit', ReckonerTestKit::class);
        $request = $this->createPartialMock(Request::class, ['isAjax']);
        $request->method('isAjax')->willReturn(true);
        $this->container['request'] = $request;
        $html = '';
        $response = $this->createMock(Response::class);
        $response->expects($this->exactly(2))->method('html')
            ->willReturnCallback(static function (string $data) use (&$html) { $html = $data; });
        $this->container['response'] = $response;

        foreach (['', '2.5.0'] as $version) {
            $this->setHarbor($version);
            (new ReckonerController($this->container))->index();
            $this->assertStringContainsString('Save tape as sheet', $html);
            $this->assertStringContainsString('data-reckoner-evaluate=', $html);
            $this->assertDoesNotMatchRegularExpression('/<script\b|\son[a-z]+\s*=/i', $html);
            if ($version === '') {
                $this->assertStringContainsString('class="panel', $html);
                $this->assertStringNotContainsString('data-slot="stage"', $html);
            } else {
                $this->assertStringContainsString('data-slot="stage"', $html);
                $this->assertSame(4, substr_count($html, 'data-slot="float"'));
            }
        }
    }

    public function testRouteDropdownAndScopedAssets(): void
    {
        $route = $this->container['route']->enable();
        (new Plugin($this->container))->initialize();
        $this->assertSame('ReckonerController', $route->findRoute('reckoner')['controller']);
        $dropdown = $this->container['helper']->hook->render('template:header:dropdown');
        $this->assertStringContainsString('href="reckoner"', $dropdown);

        $hook = $this->container['hook'];
        foreach ([
            ['DashboardController', 'show', '', 0],
            ['TaskViewController', 'other', '', 0],
            ['ReckonerController', 'index', '', 0],
            ['ReckonerController', 'index', 'Reckoner', 1],
            ['TaskViewController', 'show', '', 2],
        ] as [$controller, $action, $plugin, $count]) {
            $this->container['request']->setParams(compact('controller', 'action', 'plugin'));
            $this->container['router']->dispatch();
            $this->dispatcher->dispatch(new Event(), 'app.bootstrap');
            $this->assertSame(array_fill(0, $count, ['template' => 'plugins/Reckoner/Assets/js/reckoner.js']),
                $hook->getListeners('template:layout:js'));
            $this->assertSame(array_fill(0, $count, ['template' => 'plugins/Reckoner/Assets/css/reckoner.css']),
                $hook->getListeners('template:layout:css'));
        }
    }

    private function setHarbor(string $version): void
    {
        $plugin = $this->createMock(PluginBase::class);
        $plugin->method('getPluginVersion')->willReturn($version);
        $loader = $this->createMock(Loader::class);
        $loader->method('getPlugins')->willReturn($version === '' ? [] : ['Harbor' => $plugin]);
        $this->container['pluginLoader'] = $loader;
    }
}

class ReckonerTestKit extends CoreBase
{
    public function stage(string $content): string
    {
        return '<section data-slot="stage">'.$content.'</section>';
    }
}
