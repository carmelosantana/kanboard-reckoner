<?php

namespace Kanboard\Plugin\Reckoner\Model;

use Kanboard\Core\Base;

/** One sheet as a person may read it, for the JSON-RPC method and the MCP tools. */
final class SheetReader extends Base
{
    /**
     * @return array{id: int, title: string, project_id: int, task_id: ?int, revision: int, expressions: list<string>}|null
     *         null when the sheet is unknown, or is in a project this person can't read
     */
    public function read(int $userId, int $sheetId): ?array
    {
        // The row comes before the lines: if someone saves in between, the old revision makes the next write fail.
        $sheet = $this->reckonerSheetAccess->readableSheet($userId, $sheetId);
        if ($sheet === null) {
            return null;
        }

        $expressions = $this->reckonerLineModel->expressions($sheetId);
        $projectId = (int) $sheet['owner_project_id'];
        // The task may have moved between the access check and the query.
        if (!$this->reckonerSheetAccess->stillOwnedBy($sheetId, $projectId)) {
            return null;
        }

        return [
            'id' => $sheetId,
            'title' => $sheet['title'],
            'project_id' => $projectId,
            'task_id' => $sheet['task_id'] === null ? null : (int) $sheet['task_id'],
            'revision' => (int) $sheet['revision'],
            'expressions' => $expressions,
        ];
    }
}
