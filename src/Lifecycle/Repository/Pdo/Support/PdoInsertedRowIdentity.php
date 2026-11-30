<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Repository\Pdo\Support;

use Maatify\Slug\Lifecycle\Exception\SlugPersistenceInvariantException;
use PDO;

/**
 * Resolves the identity of a row that the current statement has just inserted.
 *
 * @internal
 */
final class PdoInsertedRowIdentity
{
    /**
     * Returns the inserted row identity after proving it names that row.
     *
     * The identity reported by `lastInsertId()` must be a positive PHP integer, and a
     * row with that identity must hold the given identifying values of the insert.
     * An invalid, out-of-range, or foreign identity raises the given failure.
     *
     * @param non-empty-string $table Package table that received the insert.
     * @param non-empty-array<non-empty-string, int|string> $identifyingColumns Inserted values that identify the row.
     */
    public static function require(PDO $pdo, string $table, array $identifyingColumns, string $failure): int
    {
        $id = filter_var($pdo->lastInsertId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new SlugPersistenceInvariantException($failure);
        }

        $conditions = array_map(
            static fn(string $column): string => sprintf('%1$s = :%1$s', $column),
            array_keys($identifyingColumns),
        );
        $statement = $pdo->prepare(sprintf(
            'SELECT id FROM %s WHERE id = :inserted_id AND %s',
            $table,
            implode(' AND ', $conditions),
        ));
        if ($statement === false || ! $statement->execute(['inserted_id' => $id] + $identifyingColumns)) {
            throw new SlugPersistenceInvariantException($failure);
        }
        try {
            $found = $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        if ((string) $id !== (is_int($found) ? (string) $found : $found)) {
            throw new SlugPersistenceInvariantException($failure);
        }

        return $id;
    }

    private function __construct() {}
}
