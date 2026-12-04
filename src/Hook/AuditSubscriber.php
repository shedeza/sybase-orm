<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

use SybaseORM\ORM\UnitOfWorkInterface;

/**
 * Event subscriber that records audit trail entries for #[Auditable] entities.
 *
 * Captures INSERT, UPDATE, and DELETE operations with changed field data.
 *
 * Usage:
 *     $auditSubscriber = new AuditSubscriber($unitOfWork);
 *     $auditSubscriber->setCurrentUser('admin@example.com');
 *     $hookDispatcher->addSubscriber($auditSubscriber);
 *
 *     // After operations, retrieve the audit log:
 *     $entries = $auditSubscriber->getEntries();
 *
 * For persistent storage, extend this class and override `persistEntry()`.
 */
class AuditSubscriber implements ContextAwareEventSubscriberInterface
{
    /** @var array<int, AuditEntry> */
    private array $entries = [];

    private ?string $currentUser = null;

    public function __construct(
        private readonly ?UnitOfWorkInterface $unitOfWork = null,
    ) {}

    /**
     * Sets the current user identifier for audit entries.
     */
    public function setCurrentUser(?string $user): void
    {
        $this->currentUser = $user;
    }

    public function getSubscribedEvents(): array
    {
        return ['PostPersist', 'PostUpdate', 'PostRemove', 'PostRestore'];
    }

    public function onEvent(object $entity, string $hookType): void
    {
        $this->onEventWithContext($entity, $hookType, new LifecycleEventContext());
    }

    public function onEventWithContext(object $entity, string $hookType, LifecycleEventContext $context): void
    {
        $reflection = new \ReflectionClass($entity);
        $attrs = $reflection->getAttributes(\SybaseORM\Attribute\Auditable::class);

        if (empty($attrs)) {
            return;
        }

        $operation = match ($hookType) {
            'PostPersist' => 'INSERT',
            'PostUpdate' => 'UPDATE',
            'PostRemove' => 'DELETE',
            'PostRestore' => 'RESTORE',
            default => null,
        };

        if ($operation === null) {
            return;
        }

        $changeset = $context->changeset;
        if ($changeset === [] && $operation === 'UPDATE' && $this->unitOfWork !== null) {
            $changeset = $this->unitOfWork->computeChangeset($entity);
        }

        $entityId = $context->entityId ?? $this->extractEntityId($entity);

        $entry = new AuditEntry(
            entityClass: $entity::class,
            entityId: $entityId,
            operation: $operation,
            changeset: $changeset,
            user: $this->currentUser,
            timestamp: new \DateTimeImmutable(),
            connectionName: $context->connectionName,
        );

        $this->entries[] = $entry;
        $this->persistEntry($entry);
    }

    /**
     * Returns all audit entries collected in this session.
     *
     * @return AuditEntry[]
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /**
     * Clears collected entries.
     */
    public function clear(): void
    {
        $this->entries = [];
    }

    /**
     * Override this method to persist audit entries to a database/file/queue.
     * Default implementation is no-op (entries are only kept in memory).
     */
    protected function persistEntry(AuditEntry $entry): void
    {
        // Override in subclass for persistent storage
    }

    private function extractEntityId(object $entity): mixed
    {
        $reflection = new \ReflectionClass($entity);
        $ids = [];

        foreach ($reflection->getProperties() as $prop) {
            $idAttrs = $prop->getAttributes(\SybaseORM\Attribute\Id::class);
            if (!empty($idAttrs)) {
                $prop->setAccessible(true);
                $ids[$prop->getName()] = $prop->isInitialized($entity) ? $prop->getValue($entity) : null;
            }
        }

        if ($ids === []) {
            return null;
        }

        if (count($ids) === 1) {
            return reset($ids);
        }

        return $ids;
    }
}
