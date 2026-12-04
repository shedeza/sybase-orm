<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

/**
 * Interface for subscribers that listen to raw write SQL executions (executeStatement).
 */
interface StatementSubscriberInterface
{
    /**
     * Called after ConnectionManager::executeStatement() executes a write statement.
     */
    public function onStatementExecuted(StatementExecutedEvent $event): void;
}
