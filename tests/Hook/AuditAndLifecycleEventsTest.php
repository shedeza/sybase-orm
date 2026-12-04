<?php

declare(strict_types=1);

namespace SybaseORM\Tests\Hook;

use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SybaseORM\Attribute\Auditable;
use SybaseORM\Attribute\Column;
use SybaseORM\Attribute\Entity;
use SybaseORM\Attribute\Id;
use SybaseORM\Attribute\SoftDelete;
use SybaseORM\Connection\ConnectionManagerInterface;
use SybaseORM\Dialect\SybaseDialect;
use SybaseORM\Exception\PersistenceException;
use SybaseORM\Hook\AuditSubscriber;
use SybaseORM\Hook\EntityChangedEvent;
use SybaseORM\Hook\EventSubscriberInterface;
use SybaseORM\Hook\FlushEvent;
use SybaseORM\Hook\FlushEventSubscriberInterface;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hook\StatementExecutedEvent;
use SybaseORM\Hook\StatementSubscriberInterface;
use SybaseORM\Hook\SymfonyEventDispatcherSubscriber;
use SybaseORM\Metadata\MetadataReader;
use SybaseORM\ORM\IdentityMap;
use SybaseORM\ORM\UnitOfWork;
use SybaseORM\Type\TypeCaster;

final class AuditAndLifecycleEventsTest extends TestCase
{
    public function testPostUpdatePreservesChangesetAndContextInAuditSubscriber(): void
    {
        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $connMock->method('isInTransaction')->willReturn(false);
        $connMock->expects($this->once())->method('executeStatement')->willReturn(1);

        $metadataReader = new MetadataReader();
        $hookDispatcher = new HookDispatcher($metadataReader, connectionName: 'academica');
        $audit = new AuditSubscriber();
        $audit->setCurrentUser('uam_user');
        $hookDispatcher->addSubscriber($audit);

        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: $metadataReader,
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
            hookDispatcher: $hookDispatcher,
        );

        $entity = new AuditableDocEntity();
        $entity->id = 42;
        $entity->title = 'Original';
        $uow->registerClean($entity);

        $entity->title = 'Updated';
        $uow->commit();

        $entries = $audit->getEntries();
        $this->assertCount(1, $entries);
        $this->assertSame('UPDATE', $entries[0]->operation);
        $this->assertSame(42, $entries[0]->entityId);
        $this->assertSame('academica', $entries[0]->connectionName);
        $this->assertSame('uam_user', $entries[0]->user);
        $this->assertSame([
            'title' => ['old' => 'Original', 'new' => 'Updated'],
        ], $entries[0]->changeset);
    }

    public function testPostPersistAndPostRemoveIncludeStateAndCompositeId(): void
    {
        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $connMock->method('isInTransaction')->willReturn(false);
        $connMock->expects($this->exactly(2))->method('executeStatement')->willReturn(1);

        $metadataReader = new MetadataReader();
        $hookDispatcher = new HookDispatcher($metadataReader, connectionName: 'nomina');
        $audit = new AuditSubscriber();
        $hookDispatcher->addSubscriber($audit);

        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: $metadataReader,
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
            hookDispatcher: $hookDispatcher,
        );

        $entity = new AuditableDocEntity();
        $entity->id = 7;
        $entity->title = 'Nuevo';

        $uow->registerNew($entity);
        $uow->commit();

        $uow->registerDeleted($entity);
        $uow->commit();

        $entries = $audit->getEntries();
        $this->assertCount(2, $entries);

        $this->assertSame('INSERT', $entries[0]->operation);
        $this->assertSame(['id' => ['old' => null, 'new' => 7], 'title' => ['old' => null, 'new' => 'Nuevo']], $entries[0]->changeset);

        $this->assertSame('DELETE', $entries[1]->operation);
        $this->assertSame(['id' => ['old' => 7, 'new' => null], 'title' => ['old' => 'Nuevo', 'new' => null]], $entries[1]->changeset);
        $this->assertSame('nomina', $entries[1]->connectionName);
    }

    public function testPostFlushAndOnRollbackEventsAreDispatched(): void
    {
        $events = [];
        $flushSub = new class ($events) implements FlushEventSubscriberInterface {
            /** @param array<int, FlushEvent> $events */
            public function __construct(private array &$events) {}

            public function onPostFlush(FlushEvent $event): void
            {
                $this->events[] = $event;
            }

            public function onRollback(FlushEvent $event): void
            {
                $this->events[] = $event;
            }
        };

        // 1. Successful commit -> PostFlush
        $connOk = $this->createMock(ConnectionManagerInterface::class);
        $connOk->method('isInTransaction')->willReturn(false);
        $connOk->method('executeStatement')->willReturn(1);

        $metadataReader = new MetadataReader();
        $dispatcher = new HookDispatcher($metadataReader, connectionName: 'default');
        $dispatcher->addFlushSubscriber($flushSub);

        $uowOk = new UnitOfWork(
            connectionManager: $connOk,
            metadataReader: $metadataReader,
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
            hookDispatcher: $dispatcher,
        );

        $entity = new AuditableDocEntity();
        $entity->id = 1;
        $entity->title = 'Commit';
        $uowOk->registerNew($entity);
        $uowOk->commit();

        $this->assertCount(1, $events);
        $this->assertSame(FlushEvent::POST_FLUSH, $events[0]->eventType);
        $this->assertTrue($events[0]->ownTransaction);
        $this->assertSame('default', $events[0]->connectionName);
        $this->assertCount(1, $events[0]->operations);
        $this->assertSame('INSERT', $events[0]->operations[0]['operation']);

        // 2. Failed commit -> OnRollback
        $connFail = $this->createMock(ConnectionManagerInterface::class);
        $connFail->method('isInTransaction')->willReturn(false);
        $connFail->method('executeStatement')->willThrowException(new PersistenceException('DB error'));

        $uowFail = new UnitOfWork(
            connectionManager: $connFail,
            metadataReader: $metadataReader,
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
            hookDispatcher: $dispatcher,
        );

        $entityFail = new AuditableDocEntity();
        $entityFail->id = 2;
        $entityFail->title = 'Fail';
        $uowFail->registerNew($entityFail);

        try {
            $uowFail->commit();
            $this->fail('Expected PersistenceException');
        } catch (PersistenceException) {
            // expected
        }

        $this->assertCount(2, $events);
        $this->assertSame(FlushEvent::ON_ROLLBACK, $events[1]->eventType);
        $this->assertInstanceOf(PersistenceException::class, $events[1]->exception);
    }

    public function testPostRestoreEventIsDispatched(): void
    {
        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $connMock->method('isInTransaction')->willReturn(false);
        $connMock->expects($this->once())->method('executeStatement')->willReturn(1);

        $metadataReader = new MetadataReader();
        $dispatcher = new HookDispatcher($metadataReader, connectionName: 'default');
        $audit = new AuditSubscriber();
        $dispatcher->addSubscriber($audit);

        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: $metadataReader,
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
            hookDispatcher: $dispatcher,
        );

        $entity = new SoftDeletableAuditableEntity();
        $entity->id = 9;
        $uow->registerRestored($entity);
        $uow->commit();

        $entries = $audit->getEntries();
        $this->assertCount(1, $entries);
        $this->assertSame('RESTORE', $entries[0]->operation);
        $this->assertSame(9, $entries[0]->entityId);
    }

    public function testFailurePolicyIsolateLogsAndContinuesWithoutAbortingFlush(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $dispatcher = new HookDispatcher(new MetadataReader(), logger: $logger);

        $failingSub = new class implements EventSubscriberInterface {
            public function getSubscribedEvents(): array
            {
                return ['PostPersist'];
            }

            public function onEvent(object $entity, string $hookType): void
            {
                throw new \RuntimeException('Audit DB down');
            }
        };

        $called = false;
        $healthySub = new class ($called) implements EventSubscriberInterface {
            public function __construct(private bool &$called) {}

            public function getSubscribedEvents(): array
            {
                return ['PostPersist'];
            }

            public function onEvent(object $entity, string $hookType): void
            {
                $this->called = true;
            }
        };

        $dispatcher->addSubscriber($failingSub, HookDispatcher::FAILURE_POLICY_ISOLATE);
        $dispatcher->addSubscriber($healthySub);

        $dispatcher->dispatch(new AuditableDocEntity(), 'PostPersist');
        $this->assertTrue($called);
    }

    public function testSymfonyEventDispatcherSubscriberForwardsContextAndFlushEvents(): void
    {
        $dispatched = [];
        $psrDispatcher = new class ($dispatched) implements EventDispatcherInterface {
            /** @param array<int, object> $dispatched */
            public function __construct(private array &$dispatched) {}

            public function dispatch(object $event): object
            {
                $this->dispatched[] = $event;

                return $event;
            }
        };

        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $connMock->method('isInTransaction')->willReturn(false);
        $connMock->method('executeStatement')->willReturn(1);

        $metadataReader = new MetadataReader();
        $hookDispatcher = new HookDispatcher($metadataReader, connectionName: 'academica');
        $hookDispatcher->addSubscriber(new SymfonyEventDispatcherSubscriber($psrDispatcher));

        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: $metadataReader,
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
            hookDispatcher: $hookDispatcher,
        );

        $entity = new AuditableDocEntity();
        $entity->id = 5;
        $entity->title = 'A';
        $uow->registerClean($entity);
        $entity->title = 'B';
        $uow->commit();

        $this->assertCount(2, $dispatched);
        $this->assertInstanceOf(EntityChangedEvent::class, $dispatched[0]);
        $this->assertSame(['title' => ['old' => 'A', 'new' => 'B']], $dispatched[0]->changeset);
        $this->assertSame(5, $dispatched[0]->entityId);
        $this->assertSame('academica', $dispatched[0]->connectionName);

        $this->assertInstanceOf(FlushEvent::class, $dispatched[1]);
        $this->assertSame(FlushEvent::POST_FLUSH, $dispatched[1]->eventType);
    }

    public function testStatementExecutedEventIsDispatchedAndSupportsIsolatePolicy(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $dispatcher = new HookDispatcher(new MetadataReader(), logger: $logger, connectionName: 'nomina');

        $failingStmtSub = new class implements StatementSubscriberInterface {
            public function onStatementExecuted(StatementExecutedEvent $event): void
            {
                throw new \RuntimeException('Audit sink offline');
            }
        };

        $captured = [];
        $healthyStmtSub = new class ($captured) implements StatementSubscriberInterface {
            /** @param array<int, StatementExecutedEvent> $captured */
            public function __construct(private array &$captured) {}

            public function onStatementExecuted(StatementExecutedEvent $event): void
            {
                $this->captured[] = $event;
            }
        };

        $dispatched = [];
        $psrDispatcher = new class ($dispatched) implements EventDispatcherInterface {
            /** @param array<int, object> $dispatched */
            public function __construct(private array &$dispatched) {}

            public function dispatch(object $event): object
            {
                $this->dispatched[] = $event;

                return $event;
            }
        };

        $dispatcher->addStatementSubscriber($failingStmtSub, HookDispatcher::FAILURE_POLICY_ISOLATE);
        $dispatcher->addStatementSubscriber($healthyStmtSub);
        $dispatcher->addSubscriber(new SymfonyEventDispatcherSubscriber($psrDispatcher));

        $dispatcher->dispatchStatement(new StatementExecutedEvent(
            sql: 'UPDATE plaza SET activa = ? WHERE plaza_cl = ?',
            params: [0, 'P100'],
            rowCount: 3,
        ));

        $this->assertCount(1, $captured);
        $this->assertSame('nomina', $captured[0]->connectionName);
        $this->assertSame(3, $captured[0]->rowCount);
        $this->assertSame([0, 'P100'], $captured[0]->params);

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(StatementExecutedEvent::class, $dispatched[0]);
        $this->assertSame('nomina', $dispatched[0]->connectionName);
    }
}

#[Entity(table: 'auditable_doc')]
#[Auditable]
class AuditableDocEntity
{
    #[Id]
    #[Column]
    public int $id = 0;

    #[Column]
    public string $title = '';
}

#[Entity(table: 'soft_auditable')]
#[Auditable]
#[SoftDelete]
class SoftDeletableAuditableEntity
{
    #[Id]
    #[Column]
    public int $id = 0;

    #[Column(type: 'datetime', nullable: true)]
    public ?\DateTimeInterface $deletedAt = null;
}
