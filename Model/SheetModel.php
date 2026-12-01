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

    public function createForTask(int $taskId, string $title, int $userId, int $expectedProjectId): int
    {
        return $this->createWithLines($taskId, null, $title, [], $userId, $expectedProjectId);
    }

    public function createForProject(int $projectId, string $title, int $userId, int $expectedProjectId): int
    {
        return $this->createWithLines(null, $projectId, $title, [], $userId, $expectedProjectId);
    }

    public function createWithLines(
        ?int $taskId,
        ?int $projectId,
        string $title,
        array $expressions,
        int $userId,
        int $expectedProjectId
    ): int {
        if (($taskId === null) === ($projectId === null)) {
            throw new InvalidArgumentException('A sheet requires exactly one owner.');
        }
        return $this->writeTransaction(function (PDO $connection, string $forUpdate) use (
            $taskId, $projectId, $title, $expressions, $userId, $expectedProjectId
        ): int {
            $this->lockOwner($connection, $forUpdate, $taskId, $projectId, $expectedProjectId);
            $title = $this->normalizeTitle($title);

            $ownerColumn = $taskId === null ? 'project_id' : 'task_id';
            $count = $connection->prepare("SELECT COUNT(*) FROM reckoner_sheets WHERE $ownerColumn = ?");
            $count->execute([$taskId ?? $projectId]);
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

            return $sheetId;
        });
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

    public function rename(int $sheetId, string $title, int $userId, int $expectedProjectId): bool
    {
        return $this->withLockedSheet($sheetId, $expectedProjectId, function (PDO $connection) use ($sheetId, $title, $userId): bool {
            $update = $connection->prepare(
                'UPDATE reckoner_sheets SET title = ?, updated_by = ?, updated_at = ? WHERE id = ?'
            );
            return $update->execute([$this->normalizeTitle($title), $userId, time(), $sheetId]);
        });
    }

    public function remove(int $sheetId, int $expectedProjectId): bool
    {
        return $this->withLockedSheet($sheetId, $expectedProjectId, static function (PDO $connection) use ($sheetId): bool {
            $delete = $connection->prepare('DELETE FROM reckoner_sheets WHERE id = ?');
            $delete->execute([$sheetId]);
            return $delete->rowCount() === 1;
        });
    }

    /** @internal Run a sheet or line write while holding the owner and sheet locks. */
    public function withLockedSheet(int $sheetId, int $expectedProjectId, callable $write): mixed
    {
        return $this->writeTransaction(function (PDO $connection, string $forUpdate) use ($sheetId, $expectedProjectId, $write): mixed {
            // Ownership columns are immutable. Read them first so every write locks the owner before the sheet.
            $owner = $connection->prepare('SELECT task_id, project_id FROM reckoner_sheets WHERE id = ?');
            $owner->execute([$sheetId]);
            $ids = $owner->fetch(PDO::FETCH_ASSOC);
            if ($ids === false) {
                throw new OwnerMovedException();
            }
            $this->lockOwner($connection, $forUpdate, $ids['task_id'], $ids['project_id'], $expectedProjectId);

            // A concurrent deletion may have finished while we waited for the owner lock.
            $sheet = $connection->prepare('SELECT id FROM reckoner_sheets WHERE id = ?' . $forUpdate);
            $sheet->execute([$sheetId]);
            if ($sheet->fetchColumn() === false) {
                throw new OwnerMovedException();
            }
            return $write($connection);
        });
    }

    private function lockOwner(PDO $connection, string $forUpdate, ?int $taskId, ?int $projectId, int $expectedProjectId): void
    {
        $query = $taskId === null ? 'SELECT id FROM projects WHERE id = ?' : 'SELECT project_id FROM tasks WHERE id = ?';
        $lock = $connection->prepare($query . $forUpdate);
        $lock->execute([$taskId ?? $projectId]);
        $liveProjectId = $lock->fetchColumn();
        if ($liveProjectId === false || (int) $liveProjectId !== $expectedProjectId) {
            throw new OwnerMovedException();
        }
    }

    private function writeTransaction(callable $write): mixed
    {
        $connection = $this->db->getConnection();
        $sqlite = $connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        if ($sqlite) {
            // Serialize writers before reading ownership or counting sheets.
            $connection->exec('BEGIN IMMEDIATE');
        } else {
            $connection->beginTransaction();
        }

        try {
            $result = $write($connection, $sqlite ? '' : ' FOR UPDATE');
            $connection->commit();
            return $result;
        } catch (Throwable $exception) {
            $this->db->cancelTransaction();
            throw $exception;
        }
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
