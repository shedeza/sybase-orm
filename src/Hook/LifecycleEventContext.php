<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

/**
 * Immutable context passed to context-aware lifecycle subscribers.
 *
 * Carries the pre-commit changeset (for UPDATEs, preserved before snapshot replacement),
 * the entity identifier (scalar or composite array), and the logical connection name.
 */
final class LifecycleEventContext
{
    /**
     * @param array<string, array{old: mixed, new: mixed}> $changeset
     */
    public function __construct(
        public readonly array $changeset = [],
        public readonly mixed $entityId = null,
        public readonly ?string $connectionName = null,
    ) {}
}
