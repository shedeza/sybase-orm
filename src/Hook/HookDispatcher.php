<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

use Psr\Log\LoggerInterface;
use SybaseORM\Metadata\MetadataReaderInterface;

/**
 * Dispatches lifecycle hook methods on entities.
 *
 * Reads the lifecycleHooks map from ClassMetadata and invokes
 * the annotated methods at the appropriate moment. If a hook
 * method throws an exception it propagates unmodified, which
 * allows the caller (e.g. UnitOfWork) to cancel the operation.
 */
final class HookDispatcher
{
    public const FAILURE_POLICY_PROPAGATE = 'propagate';
    public const FAILURE_POLICY_ISOLATE = 'isolate';

    /** @var array<int, array{subscriber: EventSubscriberInterface, policy: string}> */
    private array $subscribers = [];

    /** @var array<int, array{subscriber: FlushEventSubscriberInterface, policy: string}> */
    private array $flushSubscribers = [];

    /** @var array<int, array{subscriber: StatementSubscriberInterface, policy: string}> */
    private array $statementSubscribers = [];

    public function __construct(
        private readonly MetadataReaderInterface $metadataReader,
        private ?LoggerInterface $logger = null,
        private ?string $connectionName = null,
    ) {}

    public function setConnectionName(?string $connectionName): void
    {
        $this->connectionName = $connectionName;
    }

    public function getConnectionName(): ?string
    {
        return $this->connectionName;
    }

    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Registers an external event subscriber with an optional failure policy.
     *
     * @param string $failurePolicy 'propagate' (default, aborts flush on exception) or 'isolate' (logs and continues).
     *
     * @throws \InvalidArgumentException When $failurePolicy is not 'propagate' or 'isolate'.
     */
    public function addSubscriber(
        EventSubscriberInterface $subscriber,
        string $failurePolicy = self::FAILURE_POLICY_PROPAGATE,
    ): void {
        $this->assertValidFailurePolicy($failurePolicy);
        $this->subscribers[] = [
            'subscriber' => $subscriber,
            'policy' => $failurePolicy,
        ];

        if ($subscriber instanceof FlushEventSubscriberInterface) {
            $this->flushSubscribers[] = [
                'subscriber' => $subscriber,
                'policy' => $failurePolicy,
            ];
        }

        if ($subscriber instanceof StatementSubscriberInterface) {
            $this->statementSubscribers[] = [
                'subscriber' => $subscriber,
                'policy' => $failurePolicy,
            ];
        }
    }

    /**
     * Registers a statement-level subscriber (ConnectionManager::executeStatement).
     *
     * @param string $failurePolicy 'propagate' or 'isolate'.
     */
    public function addStatementSubscriber(
        StatementSubscriberInterface $subscriber,
        string $failurePolicy = self::FAILURE_POLICY_PROPAGATE,
    ): void {
        $this->assertValidFailurePolicy($failurePolicy);
        $this->statementSubscribers[] = [
            'subscriber' => $subscriber,
            'policy' => $failurePolicy,
        ];
    }

    /**
     * Registers a flush-level subscriber (PostFlush / OnRollback).
     *
     * @param string $failurePolicy 'propagate' or 'isolate'.
     */
    public function addFlushSubscriber(
        FlushEventSubscriberInterface $subscriber,
        string $failurePolicy = self::FAILURE_POLICY_PROPAGATE,
    ): void {
        $this->assertValidFailurePolicy($failurePolicy);
        $this->flushSubscribers[] = [
            'subscriber' => $subscriber,
            'policy' => $failurePolicy,
        ];
    }

    /**
     * Returns all registered subscribers.
     *
     * @return EventSubscriberInterface[]
     */
    public function getSubscribers(): array
    {
        return array_map(
            static fn(array $entry): EventSubscriberInterface => $entry['subscriber'],
            $this->subscribers,
        );
    }

    /** @var string[] Valid lifecycle hook type names */
    private const VALID_HOOK_TYPES = [
        'PrePersist',
        'PostPersist',
        'PreUpdate',
        'PostUpdate',
        'PreRemove',
        'PostRemove',
        'PostRestore',
    ];

    /**
     * Returns the list of supported lifecycle hook type names.
     *
     * @return string[]
     */
    public static function getSupportedHookTypes(): array
    {
        return self::VALID_HOOK_TYPES;
    }

    /**
     * Dispatches a lifecycle hook on the given entity.
     *
     * @param object $entity   The entity instance whose hook methods will be called.
     * @param string $hookType The hook type name (e.g. "PrePersist", "PostPersist", etc.).
     *
     * @throws \InvalidArgumentException If the hook type is not valid.
     * @throws \RuntimeException If a hook method does not exist on the entity.
     * @throws \Throwable Re-throws any exception raised by a hook method.
     */
    public function dispatch(object $entity, string $hookType, ?LifecycleEventContext $context = null): void
    {
        $metadata = $this->metadataReader->getClassMetadata($entity::class);

        // 0. Handle automatic timestamps
        $this->handleTimestamps($entity, $hookType);

        // 1. Dispatch entity-level hooks (attribute-based)
        $methods = $metadata->lifecycleHooks[$hookType] ?? [];

        foreach ($methods as $method) {
            if (!method_exists($entity, $method)) {
                throw new \RuntimeException(sprintf(
                    'Lifecycle hook method "%s::%s" for hook "%s" does not exist.',
                    $entity::class,
                    $method,
                    $hookType,
                ));
            }
            $entity->$method();
        }

        // 2. Dispatch entity listeners (external classes via #[EntityListener])
        $this->dispatchEntityListeners($entity, $hookType);

        $resolvedContext = $context === null
            ? new LifecycleEventContext(connectionName: $this->connectionName)
            : ($context->connectionName === null && $this->connectionName !== null
                ? new LifecycleEventContext($context->changeset, $context->entityId, $this->connectionName)
                : $context);

        // 3. Notify external subscribers
        foreach ($this->subscribers as $entry) {
            $subscriber = $entry['subscriber'];
            if (!in_array($hookType, $subscriber->getSubscribedEvents(), true)) {
                continue;
            }

            try {
                if ($subscriber instanceof ContextAwareEventSubscriberInterface) {
                    $subscriber->onEventWithContext($entity, $hookType, $resolvedContext);
                } else {
                    $subscriber->onEvent($entity, $hookType);
                }
            } catch (\Throwable $e) {
                if ($entry['policy'] === self::FAILURE_POLICY_ISOLATE) {
                    $this->logger?->error('Isolated lifecycle subscriber failure', [
                        'subscriber' => $subscriber::class,
                        'hook' => $hookType,
                        'entity' => $entity::class,
                        'exception' => $e->getMessage(),
                    ]);
                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * Dispatches a flush-level event (PostFlush or OnRollback) to registered flush subscribers.
     */
    public function dispatchFlush(FlushEvent $event): void
    {
        $resolvedEvent = ($event->connectionName === null && $this->connectionName !== null)
            ? new FlushEvent(
                $event->eventType,
                $event->operations,
                $this->connectionName,
                $event->ownTransaction,
                $event->exception,
            )
            : $event;

        foreach ($this->flushSubscribers as $entry) {
            $subscriber = $entry['subscriber'];

            try {
                if ($resolvedEvent->eventType === FlushEvent::POST_FLUSH) {
                    $subscriber->onPostFlush($resolvedEvent);
                } elseif ($resolvedEvent->eventType === FlushEvent::ON_ROLLBACK) {
                    $subscriber->onRollback($resolvedEvent);
                }
            } catch (\Throwable $e) {
                if ($entry['policy'] === self::FAILURE_POLICY_ISOLATE) {
                    $this->logger?->error('Isolated flush subscriber failure', [
                        'subscriber' => $subscriber::class,
                        'event' => $resolvedEvent->eventType,
                        'exception' => $e->getMessage(),
                    ]);
                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * Dispatches a write-statement execution event to registered statement subscribers.
     */
    public function dispatchStatement(StatementExecutedEvent $event): void
    {
        $resolvedEvent = ($event->connectionName === null && $this->connectionName !== null)
            ? new StatementExecutedEvent(
                $event->sql,
                $event->params,
                $event->rowCount,
                $this->connectionName,
                $event->timestamp,
            )
            : $event;

        foreach ($this->statementSubscribers as $entry) {
            try {
                $entry['subscriber']->onStatementExecuted($resolvedEvent);
            } catch (\Throwable $e) {
                if ($entry['policy'] === self::FAILURE_POLICY_ISOLATE) {
                    $this->logger?->error('Isolated statement subscriber failure', [
                        'subscriber' => $entry['subscriber']::class,
                        'exception' => $e->getMessage(),
                    ]);
                    continue;
                }

                throw $e;
            }
        }
    }

    private function assertValidFailurePolicy(string $failurePolicy): void
    {
        if (!in_array($failurePolicy, [self::FAILURE_POLICY_PROPAGATE, self::FAILURE_POLICY_ISOLATE], true)) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid failure policy "%s". Expected "%s" or "%s".',
                $failurePolicy,
                self::FAILURE_POLICY_PROPAGATE,
                self::FAILURE_POLICY_ISOLATE,
            ));
        }
    }

    /**
     * Handles automatic timestamp management via #[Timestamps] attribute.
     */
    private function handleTimestamps(object $entity, string $hookType): void
    {
        $reflection = new \ReflectionClass($entity);
        $attrs = $reflection->getAttributes(\SybaseORM\Attribute\Timestamps::class);

        if (empty($attrs)) {
            return;
        }

        $timestamps = $attrs[0]->newInstance();
        $now = new \DateTimeImmutable();

        if ($hookType === 'PrePersist') {
            if ($reflection->hasProperty($timestamps->createdAt)) {
                $prop = $reflection->getProperty($timestamps->createdAt);
                $prop->setAccessible(true);
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $now);
                }
            }
            if ($reflection->hasProperty($timestamps->updatedAt)) {
                $prop = $reflection->getProperty($timestamps->updatedAt);
                $prop->setAccessible(true);
                $prop->setValue($entity, $now);
            }
        } elseif ($hookType === 'PreUpdate') {
            if ($reflection->hasProperty($timestamps->updatedAt)) {
                $prop = $reflection->getProperty($timestamps->updatedAt);
                $prop->setAccessible(true);
                $prop->setValue($entity, $now);
            }
        }
    }

    /**
     * Dispatches entity listeners registered via #[EntityListener] attribute.
     */
    private function dispatchEntityListeners(object $entity, string $hookType): void
    {
        $reflection = new \ReflectionClass($entity);
        $attrs = $reflection->getAttributes(\SybaseORM\Attribute\EntityListener::class);

        if (empty($attrs)) {
            return;
        }

        // Convert hook type to camelCase method name: PrePersist → prePersist
        $methodName = lcfirst($hookType);

        foreach ($attrs as $attr) {
            $listenerAttr = $attr->newInstance();
            $listenerClass = $listenerAttr->listenerClass;

            if (!class_exists($listenerClass)) {
                continue;
            }

            $listener = new $listenerClass();

            if (method_exists($listener, $methodName)) {
                $listener->$methodName($entity);
            }
        }
    }

    /**
     * Dispatches multiple lifecycle hooks on the given entity in order.
     *
     * @param object   $entity    The entity instance.
     * @param string[] $hookTypes The hook type names to dispatch in order.
     */
    public function dispatchAll(object $entity, array $hookTypes): void
    {
        foreach ($hookTypes as $hookType) {
            $this->dispatch($entity, $hookType);
        }
    }
}
