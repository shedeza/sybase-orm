<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

/**
 * Event dispatched after a UnitOfWork commit succeeds (PostFlush)
 * or after a rollback occurs (OnRollback).
 */
final class FlushEvent
{
    public const POST_FLUSH = 'PostFlush';
    public const ON_ROLLBACK = 'OnRollback';

    /**
     * @param array<int, array{
     *     entity: object,
     *     entityClass: class-string,
     *     operation: string,
     *     entityId: mixed,
     *     changeset: array<string, array{old: mixed, new: mixed}>
     * }> $operations
     */
    public function __construct(
        public readonly string $eventType,
        public readonly array $operations = [],
        public readonly ?string $connectionName = null,
        public readonly bool $ownTransaction = true,
        public readonly ?\Throwable $exception = null,
    ) {}
}
