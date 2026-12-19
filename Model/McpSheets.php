<?php

namespace Kanboard\Plugin\Reckoner\Model;

use Closure;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * The tools in mcp-tools.json. McpServer signs the caller in; every handler still goes through SheetAccess,
 * and an unknown id gets the same answer as a forbidden one.
 */
final class McpSheets extends Base
{
    public function listSheets(array $args): array
    {
        $userId = $this->caller();
        [$projectId, $taskId] = $this->owner($args);
        $limit = max(1, min(Limits::SHEETS_PER_OWNER_MAX, (int) ($args['limit'] ?? Limits::SHEETS_PER_OWNER_MAX)));
        $offset = max(0, (int) ($args['offset'] ?? 0));

        if ($taskId !== null) {
            $projectId = $this->reckonerSheetAccess->taskProject($userId, $taskId, edit: false) ?? throw new AccessDeniedException();
            $all = $this->reckonerSheetModel->listForTask($taskId);
            // The task may have moved between the access check and the query.
            if (array_any($all, static fn (array $sheet): bool => (int) $sheet['owner_project_id'] !== $projectId)) {
                throw new AccessDeniedException();
            }
            $sheets = array_slice($all, $offset, $limit);
            $more = count($all) > $offset + $limit;
        } else {
            if (!$this->reckonerSheetAccess->canRead($userId, $projectId)) {
                throw new AccessDeniedException();
            }
            $page = fn (int $limit, int $offset): array => $this->reckonerSheetModel->listForProject(
                $projectId, ($args['include_task_sheets'] ?? false) === true, $limit, $offset
            );
            $sheets = $page($limit, $offset);
            $more = count($sheets) === $limit && $page(1, $offset + $limit) !== [];
        }

        return [
            'sheets' => array_map(static fn (array $sheet): array => [
                'sheet_id' => (int) $sheet['id'],
                'title' => $sheet['title'],
                'task_id' => $sheet['task_id'] === null ? null : (int) $sheet['task_id'],
                'line_count' => (int) $sheet['line_count'],
                'updated_at' => date('c', (int) $sheet['updated_at']),
            ], $sheets),
            'next_offset' => $more ? $offset + $limit : null,
        ];
    }

    public function getSheet(array $args): array
    {
        return $this->sheet($this->caller(), (int) $args['sheet_id']);
    }

    public function evaluateLines(array $args): array
    {
        if (!$this->userModel->isActive($this->caller())) {
            throw new AccessDeniedException();
        }
        if (count($args['lines']) > Limits::SHEET_LINES_MAX) {
            throw new InvalidArgumentException('Too many lines for this sheet.');
        }
        if (array_any($args['lines'], static fn (string $line): bool => mb_strlen($line, 'UTF-8') > Limits::EXPRESSION_MAX_CHARS)) {
            throw new InvalidArgumentException('A sheet expression is too long.');
        }

        return ['lines' => $this->reckonerSheetEvaluator->evaluate($args['lines'])];
    }

    public function createSheet(array $args): array
    {
        $userId = $this->caller();
        [$projectId, $taskId] = $this->owner($args);
        $ownerProjectId = $taskId !== null
            ? $this->reckonerSheetAccess->taskProject($userId, $taskId, edit: true)
            : ($this->reckonerSheetAccess->canEdit($userId, $projectId) ? $projectId : null);
        if ($ownerProjectId === null) {
            throw new AccessDeniedException();
        }

        $sheetId = $this->write(fn (): int => $this->reckonerSheetModel->createWithLines(
            $taskId, $projectId, $args['title'], $args['lines'] ?? [], $userId, $ownerProjectId
        ));

        return $this->sheet($userId, $sheetId) + [
            'url' => $this->helper->url->to('SheetController', 'show', ['plugin' => 'Reckoner', 'sheet_id' => $sheetId], '', true),
        ];
    }

    public function replaceLines(array $args): array
    {
        [$userId, $sheetId, $projectId] = $this->editable($args);
        $this->write(fn (): int => $this->reckonerLineModel->replaceAll(
            $sheetId, $args['lines'], (int) $args['revision'], $userId, $projectId
        ));

        return $this->sheet($userId, $sheetId);
    }

    public function renameSheet(array $args): array
    {
        [$userId, $sheetId, $projectId] = $this->editable($args);
        $this->write(fn (): bool => $this->reckonerSheetModel->rename($sheetId, $args['title'], $userId, $projectId));

        return $this->sheet($userId, $sheetId);
    }

    /** SheetAccess looks this id up, so a disabled or signed-out caller is refused there. */
    private function caller(): int
    {
        $this->timezoneModel->setCurrentTimezone();
        return (int) $this->userSession->getId();
    }

    /** @return array{?int, ?int} project id and task id, exactly one of them set */
    private function owner(array $args): array
    {
        $projectId = isset($args['project_id']) ? (int) $args['project_id'] : null;
        $taskId = isset($args['task_id']) ? (int) $args['task_id'] : null;
        if (($projectId === null) === ($taskId === null)) {
            throw new InvalidArgumentException('Give either project_id or task_id.');
        }
        return [$projectId, $taskId];
    }

    /** @return array{int, int, int} user id, sheet id and the sheet's project id */
    private function editable(array $args): array
    {
        $userId = $this->caller();
        $sheetId = (int) $args['sheet_id'];
        $sheet = $this->reckonerSheetAccess->editableSheet($userId, $sheetId) ?? throw new AccessDeniedException();
        return [$userId, $sheetId, (int) $sheet['owner_project_id']];
    }

    private function sheet(int $userId, int $sheetId): array
    {
        $sheet = $this->reckonerSheetReader->read($userId, $sheetId) ?? throw new AccessDeniedException();
        return [
            'sheet_id' => $sheet['id'],
            'title' => $sheet['title'],
            'project_id' => $sheet['project_id'],
            'task_id' => $sheet['task_id'],
            'revision' => $sheet['revision'],
            'can_edit' => $this->reckonerSheetAccess->canEdit($userId, $sheet['project_id']),
            'lines' => $this->reckonerSheetEvaluator->evaluate($sheet['expressions']),
        ];
    }

    /** McpServer shows the caller an InvalidArgumentException's message and hides any other failure. */
    private function write(Closure $write): mixed
    {
        try {
            return $write();
        } catch (OwnerMovedException) {
            throw new AccessDeniedException();
        } catch (StaleSheetException $error) {
            throw new InvalidArgumentException('This sheet changed since that revision. Get it again, then redo your edit.', 0, $error);
        } catch (SheetLimitException $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }
    }
}
