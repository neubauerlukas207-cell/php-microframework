<?php

declare(strict_types=1);

namespace TodoApp\Todo;

use PDO;
use RuntimeException;

/**
 * Úložiště úkolů v SQLite přes PDO (vždy s připravenými dotazy).
 */
final class TodoRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS todos (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                title      TEXT    NOT NULL,
                completed  INTEGER NOT NULL DEFAULT 0 CHECK (completed IN (0, 1)),
                created_at TEXT    NOT NULL,
                updated_at TEXT    NOT NULL
            )
            SQL);
    }

    /**
     * @return list<Todo>
     */
    public function list(?bool $completed = null, int $limit = 50, int $offset = 0): array
    {
        $sql = 'SELECT * FROM todos';
        if ($completed !== null) {
            $sql .= ' WHERE completed = :completed';
        }
        $sql .= ' ORDER BY id LIMIT :limit OFFSET :offset';

        $stmt = $this->pdo->prepare($sql);
        if ($completed !== null) {
            $stmt->bindValue(':completed', (int) $completed, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $todos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $todos[] = self::hydrate($row);
        }

        return $todos;
    }

    public function count(?bool $completed = null): int
    {
        if ($completed === null) {
            $stmt = $this->pdo->query('SELECT COUNT(*) FROM todos');
        } else {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM todos WHERE completed = :completed');
            $stmt->execute([':completed' => (int) $completed]);
        }
        if ($stmt === false) {
            throw new RuntimeException('Count query failed');
        }

        return (int) $stmt->fetchColumn();
    }

    public function find(int $id): ?Todo
    {
        $stmt = $this->pdo->prepare('SELECT * FROM todos WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    public function create(string $title, bool $completed = false): Todo
    {
        $now = self::now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO todos (title, completed, created_at, updated_at) VALUES (:title, :completed, :created, :updated)',
        );
        $stmt->execute([':title' => $title, ':completed' => (int) $completed, ':created' => $now, ':updated' => $now]);

        return new Todo((int) $this->pdo->lastInsertId(), $title, $completed, $now, $now);
    }

    /**
     * Uloží změněné hodnoty; vrací null, pokud úkol mezitím zmizel.
     */
    public function update(int $id, ?string $title = null, ?bool $completed = null): ?Todo
    {
        $current = $this->find($id);
        if ($current === null) {
            return null;
        }
        $updated = new Todo(
            $id,
            $title ?? $current->title,
            $completed ?? $current->completed,
            $current->createdAt,
            self::now(),
        );
        $stmt = $this->pdo->prepare(
            'UPDATE todos SET title = :title, completed = :completed, updated_at = :updated WHERE id = :id',
        );
        $stmt->execute([
            ':title' => $updated->title,
            ':completed' => (int) $updated->completed,
            ':updated' => $updated->updatedAt,
            ':id' => $id,
        ]);

        return $updated;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM todos WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<mixed> $row
     */
    private static function hydrate(array $row): Todo
    {
        return new Todo(
            self::intValue($row['id'] ?? null),
            self::stringValue($row['title'] ?? null),
            self::intValue($row['completed'] ?? null) === 1,
            self::stringValue($row['created_at'] ?? null),
            self::stringValue($row['updated_at'] ?? null),
        );
    }

    private static function intValue(mixed $value): int
    {
        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
