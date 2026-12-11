<?php

declare(strict_types=1);

namespace SybaseORM\Connection;

/**
 * Reusable delegation trait for ConnectionManagerInterface decorators.
 *
 * Classes wrapping a ConnectionManagerInterface (for example, read-only wrappers,
 * instrumentation, or custom guards) can use this trait and only override the
 * specific methods they want to intercept.
 */
trait DelegatingConnectionManagerTrait
{
    abstract protected function getWrappedConnection(): ConnectionManagerInterface;

    public function getConnection(): \PDO
    {
        return $this->getWrappedConnection()->getConnection();
    }

    public function executeQuery(string $sql, array $params = []): \PDOStatement
    {
        return $this->getWrappedConnection()->executeQuery($sql, $params);
    }

    public function executeStatement(string $sql, array $params = []): int
    {
        return $this->getWrappedConnection()->executeStatement($sql, $params);
    }

    public function fetchAssociative(string $sql, array $params = []): ?array
    {
        return $this->getWrappedConnection()->fetchAssociative($sql, $params);
    }

    public function fetchAllAssociative(string $sql, array $params = []): array
    {
        return $this->getWrappedConnection()->fetchAllAssociative($sql, $params);
    }

    public function fetchOne(string $sql, array $params = []): mixed
    {
        return $this->getWrappedConnection()->fetchOne($sql, $params);
    }

    public function iterateAssociative(string $sql, array $params = []): \Generator
    {
        return $this->getWrappedConnection()->iterateAssociative($sql, $params);
    }

    public function beginTransaction(): void
    {
        $this->getWrappedConnection()->beginTransaction();
    }

    public function commit(): void
    {
        $this->getWrappedConnection()->commit();
    }

    public function rollback(): void
    {
        $this->getWrappedConnection()->rollback();
    }

    public function setTransactionIsolation(string $level): void
    {
        $this->getWrappedConnection()->setTransactionIsolation($level);
    }

    public function convertResultRow(array $row): array
    {
        return $this->getWrappedConnection()->convertResultRow($row);
    }

    public function ping(): bool
    {
        return $this->getWrappedConnection()->ping();
    }

    public function getServerVersion(): string
    {
        return $this->getWrappedConnection()->getServerVersion();
    }

    public function isInTransaction(): bool
    {
        return $this->getWrappedConnection()->isInTransaction();
    }
}
