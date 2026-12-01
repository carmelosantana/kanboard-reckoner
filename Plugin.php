<?php

namespace Kanboard\Plugin\Reckoner;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Harbor\Action\ActionRegistry;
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
        $this->container['reckonerClock'] = static fn ($container) => new SystemClock(
            new \DateTimeZone($container['timezoneModel']->getCurrentTimezone())
        );
        $this->container['reckonerEvaluator'] = static fn ($container) => new Evaluator($container['reckonerClock']);
        $this->container['reckonerFormatter'] = static fn () => new Formatter();
        $this->container['reckonerSheetEvaluator'] = static fn ($container) => new SheetEvaluator(
            $container['reckonerEvaluator'],
            $container['reckonerClock']
        );
        $this->container['reckonerSheetAccess'] = static fn ($container) => new SheetAccess($container);
        $this->container['reckonerSheetModel'] = static fn ($container) => new SheetModel($container);
        $this->container['reckonerLineModel'] = static fn ($container) => new LineModel($container);

        if (isset($this->container['hook'])) {
            $this->registerHarborHooks();
        }

        if (isset($this->container['helper'])) {
            $this->registerWeb();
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

    private function registerHarborHooks(): void
    {
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $plugin === 'Reckoner' ? ['float', 'panes'] : []);
        $this->hook->on('kit:actions', $this->harborActions(...));
        $this->hook->on('harbor:phone:tabs', static fn (): ?array =>
            method_exists(ActionRegistry::class, 'forDock') ? null : [
                'id' => 'reckoner',
                'label' => t('Reckoner'),
                'icon' => 'calculator',
                'url' => '?controller=ReckonerController&action=index&plugin=Reckoner',
                'order' => 50,
            ]);
    }

    private function harborActions(): array
    {
        $plugin = ['plugin' => 'Reckoner'];
        return [
            [
                'id' => 'reckoner.open',
                'label' => t('Reckoner'),
                'slot' => 'dock',
                'key' => '=',
                'when' => '',
                'route' => ['ReckonerController', 'index', $plugin],
                'panel' => ['ReckonerController', 'panel', $plugin],
                'order' => 100,
                'risk' => 'read',
                'stepUp' => false,
                'icon' => 'calculator',
                'can' => fn (array $entity, array $user): bool => $this->userModel->isActive((int) ($user['id'] ?? 0)),
            ],
            [
                'id' => 'reckoner.sheet.new',
                'label' => t('New sheet'),
                'slot' => 'reckoner.task',
                'key' => null,
                'when' => '',
                'route' => ['SheetController', 'create', $plugin],
                'risk' => 'reversible',
                'stepUp' => false,
                'icon' => 'calculator',
                'can' => function (array $entity, array $user): bool {
                    $project = $this->reckonerSheetAccess->taskProject(
                        (int) ($user['id'] ?? 0), (int) ($entity['task_id'] ?? 0), edit: true
                    );
                    return $project !== null && $project === (int) ($entity['project_id'] ?? $project);
                },
            ],
            [
                'id' => 'reckoner.sheet.delete',
                'label' => t('Delete sheet'),
                'slot' => 'reckoner.sheet.row',
                'key' => null,
                'when' => '',
                'route' => ['SheetController', 'confirm', $plugin],
                'risk' => 'consequential',
                'stepUp' => false,
                'can' => fn (array $entity, array $user): bool => $this->reckonerSheetAccess->editableSheet(
                    (int) ($user['id'] ?? 0),
                    (int) ($entity['sheet_id'] ?? 0),
                    projectId: isset($entity['project_id']) ? (int) $entity['project_id'] : null,
                    taskId: isset($entity['task_id']) ? (int) $entity['task_id'] : null
                ) !== null,
            ],
        ];
    }

    private function registerWeb(): void
    {
        $this->helper->register('reckoner', ReckonerHelper::class);
        $this->route->addRoute('reckoner', 'ReckonerController', 'index', 'Reckoner');
        $this->template->hook->attach('template:header:dropdown', 'Reckoner:header/dropdown');
        $this->template->hook->attachCallable(
            'template:project:sidebar',
            'Reckoner:project/sidebar',
            fn (array $project): array => [
                'canReadSheets' => $this->reckonerSheetAccess->canRead($this->userSession->getId(), (int) $project['id']),
            ]
        );
        $this->template->hook->attachCallable(
            'template:task:show:before-internal-links',
            'Reckoner:task/sheets',
            $this->taskSheets(...)
        );
        $this->on('app.bootstrap', function (): void {
            $plugin = $this->router->getPlugin();
            $isTaskView = $plugin === '' && $this->router->getController() === 'TaskViewController'
                && $this->router->getAction() === 'show';
            $hasDock = isset($this->container['harborActionRegistry'])
                && method_exists(ActionRegistry::class, 'forDock')
                && $this->userModel->isActive($this->userSession->getId());
            if ($plugin === 'Reckoner' || $isTaskView || $hasDock) {
                $this->hook->on('template:layout:css', ['template' => 'plugins/Reckoner/Assets/css/reckoner.css']);
                $this->hook->on('template:layout:js', ['template' => 'plugins/Reckoner/Assets/js/reckoner.js']);
            }
        });
    }

    private function taskSheets(array $task, array $project): array
    {
        $userId = $this->userSession->getId();
        $taskId = (int) $task['id'];
        $projectId = (int) $project['id'];
        $access = $this->reckonerSheetAccess;
        if ($access->taskProject($userId, $taskId, edit: false) !== $projectId) {
            return ['sheets' => null];
        }

        $editable = $access->canEdit($userId, $projectId);
        $sheets = $this->reckonerSheetModel->listForTask($taskId);
        $selected = null;
        $selection = $this->request->getStringParam('reckoner_sheet');
        if (is_int($selection) || (is_string($selection) && ctype_digit($selection))) {
            $sheetId = filter_var($selection, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($sheetId !== false) {
                $selected = $access->readableSheet($userId, $sheetId, projectId: $projectId, taskId: $taskId);
            }
        }

        $lines = [];
        foreach ($sheets as &$sheet) {
            $evaluated = $this->reckonerSheetEvaluator->evaluate($this->reckonerLineModel->expressions((int) $sheet['id']));
            $sheet['last_result'] = '';
            foreach ($evaluated as $line) {
                if ($line['text'] !== '') {
                    $sheet['last_result'] = $line['text'];
                }
            }
            if ($selected !== null && $sheet['id'] === $selected['id']) {
                $lines = $evaluated;
            }
        }
        unset($sheet);

        $csrfToken = $selected !== null && $editable ? $this->token->getReusableCSRFToken() : '';
        return compact('sheets', 'selected', 'lines', 'editable', 'csrfToken');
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
