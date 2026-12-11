<?php

declare(strict_types=1);

namespace SybaseORM\Exception;

/**
 * Thrown when Sybase ASE / DB-Library rejects an operation due to pending unread results (error 20019).
 */
final class ResultsPendingException extends PersistenceException
{
    public function __construct(
        string $message,
        public readonly ?string $failedSql = null,
        public readonly ?string $openStatementSql = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 20019, $previous);
    }
}
