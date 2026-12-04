<?php

declare(strict_types=1);

namespace SybaseORM\ORM;

use SybaseORM\Connection\ConnectionManagerInterface;
use SybaseORM\Dialect\DialectInterface;
use SybaseORM\Exception\PersistenceException;
use SybaseORM\Hook\FlushEvent;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hook\LifecycleEventContext;
use SybaseORM\Metadata\ClassMetadata;
use SybaseORM\Metadata\ColumnMetadata;
use SybaseORM\Metadata\MetadataReaderInterface;
use SybaseORM\Type\TypeCasterInterface;

/**
 * Tracks entity changes and coordinates persistence within a transaction.
 *
 * Implements dirty checking via property snapshots taken at registerClean() time,
 * and executes INSERTs, UPDATEs, DELETEs in order during commit().
 *
 * Cachea ReflectionProperty para evitar recrearlos en cada operación.
 */
final class UnitOfWork implements UnitOfWorkInterface
{
    /** @var \SplObjectStorage<object, true> */
    private \SplObjectStorage $newEntities;

    /** @var \SplObjectStorage<object, true> */
    private \SplObjectStorage $deletedEntities;

    /** @var \SplObjectStorage<object, true> */
    private \SplObjectStorage $restoredEntities;

    /** @var \SplObjectStorage<object, array<string, mixed>> */
    private \SplObjectStorage $entitySnapshots;

    /** @var \SplObjectStorage<object, true> Entities that have been inserted in any commit — prevents re-insertion */
    private \SplObjectStorage $insertedEntities;

    /**
     * Operations recorded during the current commit() for PostFlush / OnRollback events.
     *
     * @var array<int, array{
     *     entity: object,
     *     entityClass: class-string,
     *     operation: string,
     *     entityId: mixed,
     *     changeset: array<string, array{old: mixed, new: mixed}>
     * }>
     */
    private array $pendingFlushOperations = [];

    /** @var array<string, array<string, \ReflectionProperty>> Caché de ReflectionProperty por clase y propiedad */
    private array $reflectionCache = [];

    /** Maximum number of cached classes in reflection property cache */
    private const REFLECTION_CACHE_MAX = 256;

    /**
     * @var array<string, array<string, mixed>> Caché de planes de INSERT precompilados por clase
     */
    private array $insertPlanCache = [];

    /** Maximum number of cached plans in insert plan cache */
    private const INSERT_PLAN_CACHE_MAX = 256;

    public function __construct(
        private readonly ConnectionManagerInterface $connectionManager,
        private readonly MetadataReaderInterface $metadataReader,
        private readonly DialectInterface $dialect,
        private readonly TypeCasterInterface $typeCaster,
        private readonly IdentityMapInterface $identityMap,
        private readonly ?HookDispatcher $hookDispatcher = null,
        private readonly ?EntityValidator $entityValidator = null,
        private readonly ?InheritanceHandler $inheritanceHandler = null,
    ) {
        $this->newEntities = new \SplObjectStorage();
        $this->deletedEntities = new \SplObjectStorage();
        $this->restoredEntities = new \SplObjectStorage();
        $this->entitySnapshots = new \SplObjectStorage();
        $this->insertedEntities = new \SplObjectStorage();
    }

    public function registerNew(object $entity): void
    {
        $metadata = $this->metadataReader->getClassMetadata($entity::class);
        if ($metadata->immutable) {
            throw new PersistenceException(sprintf(
                'Cannot persist immutable entity "%s".',
                $entity::class,
            ));
        }

        // No registrar como nueva si ya está managed (tiene snapshot)
        if ($this->entitySnapshots->contains($entity)) {
            return;
        }

        // No registrar si ya fue insertada en un commit anterior
        if ($this->insertedEntities->contains($entity)) {
            return;
        }

        $this->newEntities->attach($entity);
    }

    public function registerDeleted(object $entity): void
    {
        $metadata = $this->metadataReader->getClassMetadata($entity::class);
        if ($metadata->immutable) {
            throw new PersistenceException(sprintf(
                'Cannot remove immutable entity "%s".',
                $entity::class,
            ));
        }

        $this->deletedEntities->attach($entity);
        $this->restoredEntities->detach($entity);
    }

    public function registerRestored(object $entity): void
    {
        $metadata = $this->metadataReader->getClassMetadata($entity::class);
        if ($metadata->immutable) {
            throw new PersistenceException(sprintf(
                'Cannot restore immutable entity "%s".',
                $entity::class,
            ));
        }

        $this->restoredEntities->attach($entity);
        $this->deletedEntities->detach($entity);
    }

    public function registerClean(object $entity): void
    {
        $metadata = $this->metadataReader->getClassMetadata($entity::class);
        $snapshot = $this->takeSnapshot($entity, $metadata);
        $this->entitySnapshots->attach($entity, $snapshot);
    }

    public function computeChangeset(object $entity): array
    {
        if (!$this->entitySnapshots->contains($entity)) {
            return [];
        }

        $metadata = $this->metadataReader->getClassMetadata($entity::class);
        if ($metadata->immutable) {
            return [];
        }

        $snapshot = $this->entitySnapshots[$entity];
        $changeset = [];

        foreach ($metadata->columns as $column) {
            $currentValue = $this->getEntityPropertyValue($entity, $column->propertyName);
            $oldValue = $snapshot[$column->propertyName] ?? null;

            if ($this->hasPropertyValueChanged($oldValue, $currentValue)) {
                $changeset[$column->propertyName] = [
                    'old' => $oldValue,
                    'new' => $currentValue,
                ];
            }
        }

        return $changeset;
    }

    public function commit(): void
    {
        $ownTransaction = !$this->connectionManager->isInTransaction();
        $this->pendingFlushOperations = [];

        try {
            if ($ownTransaction) {
                $this->connectionManager->beginTransaction();
            }

            // 1. Cascade: discover related entities marked with cascade=['persist']
            $this->processCascadePersist();

            // 2. Cascade: discover related entities marked with cascade=['remove']
            $this->processCascadeRemove();

            // 2b. Orphan removal: detect removed items from orphanRemoval collections
            $this->processOrphanRemoval();

            // 3. Snapshot managed entities BEFORE inserts to avoid iterating newly inserted ones
            $managedBeforeInsert = [];
            foreach ($this->entitySnapshots as $entity) {
                $managedBeforeInsert[] = $entity;
            }

            // 4. Execute INSERTs for new entities
            $this->executeInserts();

            // 5. Execute UPDATEs only for entities that were managed BEFORE this commit
            $this->executeUpdates($managedBeforeInsert);

            // 6. Execute DELETEs for removed entities
            $this->executeDeletes();

            // 7. Execute RESTOREs for restored soft-deleted entities
            $this->executeRestores();

            if ($ownTransaction) {
                $this->connectionManager->commit();
            }

            // Clear tracked changes after successful commit
            $operations = $this->pendingFlushOperations;
            $this->pendingFlushOperations = [];
            $this->newEntities = new \SplObjectStorage();
            $this->deletedEntities = new \SplObjectStorage();
            $this->restoredEntities = new \SplObjectStorage();
            $this->insertedEntities = new \SplObjectStorage();

            $this->hookDispatcher?->dispatchFlush(new FlushEvent(
                eventType: FlushEvent::POST_FLUSH,
                operations: $operations,
                connectionName: $this->hookDispatcher->getConnectionName(),
                ownTransaction: $ownTransaction,
            ));
        } catch (PersistenceException $e) {
            $operations = $this->pendingFlushOperations;
            $this->pendingFlushOperations = [];
            if ($ownTransaction) {
                $this->safeRollback();
            }

            $this->dispatchRollbackEvent($operations, $ownTransaction, $e);

            throw $e;
        } catch (\Throwable $e) {
            $operations = $this->pendingFlushOperations;
            $this->pendingFlushOperations = [];
            if ($ownTransaction) {
                $this->safeRollback();
            }

            $this->dispatchRollbackEvent($operations, $ownTransaction, $e);

            throw new PersistenceException(
                'Flush failed: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function clear(): void
    {
        $this->newEntities = new \SplObjectStorage();
        $this->deletedEntities = new \SplObjectStorage();
        $this->restoredEntities = new \SplObjectStorage();
        $this->entitySnapshots = new \SplObjectStorage();
        $this->insertedEntities = new \SplObjectStorage();
        $this->identityMap->clear();
    }

    public function isManaged(object $entity): bool
    {
        return $this->entitySnapshots->contains($entity);
    }

    public function detach(object $entity): void
    {
        $this->entitySnapshots->detach($entity);
        $this->newEntities->detach($entity);
        $this->deletedEntities->detach($entity);
        $this->restoredEntities->detach($entity);
        $this->insertedEntities->detach($entity);
    }

    /**
     * Removes all entities of a specific class from tracking.
     */
    public function clearClass(string $entityClass): void
    {
        $toDetach = [];
        foreach ($this->entitySnapshots as $entity) {
            if ($entity::class === $entityClass) {
                $toDetach[] = $entity;
            }
        }
        foreach ($toDetach as $entity) {
            $this->detach($entity);
        }
    }

    private function hasPropertyValueChanged(mixed $oldValue, mixed $currentValue): bool
    {
        if ($oldValue instanceof \DateTimeInterface && $currentValue instanceof \DateTimeInterface) {
            return $oldValue->getTimestamp() !== $currentValue->getTimestamp()
                || $oldValue->format('u') !== $currentValue->format('u');
        }

        return $currentValue !== $oldValue;
    }

    /**
     * Takes a snapshot of all mapped property values via Reflection.
     *
     * @return array<string, mixed>
     */
    private function takeSnapshot(object $entity, ClassMetadata $metadata): array
    {
        $snapshot = [];

        foreach ($metadata->columns as $column) {
            $value = $this->getEntityPropertyValue($entity, $column->propertyName);
            // Clone mutable DateTime instances so in-place mutations are detected on flush()
            if ($value instanceof \DateTime) {
                $value = clone $value;
            }
            $snapshot[$column->propertyName] = $value;
        }

        // Capture relationship values for orphan removal detection
        foreach ($metadata->relationships as $relationship) {
            if (!$relationship->orphanRemoval) {
                continue;
            }

            $refProp = $this->getReflectionProperty($entity::class, $relationship->propertyName);
            $value = $refProp->getValue($entity);

            // Deep-copy collections/arrays so snapshot is independent of current state
            if ($value instanceof \SybaseORM\Collection\Collection) {
                $snapshot[$relationship->propertyName] = [...$value->toArray()];
            } elseif (is_array($value)) {
                $snapshot[$relationship->propertyName] = [...$value];
            } else {
                $snapshot[$relationship->propertyName] = $value;
            }
        }

        return $snapshot;
    }

    /**
     * Discovers related entities marked with cascade=['persist'] and registers them as new
     * if they are not already tracked.
     */
    private function processCascadePersist(): void
    {
        $toProcess = [];
        foreach ($this->newEntities as $entity) {
            $toProcess[] = $entity;
        }

        $processed = new \SplObjectStorage();

        while (!empty($toProcess)) {
            $entity = array_shift($toProcess);

            if ($processed->contains($entity)) {
                continue;
            }
            $processed->attach($entity);

            $metadata = $this->metadataReader->getClassMetadata($entity::class);

            foreach ($metadata->relationships as $relationship) {
                if (!in_array('persist', $relationship->cascade, true)) {
                    continue;
                }

                $refProp = $this->getReflectionProperty($entity::class, $relationship->propertyName);
                $relatedValue = $refProp->getValue($entity);

                foreach ($this->extractRelatedEntities($relatedValue) as $relatedEntity) {
                    if (!is_object($relatedEntity)) {
                        continue;
                    }

                    if (!$this->newEntities->contains($relatedEntity)
                        && !$this->entitySnapshots->contains($relatedEntity)
                    ) {
                        $this->newEntities->attach($relatedEntity);
                        $toProcess[] = $relatedEntity;
                    }
                }
            }
        }
    }

    /**
     * Discovers related entities marked with cascade=['remove'] and registers them
     * for deletion if they are managed (have a snapshot).
     */
    private function processCascadeRemove(): void
    {
        $toProcess = [];
        foreach ($this->deletedEntities as $entity) {
            $toProcess[] = $entity;
        }

        $processed = new \SplObjectStorage();

        while (!empty($toProcess)) {
            $entity = array_shift($toProcess);

            if ($processed->contains($entity)) {
                continue;
            }
            $processed->attach($entity);

            $metadata = $this->metadataReader->getClassMetadata($entity::class);

            foreach ($metadata->relationships as $relationship) {
                if (!in_array('remove', $relationship->cascade, true)) {
                    continue;
                }

                $refProp = $this->getReflectionProperty($entity::class, $relationship->propertyName);
                $relatedValue = $refProp->getValue($entity);

                foreach ($this->extractRelatedEntities($relatedValue) as $relatedEntity) {
                    if (!is_object($relatedEntity)) {
                        continue;
                    }

                    if (!$this->deletedEntities->contains($relatedEntity)
                        && $this->entitySnapshots->contains($relatedEntity)
                    ) {
                        $this->deletedEntities->attach($relatedEntity);
                        $toProcess[] = $relatedEntity;
                    }
                }
            }
        }
    }

    /**
     * Detects orphaned entities in collections with orphanRemoval=true.
     * Compares current collection state with snapshot to find removed items.
     */
    private function processOrphanRemoval(): void
    {
        foreach ($this->entitySnapshots as $entity) {
            $metadata = $this->metadataReader->getClassMetadata($entity::class);

            foreach ($metadata->relationships as $relationship) {
                if (!$relationship->orphanRemoval) {
                    continue;
                }

                // Only process to-many relationships (collections)
                if ($relationship->type !== 'OneToMany' && $relationship->type !== 'OneToOne') {
                    continue;
                }

                $refProp = $this->getReflectionProperty($entity::class, $relationship->propertyName);
                $currentValue = $refProp->getValue($entity);
                $snapshotValue = $this->entitySnapshots[$entity][$relationship->propertyName] ?? null;

                if ($relationship->type === 'OneToOne') {
                    // OneToOne: if old value was an object and new value is null or different, orphan the old
                    if (is_object($snapshotValue) && $snapshotValue !== $currentValue) {
                        if (!$this->deletedEntities->contains($snapshotValue)) {
                            $this->deletedEntities->attach($snapshotValue);
                        }
                    }
                    continue;
                }

                // OneToMany: compare collections/arrays to find removed items
                $currentItems = $currentValue;
                if ($currentValue instanceof \SybaseORM\Collection\Collection) {
                    $currentItems = $currentValue->toArray();
                }
                $snapshotItems = $snapshotValue;
                if ($snapshotValue instanceof \SybaseORM\Collection\Collection) {
                    $snapshotItems = $snapshotValue->toArray();
                }

                if (!is_array($currentItems) || !is_array($snapshotItems)) {
                    continue;
                }

                // Find items in snapshot that are no longer in current collection
                $currentSet = new \SplObjectStorage();
                foreach ($currentItems as $item) {
                    if (is_object($item)) {
                        $currentSet->attach($item);
                    }
                }

                foreach ($snapshotItems as $oldItem) {
                    if (is_object($oldItem) && !$currentSet->contains($oldItem)) {
                        if (!$this->deletedEntities->contains($oldItem)) {
                            $this->deletedEntities->attach($oldItem);
                        }
                    }
                }
            }
        }
    }

    /**
     * Executes INSERT statements for all new entities.
     * Retrieves @@identity after each INSERT and sets it on the entity.
     */
    private function executeInserts(): void
    {
        // Order new entities respecting foreign key dependencies
        $ordered = $this->orderEntitiesForInsert();

        // Guard: track inserted entities to prevent any possibility of double-insert
        $inserted = new \SplObjectStorage();

        foreach ($ordered as $entity) {
            // Skip if already inserted in this commit cycle
            if ($inserted->contains($entity)) {
                continue;
            }

            // Skip if already managed (was inserted in a previous commit)
            if ($this->entitySnapshots->contains($entity)) {
                $this->newEntities->detach($entity);
                continue;
            }

            $metadata = $this->metadataReader->getClassMetadata($entity::class);
            if ($metadata->immutable) {
                throw new PersistenceException(sprintf(
                    'Cannot persist immutable entity "%s".',
                    $entity::class,
                ));
            }

            // Validate entity data constraints (length, not-null, precision)
            $this->entityValidator?->validate($entity);

            // Validate #[UniqueEntity] constraints before INSERT
            $this->validateUniqueEntity($entity);

            $plan = $this->getInsertPlan($entity::class, $metadata);

            $values = [];
            foreach ($plan['extractors'] as $extractor) {
                $phpValue = $extractor['propertyName'] !== null
                    ? $this->getEntityPropertyValue($entity, $extractor['propertyName'])
                    : ($extractor['constantValue'] ?? null);
                $values[] = $this->typeCaster->toDatabaseValue($phpValue, $extractor['type']);
            }

            $this->connectionManager->executeStatement($plan['sql'], $values);

            // Mark as inserted and remove from newEntities immediately
            $inserted->attach($entity);
            $this->insertedEntities->attach($entity);
            $this->newEntities->detach($entity);

            // Retrieve @@identity and set on entity
            if ($plan['identityColumnName'] !== null && $plan['idColumn'] !== null) {
                $identitySql = $this->dialect->getLastInsertIdSQL();
                $stmt = $this->connectionManager->executeQuery($identitySql);
                $row = $stmt->fetch(\PDO::FETCH_NUM);
                $stmt->closeCursor();

                if ($row !== false && isset($row[0])) {
                    $generatedId = $this->typeCaster->toPhpValue($row[0], $plan['idColumn']->type);
                    $refProp = $this->getReflectionProperty($entity::class, $plan['idColumn']->propertyName);
                    $refProp->setValue($entity, $generatedId);

                    // Register in identity map
                    $this->identityMap->put($entity::class, $generatedId, $entity);

                    // Propagar el ID generado a entidades dependientes (FK)
                    $this->propagateGeneratedId($entity, $generatedId);
                }
            } else {
                // Register entities with natural or composite keys in identity map
                $idColumns = $metadata->getIdColumns();
                if (count($idColumns) === 1) {
                    $refProp = $this->getReflectionProperty($entity::class, $idColumns[0]->propertyName);
                    $idVal = $refProp->getValue($entity);
                    if ($idVal !== null) {
                        $this->identityMap->put($entity::class, $idVal, $entity);
                    }
                } elseif (count($idColumns) > 1) {
                    $compositeId = [];
                    foreach ($idColumns as $idCol) {
                        $refProp = $this->getReflectionProperty($entity::class, $idCol->propertyName);
                        $compositeId[$idCol->propertyName] = $refProp->getValue($entity);
                    }
                    $this->identityMap->put($entity::class, $compositeId, $entity);
                }
            }

            // Take snapshot after insert so entity is now "clean"
            $this->registerClean($entity);

            $entityId = $this->extractEntityId($entity, $metadata);
            $insertChangeset = $this->buildFullStateChangeset($entity, $metadata, isDelete: false);
            $this->recordFlushOperation($entity, 'INSERT', $entityId, $insertChangeset);

            // Dispatch PostPersist hook with full context
            $this->hookDispatcher?->dispatch($entity, 'PostPersist', new LifecycleEventContext(
                changeset: $insertChangeset,
                entityId: $entityId,
                connectionName: $this->hookDispatcher->getConnectionName(),
            ));
        }
    }

    /**
     * Executes UPDATE statements for dirty managed entities (only changed columns).
     *
     * @param object[] $entities Entities to check for updates (pre-computed to avoid
     *                           iterating entitySnapshots which may have been modified
     *                           by executeInserts).
     */
    private function executeUpdates(array $entities): void
    {
        foreach ($entities as $entity) {
            if ($this->newEntities->contains($entity) || $this->deletedEntities->contains($entity)) {
                continue;
            }

            if (!$this->entitySnapshots->contains($entity)) {
                continue;
            }

            $changeset = $this->computeChangeset($entity);
            if (empty($changeset)) {
                continue;
            }

            // Validate entity data constraints for changed fields
            $this->entityValidator?->validate($entity);

            // Validate #[UniqueEntity] if any unique field was modified
            $this->validateUniqueEntity($entity, $changeset);

            $metadata = $this->metadataReader->getClassMetadata($entity::class);
            $idColumns = $metadata->getIdColumns();

            if (empty($idColumns)) {
                continue;
            }

            $updateColumns = [];
            $updateValues = [];
            $updateValueExpressions = [];

            foreach ($changeset as $propertyName => $change) {
                $column = $metadata->getColumn($propertyName);
                if ($column === null || $column->isId) {
                    continue;
                }
                $updateColumns[] = $column->columnName;
                $updateValues[] = $this->typeCaster->toDatabaseValue($change['new'], $column->type);

                // Get SQL-wrapping expression for this column's type
                $expr = $this->typeCaster->getDatabaseValueSQL('?', $column->type);
                $updateValueExpressions[] = $expr === '?' ? null : $expr;
            }

            if (empty($updateColumns)) {
                continue;
            }

            // Dispatch PreUpdate hook antes del SQL
            $this->hookDispatcher?->dispatch($entity, 'PreUpdate');

            [$whereClause, $whereValues] = $this->buildCompositeWhereClause($metadata, $entity);
            $updateValues = array_merge($updateValues, $whereValues);

            $hasWrapping = array_filter($updateValueExpressions, fn($e) => $e !== null);

            $sql = $this->dialect->generateUpdate(
                $metadata->getQualifiedTableName(),
                $updateColumns,
                $whereClause,
                !empty($hasWrapping) ? $updateValueExpressions : null,
            );

            $this->connectionManager->executeStatement($sql, $updateValues);

            $entityId = $this->extractEntityId($entity, $metadata);
            $this->recordFlushOperation($entity, 'UPDATE', $entityId, $changeset);

            // Update snapshot after successful update
            $this->registerClean($entity);

            // Dispatch PostUpdate hook with the pre-update changeset preserved
            $this->hookDispatcher?->dispatch($entity, 'PostUpdate', new LifecycleEventContext(
                changeset: $changeset,
                entityId: $entityId,
                connectionName: $this->hookDispatcher->getConnectionName(),
            ));
        }
    }

    /**
     * Executes DELETE statements for all deleted entities.
     * Supports SoftDelete: if enabled, executes an UPDATE instead of a physical DELETE.
     */
    private function executeDeletes(): void
    {
        foreach ($this->deletedEntities as $entity) {
            $metadata = $this->metadataReader->getClassMetadata($entity::class);
            if ($metadata->immutable) {
                throw new PersistenceException(sprintf(
                    'Cannot remove immutable entity "%s".',
                    $entity::class,
                ));
            }

            $idColumns = $metadata->getIdColumns();

            if (empty($idColumns)) {
                continue;
            }

            // Dispatch PreRemove hook
            $this->hookDispatcher?->dispatch($entity, 'PreRemove');

            [$whereClause, $whereValues] = $this->buildCompositeWhereClause($metadata, $entity);

            if ($metadata->softDeleteColumn !== null) {
                // Perform Soft Delete: UPDATE table SET deleted_at = GETDATE() WHERE ...
                // BUG-02 fix: getQualifiedTableName() already returns the fully qualified
                // name (e.g. mydb..products). Do NOT wrap it with quoteIdentifier(), which
                // would produce invalid SQL like [mydb..products].
                $sql = sprintf(
                    'UPDATE %s SET %s = GETDATE() WHERE %s',
                    $metadata->getQualifiedTableName(),
                    $this->dialect->quoteIdentifier($metadata->softDeleteColumn),
                    $whereClause,
                );
            } else {
                // Perform physical DELETE
                $sql = $this->dialect->generateDelete($metadata->getQualifiedTableName(), $whereClause);
            }

            $deleteChangeset = $this->buildFullStateChangeset($entity, $metadata, isDelete: true);
            $entityId = $this->extractEntityId($entity, $metadata);

            $this->connectionManager->executeStatement($sql, $whereValues);

            // Remove from identity map
            if (count($idColumns) === 1) {
                $refIdProp = $this->getReflectionProperty($entity::class, $idColumns[0]->propertyName);
                $idValue = $refIdProp->getValue($entity);
                $this->identityMap->remove($entity::class, $idValue);
            } else {
                $compositeId = [];
                foreach ($idColumns as $idCol) {
                    $refProp = $this->getReflectionProperty($entity::class, $idCol->propertyName);
                    $compositeId[$idCol->propertyName] = $refProp->getValue($entity);
                }
                $this->identityMap->remove($entity::class, $compositeId);
            }

            // Remove snapshot
            if ($this->entitySnapshots->contains($entity)) {
                $this->entitySnapshots->detach($entity);
            }

            $this->recordFlushOperation($entity, 'DELETE', $entityId, $deleteChangeset);

            // Dispatch PostRemove hook with deleted row state
            $this->hookDispatcher?->dispatch($entity, 'PostRemove', new LifecycleEventContext(
                changeset: $deleteChangeset,
                entityId: $entityId,
                connectionName: $this->hookDispatcher->getConnectionName(),
            ));
        }
    }

    /**
     * Builds a composite WHERE clause for UPDATE/DELETE operations using all primary key columns.
     *
     * For single-key entities, produces a single `column = ?` condition.
     * For composite-key entities, produces `col1 = ? AND col2 = ? AND ...`.
     *
     * @return array{0: string, 1: list<mixed>} [$whereString, $values]
     */
    private function buildCompositeWhereClause(ClassMetadata $metadata, object $entity): array
    {
        $idColumns = $metadata->getIdColumns();
        $conditions = [];
        $values = [];

        foreach ($idColumns as $idCol) {
            $refProp = $this->getReflectionProperty($entity::class, $idCol->propertyName);
            $idValue = $refProp->getValue($entity);
            $conditions[] = $this->dialect->quoteIdentifier($idCol->columnName) . ' = ?';
            $values[] = $this->typeCaster->toDatabaseValue($idValue, $idCol->type);
        }

        return [implode(' AND ', $conditions), $values];
    }

    /**
     * Orders new entities for INSERT respecting foreign key dependencies.
     * Entities that are depended upon (targets of ManyToOne/OneToOne with joinColumn)
     * are inserted first.
     *
     * @return object[]
     */
    private function orderEntitiesForInsert(): array
    {
        $entities = [];
        foreach ($this->newEntities as $entity) {
            $entities[] = $entity;
        }

        if (count($entities) <= 1) {
            return $entities;
        }

        // Build a dependency graph: entity -> depends on [other entities]
        $dependsOn = new \SplObjectStorage();

        foreach ($entities as $entity) {
            $deps = [];
            $metadata = $this->metadataReader->getClassMetadata($entity::class);

            foreach ($metadata->relationships as $relationship) {
                // ManyToOne and owning OneToOne have a joinColumn = FK dependency
                if (!empty($relationship->joinColumns)) {
                    $refProp = $this->getReflectionProperty($entity::class, $relationship->propertyName);
                    $related = $refProp->getValue($entity);

                    if ($related !== null && is_object($related) && $this->newEntities->contains($related)) {
                        $deps[] = $related;
                    }
                }
            }

            $dependsOn->attach($entity, $deps);
        }

        // Topological sort con detección de ciclos
        $sorted = [];
        $visited = new \SplObjectStorage();
        $inStack = new \SplObjectStorage();

        $visit = function (object $entity) use (&$visit, &$sorted, $visited, $inStack, $dependsOn): void {
            if ($visited->contains($entity)) {
                return;
            }

            // Detectar dependencia circular
            if ($inStack->contains($entity)) {
                throw new PersistenceException(sprintf(
                    'Dependencia circular detectada al ordenar entidades para INSERT. Clase: %s',
                    $entity::class,
                ));
            }

            $inStack->attach($entity);

            if ($dependsOn->contains($entity)) {
                foreach ($dependsOn[$entity] as $dep) {
                    $visit($dep);
                }
            }

            $inStack->detach($entity);
            $visited->attach($entity);
            $sorted[] = $entity;
        };

        foreach ($entities as $entity) {
            $visit($entity);
        }

        return $sorted;
    }

    /**
     * Propaga el ID generado de una entidad padre a las entidades dependientes
     * que tienen una FK (joinColumn) apuntando a ella.
     *
     * Ejemplo: si Customer obtiene id=42, y Order tiene customer_id como FK,
     * este método busca todas las entidades nuevas que referencian a Customer
     * y les asigna customer_id=42 via Reflection.
     */
    private function propagateGeneratedId(object $parentEntity, mixed $generatedId): void
    {
        $parentMetadata = $this->metadataReader->getClassMetadata($parentEntity::class);
        $parentIdColumns = $parentMetadata->getIdColumns();

        foreach ($this->newEntities as $dependentEntity) {
            if ($dependentEntity === $parentEntity) {
                continue;
            }

            $depMetadata = $this->metadataReader->getClassMetadata($dependentEntity::class);

            foreach ($depMetadata->relationships as $rel) {
                // Only relationships with joinColumns (ManyToOne, OneToOne owning side)
                if (empty($rel->joinColumns)) {
                    continue;
                }

                // Verify the relationship points to the parent's class
                if ($rel->targetEntity !== $parentEntity::class) {
                    continue;
                }

                // Verify the relationship property holds the parent instance
                $relProp = $this->getReflectionProperty($dependentEntity::class, $rel->propertyName);
                $relatedValue = $relProp->getValue($dependentEntity);

                if ($relatedValue !== $parentEntity) {
                    continue;
                }

                // Propagate FK values from parent's ID columns to dependent's join columns
                if (count($rel->joinColumns) === 1) {
                    // Single FK: assign the generated ID directly
                    $jcName = array_key_first($rel->joinColumns);
                    $fkColumn = $depMetadata->getColumn($jcName);
                    if ($fkColumn !== null) {
                        $fkProp = $this->getReflectionProperty($dependentEntity::class, $fkColumn->propertyName);
                        $fkProp->setValue($dependentEntity, $generatedId);
                    }
                } else {
                    // Composite FK: map each joinColumn to the corresponding parent ID column value
                    foreach ($rel->joinColumns as $fkColName => $referencedColName) {
                        $fkColumn = $depMetadata->getColumn($fkColName);
                        if ($fkColumn === null) {
                            continue;
                        }

                        // Find the parent ID column that matches the referenced column name
                        $parentValue = null;
                        foreach ($parentIdColumns as $parentIdCol) {
                            if ($parentIdCol->columnName === $referencedColName || $parentIdCol->propertyName === $referencedColName) {
                                $parentProp = $this->getReflectionProperty($parentEntity::class, $parentIdCol->propertyName);
                                $parentValue = $parentProp->getValue($parentEntity);
                                break;
                            }
                        }

                        if ($parentValue !== null) {
                            $fkProp = $this->getReflectionProperty($dependentEntity::class, $fkColumn->propertyName);
                            $fkProp->setValue($dependentEntity, $parentValue);
                        }
                    }
                }
            }
        }
    }

    /**
     * Validates #[UniqueEntity] constraints by querying the database.
     *
     * For INSERTs: checks all unique constraints.
     * For UPDATEs: only checks constraints whose fields were modified.
     *
     * @param object $entity The entity to validate
     * @param array<string, array{old: mixed, new: mixed}>|null $changeset If provided (update), only validates affected constraints
     * @throws \SybaseORM\Exception\UniqueConstraintViolationException If a duplicate is found
     */
    private function validateUniqueEntity(object $entity, ?array $changeset = null): void
    {
        $reflection = new \ReflectionClass($entity);
        $attrs = $reflection->getAttributes(\SybaseORM\Attribute\UniqueEntity::class);

        if (empty($attrs)) {
            return;
        }

        $metadata = $this->metadataReader->getClassMetadata($entity::class);

        foreach ($attrs as $attr) {
            $uniqueAttr = $attr->newInstance();
            $fields = $uniqueAttr->fields;

            // For updates: skip if none of the unique fields were modified
            if ($changeset !== null) {
                $hasChangedField = false;
                foreach ($fields as $field) {
                    if (isset($changeset[$field])) {
                        $hasChangedField = true;
                        break;
                    }
                }
                if (!$hasChangedField) {
                    continue;
                }
            }

            // Build WHERE clause to check for existing record with same values
            $conditions = [];
            $values = [];

            foreach ($fields as $field) {
                $column = $metadata->getColumn($field);
                if ($column === null) {
                    continue;
                }

                $refProp = $this->getReflectionProperty($entity::class, $field);
                $fieldValue = $refProp->getValue($entity);

                if ($fieldValue === null) {
                    // NULL values don't violate uniqueness in most SQL databases
                    continue 2; // skip this constraint entirely
                }

                $conditions[] = $this->dialect->quoteIdentifier($column->columnName) . ' = ?';
                $values[] = $this->typeCaster->toDatabaseValue($fieldValue, $column->type);
            }

            if (empty($conditions)) {
                continue;
            }

            // Exclude the current entity itself (for updates)
            $idColumns = $metadata->getIdColumns();
            if (count($idColumns) === 1) {
                $idCol = $idColumns[0];
                // RISK-03: Use the original snapshot ID, because the PK might have been changed
                // in the current entity. If we exclude the new PK, we won't exclude the original row.
                $originalId = $this->entitySnapshots[$entity][$idCol->propertyName] ?? null;

                if ($originalId === null) {
                    $idProp = $this->getReflectionProperty($entity::class, $idCol->propertyName);
                    $originalId = $idProp->getValue($entity);
                }

                if ($originalId !== null) {
                    $conditions[] = $this->dialect->quoteIdentifier($idCol->columnName) . ' != ?';
                    $values[] = $this->typeCaster->toDatabaseValue($originalId, $idCol->type);
                }
            } elseif (count($idColumns) > 1) {
                $excludeConditions = [];
                $excludeValues = [];
                foreach ($idColumns as $idCol) {
                    $originalId = $this->entitySnapshots[$entity][$idCol->propertyName] ?? null;

                    if ($originalId === null) {
                        $idProp = $this->getReflectionProperty($entity::class, $idCol->propertyName);
                        $originalId = $idProp->getValue($entity);
                    }

                    if ($originalId !== null) {
                        $excludeConditions[] = $this->dialect->quoteIdentifier($idCol->columnName) . ' = ?';
                        $excludeValues[] = $this->typeCaster->toDatabaseValue($originalId, $idCol->type);
                    }
                }

                if (count($excludeConditions) === count($idColumns)) {
                    $conditions[] = 'NOT (' . implode(' AND ', $excludeConditions) . ')';
                    $values = array_merge($values, $excludeValues);
                }
            }

            $sql = $this->dialect->generateSelect(
                ['COUNT(*)'],
                $metadata->getQualifiedTableName(),
            );
            $sql .= ' WHERE ' . implode(' AND ', $conditions);

            $stmt = $this->connectionManager->executeQuery($sql, $values);
            $row = $stmt->fetch(\PDO::FETCH_NUM);
            $stmt->closeCursor();

            $count = (int) ($row[0] ?? 0);

            if ($count > 0) {
                throw new \SybaseORM\Exception\UniqueConstraintViolationException(
                    $entity::class,
                    $fields,
                    $uniqueAttr->message,
                );
            }
        }
    }

    /**
     * Safely attempts rollback, suppressing any secondary exceptions.
     */
    private function safeRollback(): void
    {
        try {
            $this->connectionManager->rollback();
        } catch (\Throwable) {
            // Suppress rollback errors — the original exception is more important
        }
    }

    /**
     * Executes RESTORE statements for entities that were soft-deleted.
     */
    private function executeRestores(): void
    {
        foreach ($this->restoredEntities as $entity) {
            $metadata = $this->metadataReader->getClassMetadata($entity::class);
            if ($metadata->softDeleteColumn === null) {
                // Cannot restore an entity without soft-delete capabilities
                continue;
            }

            [$whereClause, $whereValues] = $this->buildCompositeWhereClause($metadata, $entity);

            $sql = sprintf(
                'UPDATE %s SET %s = NULL WHERE %s',
                $metadata->getQualifiedTableName(),
                $this->dialect->quoteIdentifier($metadata->softDeleteColumn),
                $whereClause,
            );

            $this->connectionManager->executeStatement($sql, $whereValues);

            $entityId = $this->extractEntityId($entity, $metadata);
            $this->recordFlushOperation($entity, 'RESTORE', $entityId, []);
            $this->hookDispatcher?->dispatch($entity, 'PostRestore', new LifecycleEventContext(
                changeset: [],
                entityId: $entityId,
                connectionName: $this->hookDispatcher->getConnectionName(),
            ));
        }
    }

    /**
     * @param array<int, array{
     *     entity: object,
     *     entityClass: class-string,
     *     operation: string,
     *     entityId: mixed,
     *     changeset: array<string, array{old: mixed, new: mixed}>
     * }> $operations
     */
    private function dispatchRollbackEvent(array $operations, bool $ownTransaction, \Throwable $exception): void
    {
        if ($this->hookDispatcher === null) {
            return;
        }

        try {
            $this->hookDispatcher->dispatchFlush(new FlushEvent(
                eventType: FlushEvent::ON_ROLLBACK,
                operations: $operations,
                connectionName: $this->hookDispatcher->getConnectionName(),
                ownTransaction: $ownTransaction,
                exception: $exception,
            ));
        } catch (\Throwable) {
            // Preserve the original flush exception
        }
    }

    /**
     * @param array<string, array{old: mixed, new: mixed}> $changeset
     */
    private function recordFlushOperation(object $entity, string $operation, mixed $entityId, array $changeset): void
    {
        $this->pendingFlushOperations[] = [
            'entity' => $entity,
            'entityClass' => $entity::class,
            'operation' => $operation,
            'entityId' => $entityId,
            'changeset' => $changeset,
        ];
    }

    private function extractEntityId(object $entity, ClassMetadata $metadata): mixed
    {
        $idColumns = $metadata->getIdColumns();
        if (empty($idColumns)) {
            return null;
        }

        if (count($idColumns) === 1) {
            return $this->getEntityPropertyValue($entity, $idColumns[0]->propertyName);
        }

        $compositeId = [];
        foreach ($idColumns as $idCol) {
            $compositeId[$idCol->propertyName] = $this->getEntityPropertyValue($entity, $idCol->propertyName);
        }

        return $compositeId;
    }

    /**
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function buildFullStateChangeset(object $entity, ClassMetadata $metadata, bool $isDelete): array
    {
        $snapshot = ($isDelete && $this->entitySnapshots->contains($entity))
            ? $this->entitySnapshots[$entity]
            : null;

        $changeset = [];
        foreach ($metadata->columns as $column) {
            $value = $snapshot !== null
                ? ($snapshot[$column->propertyName] ?? null)
                : $this->getEntityPropertyValue($entity, $column->propertyName);

            $changeset[$column->propertyName] = $isDelete
                ? ['old' => $value, 'new' => null]
                : ['old' => null, 'new' => $value];
        }

        return $changeset;
    }

    /**
     * Finds related entities for cascading operations.
     * Extracts entities from a relationship value (handles arrays, PersistentCollection, single objects).
     *
     * @return object[]
     */
    private function extractRelatedEntities(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if ($value instanceof \SybaseORM\Collection\Collection) {
            return $value->toArray();
        }

        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            return [$value];
        }

        return [];
    }

    /**
     * Obtiene un ReflectionProperty cacheado para evitar recrearlo en cada operación.
     *
     * @param class-string $className    Nombre completo de la clase
     * @param string       $propertyName Nombre de la propiedad
     */
    private function getReflectionProperty(string $className, string $propertyName): \ReflectionProperty
    {
        if (!isset($this->reflectionCache[$className][$propertyName])) {
            // Evict oldest class entry if cache is full
            if (count($this->reflectionCache) >= self::REFLECTION_CACHE_MAX && !isset($this->reflectionCache[$className])) {
                $oldestKey = array_key_first($this->reflectionCache);
                if ($oldestKey !== null) {
                    unset($this->reflectionCache[$oldestKey]);
                }
            }

            $prop = new \ReflectionProperty($className, $propertyName);
            $this->reflectionCache[$className][$propertyName] = $prop;
        }

        return $this->reflectionCache[$className][$propertyName];
    }

    /**
     * Reads a property value from an entity, supporting dot notation for embedded objects.
     * For "address.street", reads $entity->address then ->street.
     */
    private function getEntityPropertyValue(object $entity, string $propertyName): mixed
    {
        if (!str_contains($propertyName, '.')) {
            $refProp = $this->reflectionCache[$entity::class][$propertyName]
                ?? $this->getReflectionProperty($entity::class, $propertyName);

            return $refProp->getValue($entity);
        }

        // Dot notation: embedded property
        [$embeddedProp, $innerProp] = explode('.', $propertyName, 2);
        $refProp = $this->reflectionCache[$entity::class][$embeddedProp]
            ?? $this->getReflectionProperty($entity::class, $embeddedProp);
        $embeddedObject = $refProp->getValue($entity);

        if ($embeddedObject === null) {
            return null;
        }

        $innerRefProp = $this->reflectionCache[$embeddedObject::class][$innerProp]
            ?? $this->getReflectionProperty($embeddedObject::class, $innerProp);

        return $innerRefProp->getValue($embeddedObject);
    }

    /**
     * Pre-compiles and caches an INSERT plan for an entity class.
     *
     * @param class-string $className
     * @return array<string, mixed>
     */
    private function getInsertPlan(string $className, ClassMetadata $metadata): array
    {
        if (isset($this->insertPlanCache[$className])) {
            return $this->insertPlanCache[$className];
        }

        if (count($this->insertPlanCache) >= self::INSERT_PLAN_CACHE_MAX) {
            $oldestKey = array_key_first($this->insertPlanCache);
            if ($oldestKey !== null) {
                unset($this->insertPlanCache[$oldestKey]);
            }
        }

        $idColumn = $metadata->getIdColumn();
        $identityColumnName = null;
        $columns = [];
        $placeholders = [];
        $valueExpressions = [];

        foreach ($metadata->columns as $column) {
            // Determine if this is an identity column to omit
            if ($column->isId && $column->generatedValue !== null) {
                $identityColumnName = $column->columnName;
            }

            $columns[] = $column->columnName;
            $placeholders[] = '?';
            $valueExpressions[] = $this->typeCaster->getDatabaseValueSQL('?', $column->type);
        }

        // TPH inheritance: automatically inject discriminator column if not already mapped
        $discriminatorValue = null;
        $injectDiscriminator = false;
        if ($metadata->inheritanceType === 'TPH' && $metadata->discriminatorColumn !== null) {
            $discriminatorValue = $this->resolveDiscriminatorValue($className, $metadata);
            if ($discriminatorValue !== null && !in_array($metadata->discriminatorColumn, $columns, true)) {
                $columns[] = $metadata->discriminatorColumn;
                $placeholders[] = '?';
                $valueExpressions[] = $this->typeCaster->getDatabaseValueSQL('?', 'string');
                $injectDiscriminator = true;
            }
        }

        // Normalize value expressions: if expression equals '?', set to null (no wrapping needed)
        $normalizedExpressions = array_map(
            fn(string $expr) => $expr === '?' ? null : $expr,
            $valueExpressions,
        );
        $hasWrapping = array_filter($normalizedExpressions, fn($e) => $e !== null);

        $sql = $this->dialect->generateInsert(
            $metadata->getQualifiedTableName(),
            $columns,
            $placeholders,
            $identityColumnName,
            !empty($hasWrapping) ? $normalizedExpressions : null,
        );

        $extractors = [];
        foreach ($metadata->columns as $column) {
            if ($column->columnName !== $identityColumnName) {
                $extractors[] = [
                    'propertyName' => $column->propertyName,
                    'type' => $column->type,
                ];
            }
        }

        if ($injectDiscriminator && $discriminatorValue !== null) {
            $extractors[] = [
                'propertyName' => null,
                'constantValue' => $discriminatorValue,
                'type' => 'string',
            ];
        }

        return $this->insertPlanCache[$className] = [
            'sql' => $sql,
            'extractors' => $extractors,
            'identityColumnName' => $identityColumnName,
            'idColumn' => $idColumn,
        ];
    }

    /**
     * Resolves the discriminator value for a class in a TPH hierarchy.
     */
    private function resolveDiscriminatorValue(string $className, ClassMetadata $metadata): ?string
    {
        if ($this->inheritanceHandler !== null) {
            $rootMetadata = $metadata->rootEntityClass !== null && $metadata->rootEntityClass !== $metadata->entityClass
                ? $this->metadataReader->getClassMetadata($metadata->rootEntityClass)
                : $metadata;

            return $this->inheritanceHandler->getTPHDiscriminatorValue($className, $rootMetadata);
        }

        foreach ($metadata->discriminatorMap as $val => $class) {
            if ($class === $className) {
                return (string) $val;
            }
        }

        return null;
    }
}
