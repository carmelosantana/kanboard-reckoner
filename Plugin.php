<?php

namespace Kanboard\Plugin\Reckoner;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Reckoner\Api\ReckonerProcedure;
use Kanboard\Plugin\Reckoner\Helper\ReckonerHelper;
use Kanboard\Plugin\Reckoner\Model\Evaluator;
use Kanboard\Plugin\Reckoner\Model\Formatter;
use Kanboard\Plugin\Reckoner\Model\LineModel;
use Kanboard\Plugin\Reckoner\Model\SheetAccess;
use Kanboard\Plugin\Reckoner\Model\SheetEvaluator;
use Kanboard\Plugin\Reckoner\Model\SheetModel;
use Kanboard\Plugin\Reckoner\Model\SystemClock;

class Plugin extends Base
{
    public const RPC_METHODS = ['getTaskSheets', 'getProjectSheets', 'getSheet'];

    public function initialize()
    {
        $this->container['reckonerClock'] = static fn () => new SystemClock();
        $this->container['reckonerEvaluator'] = static fn ($container) => new Evaluator($container['reckonerClock']);
        $this->container['reckonerFormatter'] = static fn () => new Formatter();
        $this->container['reckonerSheetEvaluator'] = static fn ($container) => new SheetEvaluator(
            $container['reckonerEvaluator'],
            $container['reckonerClock']
        );
        $this->container['reckonerSheetAccess'] = static fn ($container) => new SheetAccess($container);
        $this->container['reckonerSheetModel'] = static fn ($container) => new SheetModel($container);
        $this->container['reckonerLineModel'] = static fn ($container) => new LineModel($container);

        if (isset($this->container['helper'])) {
            $this->registerCalculatorPage();
        }

        if (isset($this->container['api'])) {
            $procedure = new ReckonerProcedure($this->container);
            $this->api->getProcedureHandler()
                ->withCallback('getTaskSheets', fn ($task_id) => $procedure->getTaskSheets($task_id))
                ->withCallback('getProjectSheets', fn ($project_id, $include_task_sheets = false) =>
                    $procedure->getProjectSheets($project_id, $include_task_sheets))
                ->withCallback('getSheet', fn ($sheet_id) => $procedure->getSheet($sheet_id));
        }
    }

    private function registerCalculatorPage(): void
    {
        $this->helper->register('reckoner', ReckonerHelper::class);
        $this->route->addRoute('reckoner', 'ReckonerController', 'index', 'Reckoner');
        $this->template->hook->attach('template:header:dropdown', 'Reckoner:header/dropdown');
        $this->on('app.bootstrap', function (): void {
            $plugin = $this->router->getPlugin();
            $isTaskView = $plugin === '' && $this->router->getController() === 'TaskViewController'
                && $this->router->getAction() === 'show';
            if ($plugin === 'Reckoner' || $isTaskView) {
                $this->hook->on('template:layout:css', ['template' => 'plugins/Reckoner/Assets/css/reckoner.css']);
                $this->hook->on('template:layout:js', ['template' => 'plugins/Reckoner/Assets/js/reckoner.js']);
            }
        });
    }

    public function getPluginName()
    {
        return 'Reckoner';
    }

    public function getPluginVersion()
    {
        return '1.0.0';
    }

    public function getPluginAuthor()
    {
        return 'Carmelo Santana';
    }

    public function getPluginDescription()
    {
        return t('A calculator and calculation sheets for tasks and projects.');
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/carmelosantana/kanboard-reckoner';
    }

    public function getPluginLicense()
    {
        return 'MIT';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.47';
    }
}
