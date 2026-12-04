<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Bridges ORM lifecycle hooks to Symfony's EventDispatcher.
 *
 * Register this subscriber on the HookDispatcher to automatically dispatch
 * EntityChangedEvent via Symfony's event system after each lifecycle operation.
 *
 * Usage:
 *     $hookDispatcher->addSubscriber(new SymfonyEventDispatcherSubscriber($eventDispatcher));
 */
final class SymfonyEventDispatcherSubscriber implements ContextAwareEventSubscriberInterface, FlushEventSubscriberInterface, StatementSubscriberInterface
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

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
        $event = new EntityChangedEvent(
            entity: $entity,
            entityClass: $entity::class,
            hookType: $hookType,
            changeset: $context->changeset,
            entityId: $context->entityId,
            connectionName: $context->connectionName,
        );

        $this->eventDispatcher->dispatch($event);
    }

    public function onPostFlush(FlushEvent $event): void
    {
        $this->eventDispatcher->dispatch($event);
    }

    public function onRollback(FlushEvent $event): void
    {
        $this->eventDispatcher->dispatch($event);
    }

    public function onStatementExecuted(StatementExecutedEvent $event): void
    {
        $this->eventDispatcher->dispatch($event);
    }
}
