<?php

declare(strict_types=1);

namespace SybaseORM\Exception;

/**
 * Thrown in strict cursor mode when a new query is executed while a previous
 * statement is still mid-read on the same connection (which would truncate it in pdo_dblib).
 */
final class NestedQueryException extends PersistenceException
{
    public function __construct(
        string $message,
        public readonly ?string $newSql = null,
        public readonly ?string $openStatementSql = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 20019, $previous);
    }
}
