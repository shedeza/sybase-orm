<?php

declare(strict_types=1);

namespace SybaseORM\Connection;

/**
 * Extended connection interface providing auto-closing fetch helpers
 * that guarantee PDOStatement::closeCursor() is called in a finally block.
 */
interface FetchableConnectionInterface extends ConnectionManagerInterface
{
    /**
     * Executes a query and returns the first row as an associative array, or null if no rows match.
     * Always closes the cursor before returning.
     *
     * @return array<string, mixed>|null
     */
    public function fetchAssociative(string $sql, array $params = []): ?array;

    /**
     * Executes a query and returns all rows as associative arrays.
     * Always closes the cursor before returning.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchAllAssociative(string $sql, array $params = []): array;

    /**
     * Executes a query and returns the first column of the first row, or null/false if no rows match.
     * Always closes the cursor before returning.
     */
    public function fetchOne(string $sql, array $params = []): mixed;

    /**
     * Executes a query and yields each row as an associative array.
     * Always closes the cursor when iteration finishes or is aborted.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterateAssociative(string $sql, array $params = []): \Generator;
}
