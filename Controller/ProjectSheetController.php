<?php

namespace Kanboard\Plugin\Reckoner\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\Reckoner\Model\Limits;

class ProjectSheetController extends BaseController
{
    public function index(): void
    {
        $projectId = $this->positiveId('project_id') ?? throw new PageNotFoundException();
        $userId = $this->userSession->getId();
        $access = $this->reckonerSheetAccess;
        if (!$access->canRead($userId, $projectId)) {
            throw new AccessForbiddenException();
        }

        $project = $this->projectModel->getById($projectId);
        $editable = $access->canEdit($userId, $projectId);
        $harbor = $this->helper->reckoner->harbor();
        $serverPanes = $harbor && version_compare(
            $this->pluginLoader->getPlugins()['Harbor']->getPluginVersion(), '2.6.0', '>='
        );

        $source = $this->positiveId('source') ?? 'project';
        [$sources, $sheetsBySource] = $this->projectSheets($projectId, $source);
        $source = isset($sources[$source]) ? $source : 'project';
        $sources[$source]['current'] = true;
        $listParams = ['source' => $source];
        $context = ['plugin' => 'Reckoner', 'project_id' => $projectId];

        $selected = null;
        $itemId = $this->positiveId('item');
        if ((!$harbor || $serverPanes) && $itemId !== null) {
            $sheet = $access->readableSheet($userId, $itemId, projectId: $projectId);
            if ($sheet !== null && $this->sourceId($sheet) === $source) {
                $selected = $sheet;
            }
        }

        $items = [];
        $readHtml = null;
        foreach ($sheetsBySource[$source] ?? [] as $sheet) {
            $id = (int) $sheet['id'];
            $lines = $this->reckonerSheetEvaluator->evaluate($this->reckonerLineModel->expressions($id));
            $lastResult = '';
            foreach ($lines as $line) {
                if ($line['text'] !== '') {
                    $lastResult = $line['text'];
                }
            }

            $items[] = [
                'id' => $id,
                'title' => $sheet['title'],
                'meta' => t('%d lines', $sheet['line_count']),
                'snippet' => $lastResult,
                'date' => $this->helper->dt->datetime((int) $sheet['updated_at']),
                'url' => $this->pageUrl($projectId, $listParams + ['item' => $id]),
            ];
            if ($selected !== null && $id === (int) $selected['id']) {
                $readHtml = $this->template->render('Reckoner:sheet/editor', [
                    'sheet' => $selected,
                    'lines' => $lines,
                    'editable' => $editable,
                    'csrfToken' => $editable ? $this->token->getReusableCSRFToken() : '',
                ]);
            }
        }

        $readParams = $source === 'project' ? $context : $context + ['task_id' => $source];
        $data = [
            'sources' => [['items' => array_values($sources)]],
            'items' => $items,
            'read' => $this->helper->url->to('SheetController', 'read', $readParams),
        ];
        $options = [];
        if ($serverPanes) {
            if ($readHtml !== null) {
                $data['selected'] = (int) $selected['id'];
                $data['readHtml'] = $readHtml;
            }
            $pane = $this->request->getStringParam('pane');
            $options = [
                'backUrl' => $this->pageUrl($projectId, $listParams),
                'sourcesUrl' => $this->pageUrl($projectId, $listParams + ['pane' => 'sources']),
                'pane' => in_array($pane, ['sources', 'list'], true) ? $pane : ($readHtml === null ? 'list' : 'reader'),
            ];
        }

        $this->response->html($this->helper->layout->project('Reckoner:project/sheets', [
            'title' => t('Sheets'),
            'project' => $project,
            'context' => $context,
            'editable' => $editable,
            'harbor' => $harbor,
            'serverPanes' => $serverPanes,
            'data' => $data,
            'options' => $options,
            'readHtml' => $readHtml,
        ]));
    }

    private function projectSheets(int $projectId, int|string $requestedSource): array
    {
        $sources = ['project' => $this->source($projectId, 'project', t('Project sheets'))];
        $sheetsBySource = [];
        $batchSize = Limits::SHEETS_PER_OWNER_MAX;
        $offset = 0;
        do {
            $batch = $this->reckonerSheetModel->listForProject($projectId, true, $batchSize, $offset);
            foreach ($batch as $sheet) {
                $id = $this->sourceId($sheet);
                if (!isset($sources[$id])) {
                    $task = $this->taskFinderModel->getById($id);
                    if ((int) ($task['project_id'] ?? 0) === $projectId) {
                        $sources[$id] = $this->source($projectId, $id, '#'.$id.' '.$task['title']);
                    }
                }
                // Keep project rows for the fallback when the requested source no longer exists.
                if ($id === 'project' || $id === $requestedSource) {
                    $sheetsBySource[$id][] = $sheet;
                }
            }
            $offset += $batchSize;
        } while (count($batch) === $batchSize);

        return [$sources, $sheetsBySource];
    }

    private function source(int $projectId, int|string $id, string $label): array
    {
        return ['id' => $id, 'label' => $label, 'url' => $this->pageUrl($projectId, ['source' => $id]), 'current' => false];
    }

    private function sourceId(array $sheet): int|string
    {
        return $sheet['task_id'] === null ? 'project' : (int) $sheet['task_id'];
    }

    private function pageUrl(int $projectId, array $params): string
    {
        return $this->helper->url->to('ProjectSheetController', 'index', ['plugin' => 'Reckoner', 'project_id' => $projectId] + $params);
    }

    private function positiveId(string $name): ?int
    {
        $value = $this->request->getStringParam($name);
        if ((!is_string($value) && !is_int($value)) || !ctype_digit((string) $value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }
}
