<?php

namespace Kanboard\Plugin\Reckoner\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use Throwable;

final class LineModel extends Base
{
    public function replaceAll(int $sheetId, array $expressions, int $expectedRevision, int $userId): int
    {
        $connection = $this->db->getConnection();
        // The revision update is the first statement and acquires SQLite's write lock.
        $connection->beginTransaction();
        try {
            $update = $connection->prepare(
                'UPDATE reckoner_sheets SET revision = revision + 1, updated_by = ?, updated_at = ?
                 WHERE id = ? AND revision = ?'
            );
            $update->execute([$userId, time(), $sheetId, $expectedRevision]);
            if ($update->rowCount() !== 1) {
                throw new StaleSheetException('This sheet changed; reload.');
            }

            $delete = $connection->prepare('DELETE FROM reckoner_lines WHERE sheet_id = ?');
            $delete->execute([$sheetId]);
            $this->insertExpressions($sheetId, $expressions);

            $connection->commit();
            return $expectedRevision + 1;
        } catch (Throwable $exception) {
            $this->db->cancelTransaction();
            throw $exception;
        }
    }

    /** @return list<string> */
    public function expressions(int $sheetId): array
    {
        $lines = $this->db->getConnection()->prepare(
            'SELECT expression FROM reckoner_lines WHERE sheet_id = ? ORDER BY position, id'
        );
        $lines->execute([$sheetId]);
        return $lines->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<int, int> */
    public function counts(array $sheetIds): array
    {
        if ($sheetIds === []) {
            return [];
        }

        $counts = array_fill_keys($sheetIds, 0);
        $placeholders = implode(', ', array_fill(0, count($counts), '?'));
        $grouped = $this->db->getConnection()->prepare(
            "SELECT sheet_id, COUNT(*) FROM reckoner_lines WHERE sheet_id IN ($placeholders) GROUP BY sheet_id"
        );
        $grouped->execute(array_keys($counts));
        foreach ($grouped->fetchAll(PDO::FETCH_KEY_PAIR) as $sheetId => $count) {
            $counts[$sheetId] = (int) $count;
        }

        return $counts;
    }

    /** @internal Called inside a transaction for a new sheet or after clearing its lines. */
    public function insertExpressions(int $sheetId, array $expressions): void
    {
        if (count($expressions) > Limits::SHEET_LINES_MAX) {
            throw new SheetLimitException('Too many lines for this sheet.');
        }

        $insert = $this->db->getConnection()->prepare(
            'INSERT INTO reckoner_lines (sheet_id, position, expression) VALUES (?, ?, ?)'
        );
        $position = 1;
        foreach ($expressions as $expression) {
            if (!is_string($expression) || !mb_check_encoding($expression, 'UTF-8') || str_contains($expression, "\0")) {
                throw new InvalidArgumentException('An expression must be valid UTF-8 text without NUL bytes.');
            }
            if (mb_strlen($expression, 'UTF-8') > Limits::EXPRESSION_MAX_CHARS) {
                throw new SheetLimitException('A sheet expression is too long.');
            }
            $insert->execute([$sheetId, $position++, $expression]);
        }
    }
}
