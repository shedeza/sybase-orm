<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

/**
 * Extended subscriber interface that receives a LifecycleEventContext
 * containing changeset, entity ID, and connection name.
 */
interface ContextAwareEventSubscriberInterface extends EventSubscriberInterface
{
    /**
     * Called when a subscribed event is dispatched with full lifecycle context.
     */
    public function onEventWithContext(object $entity, string $hookType, LifecycleEventContext $context): void;
}
