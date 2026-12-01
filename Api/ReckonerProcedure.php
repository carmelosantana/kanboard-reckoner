<?php

namespace Kanboard\Plugin\Reckoner\Api;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Reckoner\Model\Limits;
use Pimple\Container;
use RuntimeException;

final class ReckonerProcedure
{
    private const PROJECT_RESULTS_MAX = 500;

    private int $calls = 0;

    public function __construct(private readonly Container $container)
    {
    }

    public function getTaskSheets($task_id): array
    {
        $userId = $this->requireUser();
        $this->reserveCall();
        $taskId = $this->positiveId($task_id);
        $projectId = $this->container['reckonerSheetAccess']->taskProject($userId, $taskId, false);
        if ($projectId === null) {
            throw new AccessDeniedException();
        }

        $rows = [];
        foreach ($this->container['reckonerSheetModel']->listForTask($taskId) as $sheet) {
            // The task may have moved between the access check and the query.
            if ((int) $sheet['owner_project_id'] !== $projectId) {
                throw new AccessDeniedException();
            }
            $rows[] = $this->summary($sheet, false);
        }
        return $rows;
    }

    public function getProjectSheets($project_id, $include_task_sheets = false): array
    {
        $userId = $this->requireUser();
        $this->reserveCall();
        $projectId = $this->positiveId($project_id);
        $includeTasks = match ($include_task_sheets) {
            true, 1, 'true' => true,
            false, 0, 'false' => false,
            default => throw new AccessDeniedException(),
        };
        if (!$this->container['reckonerSheetAccess']->canRead($userId, $projectId)) {
            throw new AccessDeniedException();
        }

        $model = $this->container['reckonerSheetModel'];
        $rows = [];
        for ($offset = 0; $offset < self::PROJECT_RESULTS_MAX; $offset += $limit) {
            $limit = min(Limits::SHEETS_PER_OWNER_MAX, self::PROJECT_RESULTS_MAX - $offset);
            $page = $model->listForProject($projectId, $includeTasks, $limit, $offset);
            foreach ($page as $sheet) {
                $rows[] = $this->summary($sheet, true);
            }
            if (!$includeTasks || count($page) < $limit) {
                break;
            }
        }
        return $rows;
    }

    public function getSheet($sheet_id): array
    {
        $userId = $this->requireUser();
        $this->reserveCall();
        $sheetId = $this->positiveId($sheet_id);
        $access = $this->container['reckonerSheetAccess'];
        $sheet = $access->readableSheet($userId, $sheetId);
        if ($sheet === null) {
            throw new AccessDeniedException();
        }

        $expressions = $this->container['reckonerLineModel']->expressions($sheetId);
        $projectId = (int) $sheet['owner_project_id'];
        if (!$access->stillOwnedBy($sheetId, $projectId)) {
            throw new AccessDeniedException();
        }

        $lines = $this->container['reckonerSheetEvaluator']->evaluateBudgeted($expressions)
            ?? throw new RuntimeException('Too many sheets evaluated in one request', -32000);

        return [
            'id' => $sheetId,
            'title' => $sheet['title'],
            'project_id' => $projectId,
            'task_id' => $sheet['task_id'] === null ? null : (int) $sheet['task_id'],
            'lines' => $lines,
        ];
    }

    private function requireUser(): int
    {
        if ($this->container['api']->getUsername() === 'jsonrpc') {
            throw new AccessDeniedException();
        }

        $userId = (int) $this->container['userSession']->getId();
        if ($userId <= 0) {
            throw new AccessDeniedException();
        }
        return $userId;
    }

    private function reserveCall(): void
    {
        if ($this->calls >= Limits::RPC_CALLS_PER_REQUEST) {
            throw new RuntimeException('Too many Reckoner calls in one request', -32000);
        }
        ++$this->calls;
    }

    private function positiveId(mixed $id): int
    {
        if (!is_int($id) || $id <= 0) {
            throw new AccessDeniedException();
        }
        return $id;
    }

    private function summary(array $sheet, bool $includeTaskId): array
    {
        $row = ['id' => (int) $sheet['id'], 'title' => $sheet['title']];
        if ($includeTaskId) {
            $row['task_id'] = $sheet['task_id'] === null ? null : (int) $sheet['task_id'];
        }
        $row['line_count'] = (int) $sheet['line_count'];
        $row['updated_at'] = (int) $sheet['updated_at'];
        return $row;
    }
}
