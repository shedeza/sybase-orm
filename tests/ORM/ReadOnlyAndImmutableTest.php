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
use SybaseORM\Dialect\SybaseDialect;
use SybaseORM\Exception\PersistenceException;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hydrator\Hydrator;
use SybaseORM\Metadata\MetadataReader;
use SybaseORM\ORM\EntityManager;
use SybaseORM\ORM\IdentityMap;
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
