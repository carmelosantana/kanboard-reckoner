<?php

namespace Kanboard\Plugin\Reckoner\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use Throwable;

final class SheetModel extends Base
{
    private const SELECT_SHEETS = '
        SELECT s.*, COALESCE(s.project_id, t.project_id) AS owner_project_id
        FROM reckoner_sheets AS s
        LEFT JOIN tasks AS t ON t.id = s.task_id';

    public function createForTask(int $taskId, string $title, int $userId): int
    {
        return $this->createWithLines($taskId, null, $title, [], $userId);
    }

    public function createForProject(int $projectId, string $title, int $userId): int
    {
        return $this->createWithLines(null, $projectId, $title, [], $userId);
    }

    public function createWithLines(?int $taskId, ?int $projectId, string $title, array $expressions, int $userId): int
    {
        if (($taskId === null) === ($projectId === null)) {
            throw new InvalidArgumentException('A sheet requires exactly one owner.');
        }
        $title = $this->normalizeTitle($title);

        $connection = $this->db->getConnection();
        $owner = $taskId === null ? 'projects' : 'tasks';
        $ownerColumn = $taskId === null ? 'project_id' : 'task_id';
        $ownerId = $taskId ?? $projectId;

        $sqlite = $connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        if ($sqlite) {
            // Take SQLite's write lock before counting to serialize count-and-create.
            $connection->exec('BEGIN IMMEDIATE');
        } else {
            $connection->beginTransaction();
        }

        try {
            $lock = $connection->prepare("SELECT id FROM $owner WHERE id = ?" . ($sqlite ? '' : ' FOR UPDATE'));
            $lock->execute([$ownerId]);
            if ($lock->fetchColumn() === false) {
                throw new InvalidArgumentException('Sheet owner does not exist.');
            }

            $count = $connection->prepare("SELECT COUNT(*) FROM reckoner_sheets WHERE $ownerColumn = ?");
            $count->execute([$ownerId]);
            if ((int) $count->fetchColumn() >= Limits::SHEETS_PER_OWNER_MAX) {
                throw new SheetLimitException('Too many sheets for this owner.');
            }

            $now = time();
            $insert = $connection->prepare(
                'INSERT INTO reckoner_sheets (project_id, task_id, title, created_by, created_at, updated_by, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([$projectId, $taskId, $title, $userId, $now, $userId, $now]);
            $sheetId = (int) $this->db->getLastId();
            $this->reckonerLineModel->insertExpressions($sheetId, $expressions);

            $connection->commit();
            return $sheetId;
        } catch (Throwable $exception) {
            $this->db->cancelTransaction();
            throw $exception;
        }
    }

    public function get(int $sheetId): ?array
    {
        $sheet = $this->db->getConnection()->prepare(self::SELECT_SHEETS . ' WHERE s.id = ?');
        $sheet->execute([$sheetId]);
        return $sheet->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function listForTask(int $taskId): array
    {
        $sheets = $this->db->getConnection()->prepare(
            self::SELECT_SHEETS . ' WHERE s.task_id = ? ORDER BY s.position, s.id'
        );
        $sheets->execute([$taskId]);
        return $this->withLineCounts($sheets->fetchAll(PDO::FETCH_ASSOC));
    }

    public function listForProject(int $projectId, bool $includeTaskSheets, int $limit = 50, int $offset = 0): array
    {
        $where = $includeTaskSheets ? 's.project_id = ? OR t.project_id = ?' : 's.project_id = ?';
        $sheets = $this->db->getConnection()->prepare(
            self::SELECT_SHEETS . " WHERE $where
                ORDER BY CASE WHEN s.task_id IS NULL THEN 0 ELSE 1 END, s.task_id, s.position, s.id
                LIMIT ? OFFSET ?"
        );
        $parameter = 1;
        $sheets->bindValue($parameter++, $projectId, PDO::PARAM_INT);
        if ($includeTaskSheets) {
            $sheets->bindValue($parameter++, $projectId, PDO::PARAM_INT);
        }
        $sheets->bindValue($parameter++, max(1, min($limit, Limits::SHEETS_PER_OWNER_MAX)), PDO::PARAM_INT);
        $sheets->bindValue($parameter, max(0, $offset), PDO::PARAM_INT);
        $sheets->execute();

        return $this->withLineCounts($sheets->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array{task_id: int, title: string, sheet_count: int}> */
    public function taskSources(int $projectId, int $limit = Limits::TASK_SOURCES_MAX): array
    {
        $sources = $this->db->getConnection()->prepare(
            'SELECT t.id AS task_id, t.title, COUNT(*) AS sheet_count
             FROM tasks AS t
             INNER JOIN reckoner_sheets AS s ON s.task_id = t.id
             WHERE t.project_id = ?
             GROUP BY t.id, t.title
             ORDER BY t.id
             LIMIT ?'
        );
        $sources->bindValue(1, $projectId, PDO::PARAM_INT);
        $sources->bindValue(2, max(1, min($limit, Limits::TASK_SOURCES_MAX)), PDO::PARAM_INT);
        $sources->execute();

        return array_map(static fn (array $source): array => [
            'task_id' => (int) $source['task_id'],
            'title' => $source['title'],
            'sheet_count' => (int) $source['sheet_count'],
        ], $sources->fetchAll(PDO::FETCH_ASSOC));
    }

    public function rename(int $sheetId, string $title, int $userId): bool
    {
        $update = $this->db->getConnection()->prepare(
            'UPDATE reckoner_sheets SET title = ?, updated_by = ?, updated_at = ? WHERE id = ?'
        );
        $update->execute([$this->normalizeTitle($title), $userId, time(), $sheetId]);
        // MariaDB can report zero changed rows for an identical rename in the same second.
        return $update->rowCount() === 1 || $this->db->table('reckoner_sheets')->eq('id', $sheetId)->exists();
    }

    public function remove(int $sheetId): bool
    {
        $delete = $this->db->getConnection()->prepare('DELETE FROM reckoner_sheets WHERE id = ?');
        $delete->execute([$sheetId]);
        return $delete->rowCount() === 1;
    }

    private function normalizeTitle(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8') || str_contains($title, "\0")) {
            throw new InvalidArgumentException('A sheet title must be valid UTF-8 without NUL bytes.');
        }
        $title = trim(preg_replace('/\p{Cc}/u', ' ', $title));
        $title = rtrim(mb_substr($title, 0, Limits::TITLE_MAX_CHARS, 'UTF-8'));
        return $title === '' ? 'Untitled sheet' : $title;
    }

    private function withLineCounts(array $sheets): array
    {
        $counts = $this->reckonerLineModel->counts(array_column($sheets, 'id'));
        foreach ($sheets as &$sheet) {
            $sheet['line_count'] = $counts[$sheet['id']];
        }
        return $sheets;
    }
}
