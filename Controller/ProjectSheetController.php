<?php

namespace Kanboard\Plugin\Reckoner\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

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
        $serverPanes = $this->helper->reckoner->harborPanes();

        $source = $this->positiveId('source') ?? 'project';
        $sources = $this->projectSources($projectId);
        $source = isset($sources[$source]) ? $source : 'project';
        $sources[$source]['current'] = true;
        $listParams = ['source' => $source];
        $context = ['plugin' => 'Reckoner', 'project_id' => $projectId];
        $sheets = $source === 'project'
            ? $this->reckonerSheetModel->listForProject($projectId, false)
            : $this->reckonerSheetModel->listForTask($source);
        $ownerLabel = $source === 'project' ? t('Project sheet') : $sources[$source]['label'];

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
        foreach ($sheets as $sheet) {
            // The task may have moved since the source list was queried.
            if ((int) $sheet['owner_project_id'] !== $projectId) {
                continue;
            }
            $id = (int) $sheet['id'];
            $expressions = $this->reckonerLineModel->expressions($id);
            if (!$access->stillOwnedBy($id, $projectId)) {
                continue;
            }
            $lastResult = $this->reckonerSheetEvaluator->summary($expressions) ?? t('Open to calculate');
            $lineCount = $sheet['line_count'] === 1 ? t('1 line') : t('%d lines', $sheet['line_count']);
            $summary = $lastResult === '' ? $lineCount : $lineCount.' · '.$lastResult;

            $items[] = [
                'id' => $id,
                'title' => $sheet['title'],
                'meta' => $harbor ? $ownerLabel : $lineCount,
                'snippet' => $harbor ? $summary : $lastResult,
                'date' => $this->helper->dt->datetime((int) $sheet['updated_at']),
                'url' => $this->pageUrl($projectId, $listParams + ['item' => $id]),
            ];
            if ($selected !== null && $id === (int) $selected['id']) {
                $readHtml = $this->template->render('Reckoner:sheet/editor', [
                    'sheet' => $selected,
                    'lines' => $this->reckonerSheetEvaluator->evaluate($expressions),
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

    private function projectSources(int $projectId): array
    {
        $sources = ['project' => $this->source($projectId, 'project', t('Project sheets'))];
        foreach ($this->reckonerSheetModel->taskSources($projectId) as $task) {
            $id = $task['task_id'];
            $sources[$id] = $this->source($projectId, $id, '#'.$id.' '.$task['title']);
        }

        return $sources;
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
