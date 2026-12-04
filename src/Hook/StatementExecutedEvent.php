<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

/**
 * Event dispatched whenever a write SQL statement is executed via ConnectionManager::executeStatement().
 *
 * Covers UnitOfWork writes as well as bulk OQL updates/deletes, QueryBuilder execute(),
 * NativeQuery::executeStatement(), and direct ConnectionManager::executeStatement() calls.
 */
final class StatementExecutedEvent
{
    /**
     * @param array<int|string, mixed> $params
     */
    public function __construct(
        public readonly string $sql,
        public readonly array $params,
        public readonly int $rowCount,
        public readonly ?string $connectionName = null,
        public readonly \DateTimeImmutable $timestamp = new \DateTimeImmutable(),
    ) {}
}
