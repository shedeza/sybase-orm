<?php

declare(strict_types=1);

namespace SybaseORM\Tests\ORM;

use PHPUnit\Framework\TestCase;
use SybaseORM\Attribute\Column;
use SybaseORM\Attribute\Entity;
use SybaseORM\Attribute\Id;
use SybaseORM\Attribute\Immutable;
use SybaseORM\Attribute\PrePersist;
use SybaseORM\Cache\CacheManager;
use SybaseORM\Connection\ConnectionManager;
use SybaseORM\Connection\ConnectionManagerInterface;
use SybaseORM\Connection\RetryConnectionManager;
use SybaseORM\Dialect\SybaseDialect;
use SybaseORM\Exception\PersistenceException;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hydrator\Hydrator;
use SybaseORM\Metadata\MetadataReader;
use SybaseORM\ORM\EntityManager;
use SybaseORM\ORM\IdentityMap;
use SybaseORM\ORM\LockMode;
use SybaseORM\ORM\NativeQuery;
use SybaseORM\ORM\UnitOfWork;
use SybaseORM\Proxy\ProxyGenerator;
use SybaseORM\Type\TypeCaster;

/**
 * Tests for read-only connection enforcement in executeQuery/NativeQuery,
 * #[Immutable] entity protection, and EntityManager connection scoping.
 */
final class ReadOnlyAndImmutableTest extends TestCase
{
    public function testReadOnlyConnectionRejectsWriteSqlInExecuteQuery(): void
    {
        $cm = new ConnectionManager([
            'dbname' => 'rhbdd01',
            'read_only' => true,
        ]);

        $writeQueries = [
            'UPDATE empleado SET nombre = ?',
            'DELETE FROM empleado WHERE id = 1',
            'INSERT INTO empleado (id) VALUES (1)',
            'DROP TABLE empleado',
            'EXEC sp_who',
            'SELECT * INTO tmp_emp FROM empleado',
            'WITH cte AS (SELECT id FROM empleado) DELETE FROM cte',
            'SELECT 1; DELETE FROM empleado',
            'select 1 delete from empleado',
            'select 1 exec sp_who',
            'select 1 truncate table plaza',
            'select 1 declare @x int',
            'select 1 use master',
            "/* comment */ UPDATE empleado SET a = '1'",
            "-- comment\nDELETE FROM empleado",
        ];

        foreach ($writeQueries as $sql) {
            try {
                $cm->executeQuery($sql);
                $this->fail('Expected PersistenceException for SQL: ' . $sql);
            } catch (PersistenceException $e) {
                $this->assertStringContainsString('read-only connection "rhbdd01"', $e->getMessage());
            }
        }
    }

    public function testReadOnlyConnectionRejectsNativeQueryWrite(): void
    {
        $cm = new ConnectionManager([
            'dbname' => 'rhbdd01',
            'read_only' => true,
        ]);

        $nq = new NativeQuery($cm, null, 'UPDATE empleado SET nombre = ?');

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage('read-only connection "rhbdd01"');

        $nq->execute(['Test']);
    }

    public function testReadOnlyConnectionAllowsValidSelectQueries(): void
    {
        $cm = new ConnectionManager([
            'dbname' => 'rhbdd01',
            'read_only' => true,
        ]);

        $method = new \ReflectionMethod(ConnectionManager::class, 'assertReadOnlySql');
        $method->setAccessible(true);

        $validQueries = [
            'SELECT * FROM empleado',
            "SELECT updated_at, deleted_at FROM empleado WHERE status = 'UPDATE'",
            'WITH cte AS (SELECT id FROM empleado) SELECT * FROM cte',
            '/* header */ SELECT id FROM empleado -- trailing',
            '(SELECT id FROM empleado)',
        ];

        foreach ($validQueries as $sql) {
            $method->invoke($cm, $sql);
        }

        $this->addToAssertionCount(count($validQueries));
    }

    public function testMetadataReaderDetectsImmutableAttribute(): void
    {
        $reader = new MetadataReader();

        $immutableMeta = $reader->getClassMetadata(ImmutableReportEntity::class);
        $this->assertTrue($immutableMeta->immutable);

        $mutableMeta = $reader->getClassMetadata(MutableEmployeeEntity::class);
        $this->assertFalse($mutableMeta->immutable);
    }

    public function testPersistRemoveRestoreThrowOnImmutableEntity(): void
    {
        $em = $this->createEntityManager();
        $entity = new ImmutableReportEntity();
        $entity->id = 1;
        $entity->total = 100;

        try {
            $em->persist($entity);
            $this->fail('Expected PersistenceException on persist()');
        } catch (PersistenceException $e) {
            $this->assertStringContainsString('Cannot persist immutable entity', $e->getMessage());
            $this->assertFalse($entity->prePersistFired, 'PrePersist hook must not fire for immutable entity');
        }

        try {
            $em->remove($entity);
            $this->fail('Expected PersistenceException on remove()');
        } catch (PersistenceException $e) {
            $this->assertStringContainsString('Cannot remove immutable entity', $e->getMessage());
        }

        try {
            $em->restore($entity);
            $this->fail('Expected PersistenceException on restore()');
        } catch (PersistenceException $e) {
            $this->assertStringContainsString('Cannot restore immutable entity', $e->getMessage());
        }
    }

    public function testImmutableEntityIsNeverUpdatedOnFlush(): void
    {
        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $connMock->method('isInTransaction')->willReturn(false);
        $connMock->expects($this->never())->method('executeStatement');

        $metadataReader = new MetadataReader();
        $identityMap = new IdentityMap();
        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: $metadataReader,
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: $identityMap,
        );

        $entity = new ImmutableReportEntity();
        $entity->id = 1;
        $entity->total = 100;

        $uow->registerClean($entity);
        $entity->total = 999;

        $this->assertSame([], $uow->computeChangeset($entity));

        $uow->commit();
    }

    public function testExecuteUpdateRejectsImmutableEntity(): void
    {
        $em = $this->createEntityManager();
        $em->setEntityClasses([ImmutableReportEntity::class]);

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage('Cannot execute update or delete on immutable entity');

        $em->executeUpdate('UPDATE ImmutableReportEntity e SET e.total = 0');
    }

    public function testConnectionScopedEntityManagerRejectsMismatchedEntity(): void
    {
        $emDefault = $this->createEntityManager(connectionName: 'default');

        $emp = new Rhbdd01EmpleadoEntity();
        $emp->id = 42;

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage('bound to connection "rhbdd01", cannot be used with EntityManager for connection "default"');

        $emDefault->persist($emp);
    }

    public function testConnectionScopedEntityManagerRejectsFindAndRepository(): void
    {
        $emDefault = $this->createEntityManager(connectionName: 'default');

        try {
            $emDefault->find(Rhbdd01EmpleadoEntity::class, 1);
            $this->fail('Expected PersistenceException on find()');
        } catch (PersistenceException $e) {
            $this->assertStringContainsString('bound to connection "rhbdd01"', $e->getMessage());
        }

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage('bound to connection "rhbdd01"');
        $emDefault->getRepository(Rhbdd01EmpleadoEntity::class);
    }

    public function testReadOnlyConnectionBlocksRawGetConnection(): void
    {
        $cm = new ConnectionManager([
            'dbname' => 'rhbdd01',
            'read_only' => true,
        ]);

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage('Cannot access raw PDO connection on read-only connection "rhbdd01"');

        $cm->getConnection();
    }

    public function testIdentityMapSupportsDateTimeInterfaceKeys(): void
    {
        $dt = new \DateTime('2026-12-02 10:15:30.123456');
        $dtImmutable = new \DateTimeImmutable('2026-12-02 10:15:30.123456');

        $this->assertSame('d:2026-12-02 10:15:30.123456', IdentityMap::typedValue($dt));
        $this->assertSame('d:2026-12-02 10:15:30.123456', IdentityMap::typedValue($dtImmutable));

        $key = IdentityMap::deriveKey(['empleadoCl' => 39424, 'iniSabaticFe' => $dt]);
        $this->assertSame('i:39424|d:2026-12-02 10:15:30.123456', $key);

        $map = new IdentityMap();
        $entity = new MutableEmployeeEntity();
        $map->put('Sabatico', ['empleadoCl' => 39424, 'iniSabaticFe' => $dt], $entity);
        $this->assertSame($entity, $map->get('Sabatico', ['empleadoCl' => 39424, 'iniSabaticFe' => $dtImmutable]));
    }

    public function testUnitOfWorkInsertSucceedsWhenRowCountIsMinusOne(): void
    {
        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $connMock->method('isInTransaction')->willReturn(false);
        $connMock->expects($this->once())->method('executeStatement')->willReturn(-1);

        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: new MetadataReader(),
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
        );

        $entity = new MutableEmployeeEntity();
        $entity->id = 10;

        $uow->registerNew($entity);
        $uow->commit();

        $this->assertTrue($uow->isManaged($entity));
    }

    public function testTypeCasterWrapsTinyintWithConvert(): void
    {
        $caster = new TypeCaster();

        $this->assertSame('CONVERT(TINYINT, ?)', $caster->getDatabaseValueSQL('?', 'tinyint'));
        $this->assertSame('CONVERT(REAL, ?)', $caster->getDatabaseValueSQL('?', 'float'));
        $this->assertSame('?', $caster->getDatabaseValueSQL('?', 'int'));
    }

    public function testImmutableAttributeIsAutoloadableViaPsr4(): void
    {
        $this->assertTrue(class_exists(Immutable::class));

        $ref = new \ReflectionClass(ImmutableReportEntity::class);
        $attrs = $ref->getAttributes(Immutable::class);
        $this->assertCount(1, $attrs);
        $this->assertInstanceOf(Immutable::class, $attrs[0]->newInstance());
    }

    public function testUnitOfWorkDetectsInPlaceDateTimeMutationAndIgnoresSameInstantReassignment(): void
    {
        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: new MetadataReader(),
            dialect: new SybaseDialect(),
            typeCaster: new TypeCaster(),
            identityMap: new IdentityMap(),
        );

        $entity = new DateTimeTrackedEntity();
        $entity->id = 1;
        $entity->mutableDate = new \DateTime('2026-12-01 10:00:00');
        $entity->immutableDate = new \DateTimeImmutable('2026-12-01 10:00:00.123456');

        $uow->registerClean($entity);

        // Reassigning a new DateTimeImmutable with the exact same instant must NOT be dirty
        $entity->immutableDate = new \DateTimeImmutable('2026-12-01 10:00:00.123456');
        $this->assertSame([], $uow->computeChangeset($entity));

        // Mutating mutable DateTime in-place MUST be detected because snapshot cloned it
        $entity->mutableDate->modify('+1 day');
        $changeset = $uow->computeChangeset($entity);
        $this->assertArrayHasKey('mutableDate', $changeset);
        $this->assertSame('2026-12-01', $changeset['mutableDate']['old']->format('Y-m-d'));
        $this->assertSame('2026-12-02', $changeset['mutableDate']['new']->format('Y-m-d'));
    }

    public function testConnectionScopedEntityManagerRejectsMergeRefreshLockAndOqlSelect(): void
    {
        $emDefault = $this->createEntityManager(connectionName: 'default');
        $emDefault->setEntityClasses([Rhbdd01EmpleadoEntity::class]);
        $emp = new Rhbdd01EmpleadoEntity();
        $emp->id = 1;

        foreach ([
            fn() => $emDefault->merge($emp),
            fn() => $emDefault->refresh($emp),
            fn() => $emDefault->findWithLock(Rhbdd01EmpleadoEntity::class, 1, LockMode::NONE),
            fn() => $emDefault->lock($emp, LockMode::PESSIMISTIC_WRITE),
            fn() => $emDefault->query('SELECT e FROM Rhbdd01EmpleadoEntity e'),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected PersistenceException for mismatched connection');
            } catch (PersistenceException $e) {
                $this->assertStringContainsString('bound to connection "rhbdd01"', $e->getMessage());
            }
        }
    }

    public function testPessimisticWriteLockRejectsImmutableEntity(): void
    {
        $em = $this->createEntityManager();
        $entity = new ImmutableReportEntity();
        $entity->id = 1;

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage('Cannot acquire pessimistic write lock on immutable entity');

        $em->lock($entity, LockMode::PESSIMISTIC_WRITE);
    }

    public function testRetryConnectionManagerExposesIsReadOnly(): void
    {
        $inner = new ConnectionManager(['dbname' => 'rhbdd01', 'read_only' => true]);
        $retry = new RetryConnectionManager($inner);

        $this->assertTrue($retry->isReadOnly());
    }

    private function createEntityManager(?string $connectionName = null): EntityManager
    {
        $connMock = $this->createMock(ConnectionManagerInterface::class);
        $metadataReader = new MetadataReader();
        $dialect = new SybaseDialect();
        $typeCaster = new TypeCaster();
        $identityMap = new IdentityMap();
        $cacheManager = new CacheManager($identityMap);
        $hookDispatcher = new HookDispatcher($metadataReader);
        $uow = new UnitOfWork(
            connectionManager: $connMock,
            metadataReader: $metadataReader,
            dialect: $dialect,
            typeCaster: $typeCaster,
            identityMap: $identityMap,
            hookDispatcher: $hookDispatcher,
        );
        $hydrator = new Hydrator(
            metadataReader: $metadataReader,
            typeCaster: $typeCaster,
            identityMap: $identityMap,
            unitOfWork: $uow,
            proxyGenerator: new ProxyGenerator(sys_get_temp_dir() . '/sybase-orm-test-proxies'),
            connectionManager: $connMock,
        );

        return new EntityManager(
            connectionManager: $connMock,
            metadataReader: $metadataReader,
            dialect: $dialect,
            typeCaster: $typeCaster,
            hydrator: $hydrator,
            unitOfWork: $uow,
            identityMap: $identityMap,
            hookDispatcher: $hookDispatcher,
            cacheManager: $cacheManager,
            connectionName: $connectionName,
        );
    }
}

#[Entity(table: 'v_report')]
#[Immutable]
class ImmutableReportEntity
{
    #[Id]
    #[Column]
    public int $id = 0;

    #[Column]
    public int $total = 0;

    public bool $prePersistFired = false;

    #[PrePersist]
    public function onPrePersist(): void
    {
        $this->prePersistFired = true;
    }
}

#[Entity(table: 'empleado')]
class MutableEmployeeEntity
{
    #[Id]
    #[Column]
    public int $id = 0;
}

#[Entity(table: 'empleado', connection: 'rhbdd01')]
#[Immutable]
class Rhbdd01EmpleadoEntity
{
    #[Id]
    #[Column]
    public int $id = 0;
}

#[Entity(table: 'date_tracked')]
class DateTimeTrackedEntity
{
    #[Id]
    #[Column]
    public int $id = 0;

    #[Column(type: 'datetime')]
    public \DateTime $mutableDate;

    #[Column(type: 'datetime')]
    public \DateTimeImmutable $immutableDate;
}
