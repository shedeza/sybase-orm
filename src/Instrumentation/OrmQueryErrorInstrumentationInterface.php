<?php

declare(strict_types=1);

namespace SybaseORM\Instrumentation;

/**
 * Optional extension of OrmInstrumentationInterface for recording failed SQL/transaction operations.
 */
interface OrmQueryErrorInstrumentationInterface extends OrmInstrumentationInterface
{
    /**
     * Called when a SQL query, statement, or transaction operation fails with an exception.
     */
    public function onQueryError(string $sql, array $params, string $connection, float $timeMs, \Throwable $error): void;
}
