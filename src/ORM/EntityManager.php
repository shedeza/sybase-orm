<?php

declare(strict_types=1);

namespace SybaseORM\ORM;

use Psr\Log\LoggerInterface;
use SybaseORM\Cache\CacheManagerInterface;
use SybaseORM\Connection\ConnectionManagerInterface;
use SybaseORM\Dialect\DialectInterface;
use SybaseORM\Exception\OqlParseException;
use SybaseORM\Exception\PersistenceException;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hydrator\HydratorInterface;
use SybaseORM\Metadata\MetadataReaderInterface;
use SybaseORM\Query\OqlParser;
use SybaseORM\Query\OqlToSqlTranslator;
use SybaseORM\Query\QueryBuilder;
use SybaseORM\Query\QueryBuilderInterface;
use SybaseORM\Type\TypeCasterInterface;

/**
 * Central orchestrator of the ORM. Coordinates UnitOfWork, IdentityMap,
 * MetadataReader, Hydrator, HookDispatcher, CacheManager and ConnectionManager
 * to implement the full entity lifecycle.
 */
final class EntityManager implements EntityManagerInterface
{
    /** @var array<string, EntityRepository> */
    private array $repositories = [];

    /** @var string[] Entity FQCN list for OQL translator */
    private array $entityClasses = [];

    /** @var array<string, string> Pre-computed shortName → FQCN map */
    private array $entityShortNameMap = [];

    /** @var OqlParser Instancia reutilizable del parser OQL */
    private OqlParser $oqlParser;

    /** @var OqlToSqlTranslator|null Instancia reutilizable del traductor OQL→SQL */
    private ?OqlToSqlTranslator $oqlTranslator = null;

    /** @var array<string, string> Registered custom OQL functions: name → SQL template */
    private array $customOqlFunctions = [];

    /** @var bool Whether entity classes have been auto-discovered */
    private bool $entitiesDiscovered = false;

    /** @var string[] Directories to scan for entity classes */
    private array $entityDirectories = [];

    /** @var array<string, array{sql: string, parameters: list<string>}> Cache de traducciones OQL→SQL */
    private array $queryCache = [];

    /** Maximum number of cached OQL→SQL translations (LRU eviction) */
    private const QUERY_CACHE_MAX_SIZE = 512;

    /** @var array<string, \ReflectionClass<object>> Cached ReflectionClass instances */
    private array $reflectionClassCache = [];

    /** Maximum number of cached ReflectionClass instances */
    private const REFLECTION_CACHE_MAX_SIZE = 256;

    public function __construct(
        private readonly ConnectionManagerInterface $connectionManager,
        private readonly MetadataReaderInterface $metadataReader,
        private readonly DialectInterface $dialect,
        private readonly TypeCasterInterface $typeCaster,
        private readonly HydratorInterface $hydrator,
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly IdentityMapInterface $identityMap,
        private readonly HookDispatcher $hookDispatcher,
        private readonly CacheManagerInterface $cacheManager,
        private readonly ?LoggerInterface $logger = null,
        private ?string $connectionName = null,
    ) {
        $this->oqlParser = new OqlParser();

        // Configure lazy-loading and charset conversion for Hydrator
        if ($this->hydrator instanceof \SybaseORM\Hydrator\Hydrator) {
            $this->hydrator->setCollectionLoader($this->loadRelatedCollection(...));
            $this->hydrator->setConnectionManager($this->connectionManager);
            $this->hydrator->setEntityManager($this);
        }

        if ($this->connectionName !== null) {
            $this->hookDispatcher->setConnectionName($this->connectionName);
        }

        if ($this->connectionManager instanceof \SybaseORM\Connection\ConnectionManager) {
            $this->connectionManager->setHookDispatcher($this->hookDispatcher);
        }
    }

    /**
     * Loads related entities for a to-many relationship (used as PersistentCollection initializer).
     *
     * @return object[]
     */
    private function loadRelatedCollection(string $ownerClass, string $propertyName, object $owner): array
    {
        $metadata = $this->metadataReader->getClassMetadata($ownerClass);
        $relationship = $metadata->getRelationship($propertyName);

        if ($relationship === null) {
            return [];
        }

        $targetEntity = $relationship->targetEntity;
        $targetMeta = $this->metadataReader->getClassMetadata($targetEntity);

        // 1. Relaciones mapeadas por Inversa (OneToMany, OneToOne)
        if ($relationship->mappedBy !== null) {
            // Inverse side: the target entity has a ManyToOne with joinColumn pointing to us
            $targetRelMeta = $targetMeta->getRelationship($relationship->mappedBy);

            // Si el JoinColumns está ausente, puede ser virtual, pero en la práctica MetadataReader
            // lo retorna como array.
            if ($targetRelMeta === null) {
                return [];
            }

            $joinColumns = $targetRelMeta->joinColumns;
            if (empty($joinColumns)) {
                // Respaldo de convención en caso de carecer de configuración:
                $joinColumns = [$relationship->mappedBy . '_id' => 'id'];
            }

            $whereParts = [];
            $queryParams = [];
            $ownerReflection = $this->getReflectionClass($ownerClass);

            foreach ($joinColumns as $fkColName => $ownerRefColName) {
                $targetCol = $targetMeta->getColumnByName($fkColName);
                $fkProp = $targetCol !== null ? $targetCol->propertyName : $fkColName;

                $ownerCol = $metadata->getColumnByName($ownerRefColName);
                $ownerProp = $ownerCol !== null ? $ownerCol->propertyName : $ownerRefColName;

                // En caso límite donde la propiedad no exista, tomamos la de default
                if (!$ownerReflection->hasProperty($ownerProp)) {
                    $ownerProp = $ownerRefColName; // Fallback
                }

                $val = $ownerReflection->getProperty($ownerProp)->getValue($owner);
                if ($val === null) {
                    return []; // Si falta un componente de la PK, es inválido
                }

                $paramName = 'p_' . spl_object_id($owner) . '_' . count($whereParts);
                $whereParts[] = "t.{$fkProp} = :{$paramName}";
                $queryParams[$paramName] = $val;
            }

            // BUG-01 fix: use FQCN ($targetEntity) instead of short name to avoid
            // name collision when two entities share the same class name in different namespaces.
            $oql = sprintf(
                'SELECT t FROM %s t WHERE %s',
                $targetEntity,
                implode(' AND ', $whereParts)
            );

            return $this->query($oql, $queryParams);
        }

        // 2. ManyToMany directo usando tabla pivote y convención
        if ($relationship->type === 'ManyToMany' && $relationship->joinTable !== null) {
            $ownerIdColumns = $metadata->getIdColumns();
            $targetIdColumns = $targetMeta->getIdColumns();

            if (empty($ownerIdColumns) || empty($targetIdColumns)) {
                return [];
            }

            $joinTable = $this->dialect->quoteIdentifier($relationship->joinTable);
            $targetTable = $this->dialect->quoteIdentifier($targetMeta->tableName);

            $ownerReflection = $this->getReflectionClass($ownerClass);

            $joinConditions = [];
            $whereConditions = [];
            $dbParams = [];

            // Unir Target con tabla Pivote. Inferimos que en el pivote las columnas se llaman igual que en Target.
            foreach ($targetIdColumns as $targetIdCol) {
                $targetColName = $this->dialect->quoteIdentifier($targetIdCol->columnName);
                $joinConditions[] = "t.{$targetColName} = j.{$targetColName}";
            }

            // Unir Owner con tabla Pivote. Inferimos que en el pivote las columnas se llaman igual que en Owner.
            foreach ($ownerIdColumns as $ownerIdCol) {
                $ownerColName = $this->dialect->quoteIdentifier($ownerIdCol->columnName);
                $whereConditions[] = "j.{$ownerColName} = ?";
                $val = $ownerReflection->getProperty($ownerIdCol->propertyName)->getValue($owner);
                if ($val === null) {
                    return [];
                }
                $dbParams[] = $this->typeCaster->toDatabaseValue($val, $ownerIdCol->type);
            }

            $sql = sprintf(
                'SELECT t.* FROM %s t INNER JOIN %s j ON %s WHERE %s',
                $targetTable,
                $joinTable,
                implode(' AND ', $joinConditions),
                implode(' AND ', $whereConditions)
            );

            $stmt = $this->connectionManager->executeQuery($sql, $dbParams);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $this->hydrator->hydrateAll($rows, $targetEntity);
        }

        return [];
    }

    /**
     * Registers known entity classes for OQL resolution.
     * Pre-computes the shortName → FQCN map to avoid Reflection on each query.
     *
     * When two entity classes share the same short name (e.g. App\Entity\Main\Producto
     * and App\Entity\Historico\Producto), only the last one wins in the shortName map.
     * This is logged as a warning. OQL queries generated internally by the ORM always
     * use the FQCN directly, so repositories are unaffected. However, hand-written OQL
     * using short names will resolve to the last registered class for that short name.
     *
     * @param string[] $entityClasses
     */
    public function setEntityClasses(array $entityClasses): void
    {
        $this->entityClasses = $entityClasses;
        $this->entityShortNameMap = [];
        $this->oqlTranslator = null;
        $this->entitiesDiscovered = true;

        foreach ($entityClasses as $fqcn) {
            $shortName = $this->getReflectionClass($fqcn)->getShortName();

            // BUG-04: Detect short name collision and warn. ORM-internal OQL uses FQCN
            // directly (BUG-01 fix), so repositories are safe. Hand-written OQL with
            // short names will resolve to the last registered FQCN for that short name.
            if (isset($this->entityShortNameMap[$shortName])) {
                $this->logger?->warning(sprintf(
                    'SybaseORM: Short name collision detected for "%s": "%s" will be shadowed by "%s". '
                    . 'Use fully qualified class names (FQCN) in hand-written OQL queries to avoid ambiguity.',
                    $shortName,
                    $this->entityShortNameMap[$shortName],
                    $fqcn,
                ));
            }

            $this->entityShortNameMap[$shortName] = $fqcn;
        }
    }

    /**
     * Sets directories to scan for entity classes.
     * Entity discovery happens lazily on first OQL query.
     *
     * @param string[] $directories
     */
    public function setEntityDirectories(array $directories): void
    {
        $this->entityDirectories = $directories;
        $this->entitiesDiscovered = false;
    }

    /**
     * Discovers entity classes from configured directories if not already done.
     */
    private function ensureEntitiesDiscovered(): void
    {
        if ($this->entitiesDiscovered) {
            return;
        }

        $this->entitiesDiscovered = true;

        if (empty($this->entityDirectories)) {
            return;
        }

        $discovery = new \SybaseORM\Metadata\EntityDiscovery($this->metadataReader);
        $discovered = $discovery->discoverEntityClasses($this->entityDirectories);

        if (!empty($discovered)) {
            if ($this->connectionName !== null) {
                $discovered = array_values(array_filter(
                    $discovered,
                    fn(string $fqcn): bool => $this->metadataReader->getClassMetadata($fqcn)->connection === $this->connectionName,
                ));
            }

            if (!empty($discovered)) {
                $merged = array_unique(array_merge($this->entityClasses, $discovered));
                $this->setEntityClasses($merged);
            }
        }
    }

    /**
     * Sets the logical connection name this EntityManager is bound to.
     * When set, entity discovery filters entities by #[Entity(connection: ...)]
     * and operations reject entities bound to a different connection.
     */
    public function setConnectionName(?string $connectionName): void
    {
        $this->connectionName = $connectionName;
        $this->hookDispatcher->setConnectionName($connectionName);
    }

    /**
     * Returns the logical connection name this EntityManager is bound to, or null if unscoped.
     */
    public function getConnectionName(): ?string
    {
        return $this->connectionName;
    }

    /**
     * Verifies that the entity class is allowed on this EntityManager's connection.
     *
     * @param class-string $entityClass
     *
     * @throws PersistenceException When this EntityManager is connection-scoped and the entity belongs to another connection.
     */
    private function assertEntityConnection(string $entityClass): \SybaseORM\Metadata\ClassMetadata
    {
        $metadata = $this->metadataReader->getClassMetadata($entityClass);

        if ($this->connectionName !== null && $metadata->connection !== $this->connectionName) {
            throw new PersistenceException(sprintf(
                'Entity "%s" is bound to connection "%s", cannot be used with EntityManager for connection "%s".',
                $entityClass,
                $metadata->connection,
                $this->connectionName,
            ));
        }

        return $metadata;
    }

    public function persist(object $entity): void
    {
        $metadata = $this->assertEntityConnection($entity::class);
        if ($metadata->immutable) {
            throw new PersistenceException(sprintf(
                'Cannot persist immutable entity "%s".',
                $entity::class,
            ));
        }

        $this->hookDispatcher->dispatch($entity, 'PrePersist');
        $this->unitOfWork->registerNew($entity);
    }

    public function remove(object $entity): void
    {
        $metadata = $this->assertEntityConnection($entity::class);
        if ($metadata->immutable) {
            throw new PersistenceException(sprintf(
                'Cannot remove immutable entity "%s".',
                $entity::class,
            ));
        }

        $this->hookDispatcher->dispatch($entity, 'PreRemove');
        $this->unitOfWork->registerDeleted($entity);
    }

    public function restore(object $entity): void
    {
        $metadata = $this->assertEntityConnection($entity::class);
        if ($metadata->immutable) {
            throw new PersistenceException(sprintf(
                'Cannot restore immutable entity "%s".',
                $entity::class,
            ));
        }

        // Add a pre-restore hook dispatch if it was defined, but we can reuse PrePersist
        // or just let the user know they can use hooks. We will just dispatch PrePersist for now
        // if they want to hook into restore, but ideally a PreRestore hook would be better.
        // For now, let's keep it simple.
        $this->unitOfWork->registerRestored($entity);
    }

    public function flush(): void
    {
        $this->unitOfWork->commit();
    }

    public function find(string $entityClass, mixed $id): ?object
    {
        $metadata = $this->assertEntityConnection($entityClass);

        // 1. Check IdentityMap (first-level cache)
        $entity = $this->identityMap->get($entityClass, $id);
        if ($entity !== null) {
            return $entity;
        }

        // 2. Check CacheManager (may include second-level)
        $entity = $this->cacheManager->get($entityClass, $id);
        if ($entity !== null) {
            $this->unitOfWork->registerClean($entity);

            return $entity;
        }

        // 3. Build query
        if (is_array($id)) {
            // Composite key: validate keys match declared idFields
            $idColumns = $metadata->getIdColumns();
            $declaredFields = array_map(fn($c) => $c->propertyName, $idColumns);
            $providedFields = array_keys($id);
            sort($declaredFields);
            sort($providedFields);
            if ($declaredFields !== $providedFields) {
                throw new PersistenceException(
                    sprintf(
                        'Key mismatch for entity "%s": expected [%s], got [%s].',
                        $entityClass,
                        implode(', ', $declaredFields),
                        implode(', ', $providedFields),
                    ),
                );
            }

            // Build multi-column WHERE
            $conditions = [];
            $dbValues = [];
            foreach ($idColumns as $idCol) {
                $conditions[] = $this->dialect->quoteIdentifier($idCol->columnName) . ' = ?';
                $dbValues[] = $this->typeCaster->toDatabaseValue($id[$idCol->propertyName], $idCol->type);
            }
            $whereClause = implode(' AND ', $conditions);
        } else {
            // Single key: existing behavior
            $idColumn = $metadata->getIdColumn();
            if ($idColumn === null) {
                return null;
            }
            $whereClause = $this->dialect->quoteIdentifier($idColumn->columnName) . ' = ?';
            $dbValues = [$this->typeCaster->toDatabaseValue($id, $idColumn->type)];
        }

        $sql = $this->dialect->generateSelect(
            ['*'],
            $metadata->getQualifiedTableName(),
        );
        $sql .= ' WHERE ' . $whereClause;

        $this->logger?->debug('SQL', ['sql' => $sql, 'param_count' => count($dbValues)]);

        $stmt = $this->connectionManager->executeQuery($sql, $dbValues);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if ($row === false) {
            return null;
        }

        // Hydrate and register (charset conversion handled inside Hydrator)

        // 4. Hydrate and register
        $entity = $this->hydrator->hydrate($row, $entityClass);

        // In inheritance hierarchies, verify the concrete entity matches the requested class
        if (!($entity instanceof $entityClass)) {
            return null;
        }

        $this->unitOfWork->registerClean($entity);
        $this->cacheManager->put($entityClass, $id, $entity);

        return $entity;
    }

    public function createQueryBuilder(string $entityClass): QueryBuilderInterface
    {
        $metadata = $this->assertEntityConnection($entityClass);

        $qb = new QueryBuilder($this->dialect);
        $qb->from($metadata->getQualifiedTableName(), 'e');

        // MISS-06: Inject MetadataReader so fromEntity() works on QBs created here.
        $qb->setMetadataReader($this->metadataReader);

        // Wire executor so getResult()/getSingleResult()/getScalarResult()/etc. work
        $qb->setExecutor(function (string $sql, array $params, string $mode = 'hydrate') use ($entityClass, $metadata): array|int {
            // Resolve property names (e.propertyName) to column names (e.column_name)
            $sql = $this->resolvePropertyToColumn($sql, $metadata);

            // Expand named parameters (:name) to positional (?) for PDO
            [$sql, $positionalParams] = $this->expandQueryBuilderParams($sql, $params);

            if ($mode === 'execute') {
                return $this->connectionManager->executeStatement($sql, $positionalParams);
            }

            $stmt = $this->connectionManager->executeQuery($sql, $positionalParams);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            if ($mode === 'scalar') {
                $scalars = [];
                foreach ($rows as $row) {
                    $val = reset($row);
                    if ($val !== false && $val !== null) {
                        $scalars[] = is_string($val) ? $this->connectionManager->convertResultRow(['v' => $val])['v'] : $val;
                    } else {
                        $scalars[] = null;
                    }
                }

                return $scalars;
            }

            if ($mode === 'array') {
                return array_map(fn(array $row) => $this->connectionManager->convertResultRow($row), $rows);
            }

            return $this->hydrator->hydrateAll($rows, $entityClass);
        }, $entityClass);

        return $qb;
    }

    public function query(string $oql, array $params = [], int $hydrationMode = HydrationMode::HYDRATE_OBJECT, ?int $limit = null, ?int $offset = null): array
    {
        $prepared = $this->prepareQueryExecution($oql, $params);
        $sql = $prepared['sql'];
        $orderedParams = $prepared['params'];

        if ($limit !== null) {
            $sql = $this->dialect->applyPagination($sql, $limit, $offset);
        }

        $stmt = $this->connectionManager->executeQuery($sql, $orderedParams);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        // Auto-detect hydration mode: if AST contains FunctionCall, aliases, or multi-entity selects, default to HYDRATE_ARRAY
        $effectiveMode = $hydrationMode;
        if ($hydrationMode === HydrationMode::HYDRATE_OBJECT && $prepared['auto_array_mode']) {
            $effectiveMode = HydrationMode::HYDRATE_ARRAY;
        }

        // HYDRATE_ARRAY: return raw rows with charset conversion
        if ($effectiveMode === HydrationMode::HYDRATE_ARRAY) {
            return array_map(fn(array $row) => $this->connectionManager->convertResultRow($row), $rows);
        }

        // Determine entity class from cached preparation metadata
        $entityClass = $prepared['entity_class'];

        if ($entityClass === null) {
            return array_map(fn(array $row) => $this->connectionManager->convertResultRow($row), $rows);
        }

        return $this->hydrator->hydrateAll($rows, $entityClass);
    }

    /**
     * Executes an OQL query with second-level cache support.
     *
     * If the query result is cached, returns it directly without hitting the database.
     * Otherwise, executes the query, caches the result, and returns it.
     *
     * @param string $oql       OQL query string
     * @param array  $params    Named parameters
     * @param int    $ttl       Cache TTL in seconds (default: 3600)
     * @param int    $hydrationMode Hydration mode
     * @return array Cached or fresh query results
     */
    public function queryCached(
        string $oql,
        array $params = [],
        int $ttl = 3600,
        int $hydrationMode = HydrationMode::HYDRATE_OBJECT,
        ?int $limit = null,
        ?int $offset = null,
    ): array {
        // Build a deterministic cache key from OQL + params + pagination
        // MISS-07 fix: include $limit and $offset in the cache key so different
        // pages produce different cache entries instead of sharing the same one.
        $cacheKey = md5($oql . '|' . serialize($params) . '|' . $hydrationMode . '|' . $limit . '|' . $offset);

        // Check second-level cache
        $cached = $this->cacheManager->getQueryResult($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Execute query normally (forwarding pagination to query())
        $result = $this->query($oql, $params, $hydrationMode, $limit, $offset);

        // Store in second-level cache
        $this->cacheManager->putQueryResult($cacheKey, $result, $ttl);

        return $result;
    }

    public function queryOne(string $oql, array $params = [], int $hydrationMode = HydrationMode::HYDRATE_OBJECT): mixed
    {
        $prepared = $this->prepareQueryExecution($oql, $params);
        $sql = $prepared['sql'];
        $orderedParams = $prepared['params'];

        // Limit to 1 result
        $sql = $this->dialect->applyPagination($sql, 1);

        $stmt = $this->connectionManager->executeQuery($sql, $orderedParams);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if ($row === false) {
            return null;
        }

        // Auto-detect hydration mode
        $effectiveMode = $hydrationMode;
        if ($hydrationMode === HydrationMode::HYDRATE_OBJECT && $prepared['auto_array_mode']) {
            $effectiveMode = HydrationMode::HYDRATE_ARRAY;
        }

        if ($effectiveMode === HydrationMode::HYDRATE_ARRAY) {
            return $this->connectionManager->convertResultRow($row);
        }

        $entityClass = $prepared['entity_class'];

        if ($entityClass === null) {
            return $this->connectionManager->convertResultRow($row);
        }

        return $this->hydrator->hydrate($row, $entityClass);
    }

    public function queryScalar(string $oql, array $params = []): mixed
    {
        $prepared = $this->prepareQueryExecution($oql, $params);
        $sql = $prepared['sql'];
        $orderedParams = $prepared['params'];

        // Limit to 1 result
        $sql = $this->dialect->applyPagination($sql, 1);

        $stmt = $this->connectionManager->executeQuery($sql, $orderedParams);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if ($row === false) {
            return null;
        }

        $val = reset($row);
        if ($val === false || $val === null) {
            return null;
        }

        return is_string($val) ? $this->connectionManager->convertResultRow(['v' => $val])['v'] : $val;
    }

    public function queryScalarAll(string $oql, array $params = [], ?int $limit = null, ?int $offset = null): array
    {
        $prepared = $this->prepareQueryExecution($oql, $params);
        $sql = $prepared['sql'];
        $orderedParams = $prepared['params'];

        if ($limit !== null) {
            $sql = $this->dialect->applyPagination($sql, $limit, $offset);
        }

        $stmt = $this->connectionManager->executeQuery($sql, $orderedParams);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $scalars = [];
        foreach ($rows as $row) {
            $val = reset($row);
            if ($val !== false && $val !== null) {
                $scalars[] = is_string($val) ? $this->connectionManager->convertResultRow(['v' => $val])['v'] : $val;
            } else {
                $scalars[] = null;
            }
        }

        return $scalars;
    }

    public function queryOneOrFail(string $oql, array $params = [], int $hydrationMode = HydrationMode::HYDRATE_OBJECT): mixed
    {
        $result = $this->queryOne($oql, $params, $hydrationMode);

        if ($result === null) {
            throw new PersistenceException(
                sprintf('queryOneOrFail() expected exactly 1 result, got 0. OQL: %s', mb_substr($oql, 0, 120)),
            );
        }

        return $result;
    }

    public function executeUpdate(string $oql, array $params = []): int
    {
        $this->ensureEntitiesDiscovered();

        if (isset($this->queryCache[$oql])) {
            $cached = $this->queryCache[$oql];
        } else {
            $ast = $this->oqlParser->parse($oql);

            if ($ast instanceof \SybaseORM\Query\AST\SelectStatement) {
                throw new OqlParseException('executeUpdate() does not support SELECT statements. Use query() instead.');
            }

            $targetClass = $this->entityShortNameMap[$ast->entityName] ?? $ast->entityName;
            if (class_exists($targetClass)) {
                $targetMeta = $this->assertEntityConnection($targetClass);
                if ($targetMeta->immutable) {
                    throw new PersistenceException(sprintf(
                        'Cannot execute update or delete on immutable entity "%s".',
                        $targetClass,
                    ));
                }
            }

            if ($this->oqlTranslator === null) {
                $this->ensureOqlTranslator();
            }

            $result = $this->oqlTranslator->translate($ast);

            $cached = [
                'sql' => $result['sql'],
                'parameters' => $result['parameters'],
                'ast' => $ast,
                'auto_array_mode' => false,
                'entity_class' => null,
            ];

            // LRU eviction
            if (count($this->queryCache) >= self::QUERY_CACHE_MAX_SIZE) {
                $oldestKey = array_key_first($this->queryCache);
                if ($oldestKey !== null) {
                    unset($this->queryCache[$oldestKey]);
                }
            }

            $this->queryCache[$oql] = $cached;
        }

        [$sql, $orderedParams] = $this->expandNamedParameters($cached['sql'], $cached['parameters'], $params);

        $this->logger?->debug('OQL→SQL', ['oql' => $oql, 'sql' => $sql, 'param_count' => count($orderedParams)]);

        return $this->connectionManager->executeStatement($sql, $orderedParams);
    }

    public function queryIterator(string $oql, array $params = [], int $hydrationMode = HydrationMode::HYDRATE_OBJECT): \Generator
    {
        $prepared = $this->prepareQueryExecution($oql, $params);
        $sql = $prepared['sql'];
        $orderedParams = $prepared['params'];

        $stmt = $this->connectionManager->executeQuery($sql, $orderedParams);

        // Auto-detect hydration mode
        $effectiveMode = $hydrationMode;
        if ($hydrationMode === HydrationMode::HYDRATE_OBJECT && $prepared['auto_array_mode']) {
            $effectiveMode = HydrationMode::HYDRATE_ARRAY;
        }

        // Determine entity class from cached preparation metadata
        $entityClass = ($effectiveMode === HydrationMode::HYDRATE_OBJECT)
            ? $prepared['entity_class']
            : null;

        try {
            while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                if ($effectiveMode === HydrationMode::HYDRATE_ARRAY || $entityClass === null) {
                    yield $this->connectionManager->convertResultRow($row);
                } else {
                    yield $this->hydrator->hydrate($row, $entityClass);
                }
            }
        } finally {
            $stmt->closeCursor();
        }
    }

    /**
     * Prepares OQL for execution: parses, translates, and maps parameters.
     * Caches the translated SQL, AST, parameter mapping, mode, and target entity class.
     *
     * @return array{sql: string, params: list<mixed>, ast: ?object, auto_array_mode: bool, entity_class: ?string}
     */
    private function prepareQueryExecution(string $oql, array $params): array
    {
        $this->ensureEntitiesDiscovered();

        // Use cached translation if available (caches SQL template + parameter names + mode + entityClass)
        if (isset($this->queryCache[$oql])) {
            $cached = $this->queryCache[$oql];
        } else {
            $ast = $this->oqlParser->parse($oql);

            if ($this->oqlTranslator === null) {
                $this->ensureOqlTranslator();
            }

            $result = $this->oqlTranslator->translate($ast);

            $cached = [
                'sql' => $result['sql'],
                'parameters' => $result['parameters'],
                'ast' => $ast,
                'auto_array_mode' => $this->shouldAutoDetectArrayMode($ast),
                'entity_class' => $this->resolveEntityFromAst($ast),
            ];

            // LRU eviction: remove oldest entry if cache is full
            if (count($this->queryCache) >= self::QUERY_CACHE_MAX_SIZE) {
                $oldestKey = array_key_first($this->queryCache);
                if ($oldestKey !== null) {
                    unset($this->queryCache[$oldestKey]);
                }
            }

            $this->queryCache[$oql] = $cached;
        }

        if ($cached['entity_class'] !== null && class_exists($cached['entity_class'])) {
            $this->assertEntityConnection($cached['entity_class']);
        }

        [$sql, $orderedParams] = $this->expandNamedParameters($cached['sql'], $cached['parameters'], $params);

        $this->logger?->debug('OQL→SQL', ['oql' => $oql, 'sql' => $sql, 'param_count' => count($orderedParams)]);

        $entityClass = $cached['entity_class'] ?? null;
        if (is_string($entityClass) && class_exists($entityClass)) {
            $this->assertEntityConnection($entityClass);
        }

        return [
            'sql' => $sql,
            'params' => $orderedParams,
            'ast' => $cached['ast'] ?? null,
            'auto_array_mode' => $cached['auto_array_mode'] ?? false,
            'entity_class' => $entityClass,
        ];
    }

    /**
     * Determines if the AST should trigger automatic HYDRATE_ARRAY mode.
     * Returns true when select expressions contain FunctionCall nodes, aliases,
     * selections from multiple entities, or when GROUP BY is present.
     */
    private function shouldAutoDetectArrayMode(object $ast): bool
    {
        // GROUP BY present → array mode
        if (isset($ast->groupBy) && $ast->groupBy !== null) {
            return true;
        }

        if (!isset($ast->selectExpressions) || !is_array($ast->selectExpressions)) {
            return false;
        }

        $aliases = [];
        foreach ($ast->selectExpressions as $expr) {
            // FunctionCall in select → array mode
            if ($expr->expression instanceof \SybaseORM\Query\AST\FunctionCall) {
                return true;
            }

            // Column alias → array mode
            if ($expr->alias !== null) {
                return true;
            }

            // Track entity aliases for multi-entity detection
            if (is_string($expr->expression) && str_contains($expr->expression, '.')) {
                $parts = explode('.', $expr->expression);
                $aliases[$parts[0]] = true;
            } elseif (is_string($expr->expression) && $expr->expression !== '*') {
                $aliases[$expr->expression] = true;
            }
        }

        // Multiple distinct entity aliases → array mode
        if (count($aliases) > 1) {
            return true;
        }

        return false;
    }

    public function clear(?string $entityClass = null): void
    {
        if ($entityClass !== null) {
            $this->identityMap->clearClass($entityClass);
            $this->unitOfWork->clearClass($entityClass);
            unset($this->repositories[$entityClass]);

            return;
        }

        $this->unitOfWork->clear();
        $this->identityMap->clear();
        $this->repositories = [];
        $this->queryCache = [];
    }

    public function merge(object $entity): object
    {
        $entityClass = $entity::class;
        $metadata = $this->assertEntityConnection($entityClass);
        $idColumns = $metadata->getIdColumns();

        if (empty($idColumns)) {
            throw new PersistenceException(
                sprintf('Cannot merge entity "%s": no ID column defined.', $entityClass),
            );
        }

        $reflectionClass = $this->getReflectionClass($entityClass);

        if (count($idColumns) === 1) {
            // Single key
            $idProp = $reflectionClass->getProperty($idColumns[0]->propertyName);
            $id = $idProp->getValue($entity);
        } else {
            // Composite key
            $id = [];
            foreach ($idColumns as $idCol) {
                $prop = $reflectionClass->getProperty($idCol->propertyName);
                $val = $prop->getValue($entity);
                if ($val === null) {
                    throw new PersistenceException(
                        sprintf('Cannot merge entity "%s": composite key field "%s" is null.', $entityClass, $idCol->propertyName),
                    );
                }
                $id[$idCol->propertyName] = $val;
            }
        }

        if ($id === null || (is_array($id) && empty($id))) {
            throw new PersistenceException(
                sprintf('Cannot merge entity "%s": ID value is null.', $entityClass),
            );
        }

        // Find or load the managed entity
        $managed = $this->find($entityClass, $id);

        if ($managed === null) {
            $this->persist($entity);

            return $entity;
        }

        // Copy property values from detached to managed (skip embedded dot-notation columns)
        foreach ($metadata->columns as $column) {
            if ($column->isId) {
                continue;
            }

            // Embedded columns use dot notation (address.street) — skip them,
            // they'll be handled by copying the embedded object below
            if (str_contains($column->propertyName, '.')) {
                continue;
            }

            $prop = $reflectionClass->getProperty($column->propertyName);
            $value = $prop->getValue($entity);
            $prop->setValue($managed, $value);
        }

        // Copy embedded objects as whole objects
        foreach ($metadata->embeddeds as $embedded) {
            $prop = $reflectionClass->getProperty($embedded->propertyName);
            $value = $prop->getValue($entity);
            $prop->setValue($managed, $value);
        }

        return $managed;
    }

    public function beginTransaction(): void
    {
        $this->connectionManager->beginTransaction();
    }

    public function commit(): void
    {
        $this->connectionManager->commit();
    }

    public function rollback(): void
    {
        $this->connectionManager->rollback();
    }

    /**
     * Executes a callable within a database transaction.
     *
     * Wraps the entire callback (reads + writes) in a single transaction.
     * flush() is called automatically after the callback returns.
     * On success, the transaction is committed. On failure, it is rolled back.
     *
     * @template T
     * @param callable(): T $callback
     * @throws \Throwable Re-throws any exception from callback or flush
     * @return T The return value of the callback
     */
    public function transactional(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback();
            $this->flush();
            $this->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->rollback();

            throw $e;
        }
    }

    public function getRepository(string $entityClass): EntityRepository
    {
        $metadata = $this->assertEntityConnection($entityClass);

        if (!isset($this->repositories[$entityClass])) {
            if ($metadata->repositoryClass !== null) {
                $this->repositories[$entityClass] = new ($metadata->repositoryClass)($this, $entityClass);
            } else {
                $this->repositories[$entityClass] = new EntityRepository($this, $entityClass);
            }
        }

        return $this->repositories[$entityClass];
    }

    public function getDialect(): DialectInterface
    {
        return $this->dialect;
    }

    public function getConnection(): ConnectionManagerInterface
    {
        return $this->connectionManager;
    }

    public function isManaged(object $entity): bool
    {
        return $this->unitOfWork->isManaged($entity);
    }

    /**
     * Alias for isManaged() — Doctrine API compatibility.
     */
    public function contains(object $entity): bool
    {
        return $this->isManaged($entity);
    }

    public function detach(object $entity): void
    {
        // Remove from UnitOfWork tracking (snapshots, pending operations)
        $this->unitOfWork->detach($entity);

        // Remove from IdentityMap
        $metadata = $this->metadataReader->getClassMetadata($entity::class);
        $idColumns = $metadata->getIdColumns();

        if (!empty($idColumns)) {
            $reflectionClass = $this->getReflectionClass($entity::class);
            if (count($idColumns) === 1) {
                $idProp = $reflectionClass->getProperty($idColumns[0]->propertyName);
                $id = $idProp->getValue($entity);
                if ($id !== null) {
                    $this->identityMap->remove($entity::class, $id);
                }
            } else {
                $compositeId = [];
                foreach ($idColumns as $idCol) {
                    $prop = $reflectionClass->getProperty($idCol->propertyName);
                    $compositeId[$idCol->propertyName] = $prop->getValue($entity);
                }
                $this->identityMap->remove($entity::class, $compositeId);
            }
        }
    }

    public function createNativeQuery(string $sql, ?string $entityClass = null): NativeQuery
    {
        return new NativeQuery(
            connectionManager: $this->connectionManager,
            hydrator: $this->hydrator,
            sql: $sql,
            entityClass: $entityClass,
        );
    }

    public function getMetadataReader(): MetadataReaderInterface
    {
        return $this->metadataReader;
    }

    public function getTypeCaster(): TypeCasterInterface
    {
        return $this->typeCaster;
    }

    public function registerOqlFunction(string $name, string $sqlTemplate): void
    {
        $this->customOqlFunctions[$name] = $sqlTemplate;
        $this->oqlParser->registerFunction($name);

        if ($this->oqlTranslator !== null) {
            $this->oqlTranslator->registerFunction($name, $sqlTemplate);
        }

        // Invalidar caché de queries ya que las funciones disponibles cambiaron
        $this->queryCache = [];
    }

    public function refresh(object $entity): void
    {
        $entityClass = $entity::class;
        $metadata = $this->assertEntityConnection($entityClass);
        $idColumns = $metadata->getIdColumns();

        if (empty($idColumns)) {
            throw new PersistenceException('Cannot refresh entity without ID.');
        }

        $reflectionClass = $this->getReflectionClass($entityClass);

        // Build ID
        if (count($idColumns) === 1) {
            $id = $reflectionClass->getProperty($idColumns[0]->propertyName)->getValue($entity);
        } else {
            $id = [];
            foreach ($idColumns as $idCol) {
                $id[$idCol->propertyName] = $reflectionClass->getProperty($idCol->propertyName)->getValue($entity);
            }
        }

        // Remove from identity map to force reload
        $this->identityMap->remove($entityClass, $id);

        // Reload from DB
        $fresh = $this->find($entityClass, $id);
        if ($fresh === null) {
            throw new PersistenceException('Entity not found in database during refresh.');
        }

        // Copy fresh values back to the original entity (skip embedded dot-notation columns)
        foreach ($metadata->columns as $column) {
            if (str_contains($column->propertyName, '.')) {
                continue;
            }
            $prop = $reflectionClass->getProperty($column->propertyName);
            $prop->setValue($entity, $prop->getValue($fresh));
        }

        // Copy embedded objects as whole objects
        foreach ($metadata->embeddeds as $embedded) {
            $prop = $reflectionClass->getProperty($embedded->propertyName);
            $prop->setValue($entity, $prop->getValue($fresh));
        }

        // Re-register as clean with fresh snapshot
        $this->unitOfWork->registerClean($entity);

        // Put original entity back in identity map (not the fresh copy)
        $this->identityMap->put($entityClass, $id, $entity);
    }

    public function findWithLock(string $entityClass, mixed $id, int $lockMode): ?object
    {
        $metadata = $this->assertEntityConnection($entityClass);
        if ($metadata->immutable && $lockMode === LockMode::PESSIMISTIC_WRITE) {
            throw new PersistenceException(sprintf(
                'Cannot acquire pessimistic write lock on immutable entity "%s".',
                $entityClass,
            ));
        }
        $idColumns = $metadata->getIdColumns();

        if (empty($idColumns)) {
            return null;
        }

        // BUG-06 fix: support both simple and composite primary keys.
        if (is_array($id)) {
            // Composite key
            $conditions = [];
            $dbValues = [];
            foreach ($idColumns as $idCol) {
                $conditions[] = $this->dialect->quoteIdentifier($idCol->columnName) . ' = ?';
                $dbValues[] = $this->typeCaster->toDatabaseValue($id[$idCol->propertyName], $idCol->type);
            }
            $whereClause = implode(' AND ', $conditions);
        } else {
            // Simple key
            $idColumn = $idColumns[0];
            $whereClause = $this->dialect->quoteIdentifier($idColumn->columnName) . ' = ?';
            $dbValues = [$this->typeCaster->toDatabaseValue($id, $idColumn->type)];
        }

        $sql = $this->dialect->generateSelect(['*'], $metadata->getQualifiedTableName());
        $sql .= ' WHERE ' . $whereClause;

        // Apply lock hint for Sybase ASE
        if ($lockMode === LockMode::PESSIMISTIC_READ) {
            $sql .= ' AT ISOLATION READ COMMITTED';
        } elseif ($lockMode === LockMode::PESSIMISTIC_WRITE) {
            $sql .= ' AT ISOLATION SERIALIZABLE';
        }

        $stmt = $this->connectionManager->executeQuery($sql, $dbValues);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if ($row === false) {
            return null;
        }

        // Hydrate and register (charset conversion handled inside Hydrator)
        $entity = $this->hydrator->hydrate($row, $entityClass);
        $this->unitOfWork->registerClean($entity);

        return $entity;
    }

    public function lock(object $entity, int $lockMode, ?int $lockVersion = null): void
    {
        $metadata = $this->assertEntityConnection($entity::class);
        if ($metadata->immutable && $lockMode === LockMode::PESSIMISTIC_WRITE) {
            throw new PersistenceException(sprintf(
                'Cannot acquire pessimistic write lock on immutable entity "%s".',
                $entity::class,
            ));
        }

        if ($lockMode === LockMode::OPTIMISTIC) {
            // Verify version matches
            $versionField = $this->findVersionField($metadata);

            if ($versionField === null) {
                throw new \SybaseORM\Exception\PersistenceException(
                    sprintf('Cannot use optimistic locking on "%s": no #[Version] field found.', $entity::class),
                );
            }

            if ($lockVersion !== null) {
                $refProp = (new \ReflectionClass($entity))->getProperty($versionField);
                $currentVersion = $refProp->getValue($entity);

                if ($currentVersion !== $lockVersion) {
                    $idColumns = $metadata->getIdColumns();
                    $id = null;
                    if (!empty($idColumns)) {
                        $idProp = (new \ReflectionClass($entity))->getProperty($idColumns[0]->propertyName);
                        $id = $idProp->getValue($entity);
                    }

                    throw new \SybaseORM\Exception\OptimisticLockException(
                        $entity::class,
                        $id,
                        $lockVersion,
                        $currentVersion,
                    );
                }
            }

            return;
        }

        // Pessimistic lock: re-select with lock
        $metadata = $this->metadataReader->getClassMetadata($entity::class);
        $idColumns = $metadata->getIdColumns();

        if (empty($idColumns)) {
            return;
        }

        $reflectionClass = $this->getReflectionClass($entity::class);

        // BUG-06 fix: support composite primary keys in pessimistic locking.
        if (count($idColumns) === 1) {
            $idProp = $reflectionClass->getProperty($idColumns[0]->propertyName);
            $id = $idProp->getValue($entity);
            if ($id !== null) {
                $this->findWithLock($entity::class, $id, $lockMode);
            }
        } else {
            $id = [];
            foreach ($idColumns as $idCol) {
                $prop = $reflectionClass->getProperty($idCol->propertyName);
                $val = $prop->getValue($entity);
                if ($val === null) {
                    return; // incomplete composite key — cannot lock
                }
                $id[$idCol->propertyName] = $val;
            }
            $this->findWithLock($entity::class, $id, $lockMode);
        }
    }

    /**
     * Finds the #[Version] field property name in metadata, or null.
     */
    private function findVersionField(\SybaseORM\Metadata\ClassMetadata $metadata): ?string
    {
        foreach ($metadata->columns as $column) {
            if (str_contains($column->propertyName, '.')) {
                continue;
            }

            $reflection = new \ReflectionProperty($metadata->entityClass, $column->propertyName);
            $versionAttrs = $reflection->getAttributes(\SybaseORM\Attribute\Version::class);

            if (!empty($versionAttrs)) {
                return $column->propertyName;
            }
        }

        return null;
    }

    /**
     * Ensures the OQL→SQL translator is initialized with all custom functions.
     */
    private function ensureOqlTranslator(): OqlToSqlTranslator
    {
        if ($this->oqlTranslator === null) {
            $this->oqlTranslator = new OqlToSqlTranslator(
                $this->dialect,
                $this->metadataReader,
                $this->entityClasses,
                $this->entityShortNameMap,
            );

            foreach ($this->customOqlFunctions as $name => $sqlTemplate) {
                $this->oqlTranslator->registerFunction($name, $sqlTemplate);
            }
        }

        return $this->oqlTranslator;
    }

    /**
     * Resolves property names referenced with table alias (e.g. e.propertyName)
     * to their actual database column names (e.g. e.column_name) using metadata.
     *
     * Only replaces references with the 'e' alias (the default QueryBuilder alias).
     * If a property name doesn't match any mapped column, it's left unchanged
     * (it might already be a column name).
     */
    private function resolvePropertyToColumn(string $sql, \SybaseORM\Metadata\ClassMetadata $metadata): string
    {
        // Build property → column map
        $propertyToColumn = [];
        foreach ($metadata->columns as $column) {
            if ($column->propertyName !== $column->columnName && !str_contains($column->propertyName, '.')) {
                $propertyToColumn[$column->propertyName] = $column->columnName;
            }
        }

        if (empty($propertyToColumn)) {
            return $sql;
        }

        // Replace e.propertyName with e.columnName (word-boundary aware)
        foreach ($propertyToColumn as $property => $columnName) {
            $pattern = '/\be\.' . preg_quote($property, '/') . '\b/';
            $sql = preg_replace($pattern, 'e.' . $columnName, $sql);
        }

        return $sql;
    }

    /**
     * Expands named parameters from QueryBuilder into positional placeholders.
     *
     * The QueryBuilder uses named params (:name) in SQL, but ConnectionManager
     * uses positional (?) binds. This method replaces all :name occurrences
     * with ? and builds an ordered parameter array, handling arrays for IN clauses.
     *
     * @param string $sql SQL with named parameters
     * @param array<string, mixed> $params Named parameter values
     * @return array{0: string, 1: list<mixed>} [expandedSql, positionalParams]
     */
    private function expandQueryBuilderParams(string $sql, array $params): array
    {
        if (empty($params)) {
            return [$sql, []];
        }

        $positionalParams = [];

        // Sort by longest name first to avoid :name matching :name_extra
        $names = array_keys($params);
        usort($names, fn(string $a, string $b) => strlen($b) - strlen($a));

        foreach ($names as $name) {
            $value = $params[$name];
            $pattern = '/\:' . preg_quote($name, '/') . '\b/';

            if (!preg_match($pattern, $sql)) {
                continue;
            }

            if (is_array($value)) {
                if (empty($value)) {
                    $sql = preg_replace($pattern, '1 = 0', $sql);
                } else {
                    $placeholders = implode(', ', array_fill(0, count($value), '?'));
                    $occurrences = preg_match_all($pattern, $sql);
                    $sql = preg_replace($pattern, $placeholders, $sql);
                    for ($o = 0; $o < $occurrences; $o++) {
                        foreach ($value as $item) {
                            $positionalParams[] = $item;
                        }
                    }
                }
            } else {
                $occurrences = preg_match_all($pattern, $sql);
                $sql = preg_replace($pattern, '?', $sql);
                for ($o = 0; $o < $occurrences; $o++) {
                    $positionalParams[] = $value;
                }
            }
        }

        return [$sql, $positionalParams];
    }

    /**
     * Expands named parameters in SQL to positional placeholders, handling array expansion for IN clauses.
     *
     * @param string   $sql            SQL with named parameters (:name)
     * @param string[] $parameterNames Parameter names reported by the translator
     * @param array<string, mixed> $params User-provided parameter values
     * @return array{0: string, 1: list<mixed>} [expandedSql, orderedParams]
     */
    private function expandNamedParameters(string $sql, array $parameterNames, array $params): array
    {
        $orderedParams = [];

        // Process parameters reported by the translator
        foreach ($parameterNames as $name) {
            $value = $params[$name] ?? null;

            // Handle Entity objects: resolve to their primary key(s)
            if (is_object($value)) {
                $value = $this->resolveParameterValue($value);
            }

            if (is_array($value)) {
                $scalarValues = $this->normalizeArrayParam($value);
                if (empty($scalarValues)) {
                    $sql = preg_replace('/\:' . preg_quote($name, '/') . '\b/', 'NULL', $sql, 1);
                    continue;
                }
                $placeholders = implode(', ', array_fill(0, count($scalarValues), '?'));
                $sql = preg_replace('/\:' . preg_quote($name, '/') . '\b/', $placeholders, $sql, 1);
                foreach ($scalarValues as $item) {
                    $orderedParams[] = $item;
                }
            } else {
                $sql = preg_replace('/\:' . preg_quote($name, '/') . '\b/', '?', $sql, 1);
                $orderedParams[] = $value;
            }
        }

        // Safety: expand any remaining named params not reported by the translator
        foreach ($params as $name => $value) {
            if (in_array($name, $parameterNames, true)) {
                continue;
            }

            // Handle Entity objects for safety expansion too
            if (is_object($value)) {
                $value = $this->resolveParameterValue($value);
            }

            // Replace ALL remaining occurrences of this parameter
            $pattern = '/\:' . preg_quote($name, '/') . '\b/';

            if (is_array($value) && str_contains($sql, ':' . $name)) {
                $scalarValues = $this->normalizeArrayParam($value);
                if (empty($scalarValues)) {
                    $occurrences = preg_match_all($pattern, $sql);
                    $sql = preg_replace($pattern, 'NULL', $sql);
                    continue;
                }
                $placeholders = implode(', ', array_fill(0, count($scalarValues), '?'));
                $occurrences = preg_match_all($pattern, $sql);
                $sql = preg_replace($pattern, $placeholders, $sql);
                for ($o = 0; $o < $occurrences; $o++) {
                    foreach ($scalarValues as $item) {
                        $orderedParams[] = $item;
                    }
                }
            } elseif (str_contains($sql, ':' . $name)) {
                $occurrences = preg_match_all($pattern, $sql);
                $sql = preg_replace($pattern, '?', $sql);
                for ($o = 0; $o < $occurrences; $o++) {
                    $orderedParams[] = $value;
                }
            }
        }

        return [$sql, $orderedParams];
    }

    /**
     * Resolves a parameter value. If it's an entity, returns its identifier.
     */
    private function resolveParameterValue(object $entity): mixed
    {
        // Don't process special objects like DateTime
        if ($entity instanceof \DateTimeInterface) {
            return $entity;
        }

        try {
            $metadata = $this->metadataReader->getClassMetadata($entity::class);
            $idColumns = $metadata->getIdColumns();

            if (count($idColumns) === 1) {
                $ref = new \ReflectionProperty($entity::class, $idColumns[0]->propertyName);

                return $ref->getValue($entity);
            }

            // Composite ID: return as array
            $id = [];
            foreach ($idColumns as $col) {
                $ref = new \ReflectionProperty($entity::class, $col->propertyName);
                $id[$col->propertyName] = $ref->getValue($entity);
            }

            return $id;
        } catch (\Throwable) {
            // Not a mapped entity or reflection failed, return as-is
            return $entity;
        }
    }

    /**
     * Normalizes an array parameter for IN clause expansion.
     *
     * Handles three cases:
     * 1. Flat array of scalars: ['a', 'b', 'c'] → used as-is
     * 2. Associative array with non-scalar values: ['001' => [...], '002' => [...]]
     *    → uses array_keys() as the IN values (Doctrine DQL compatibility)
     * 3. Mixed: ensures all values are scalar, throws on nested arrays
     *
     * @param array $value The array parameter to normalize.
     * @throws \InvalidArgumentException If values cannot be normalized to scalars.
     * @return list<scalar|null> Flat list of scalar values for binding.
     */
    private function normalizeArrayParam(array $value): array
    {
        if (empty($value)) {
            return [];
        }

        // Check if any value is a non-scalar (array or object)
        $hasNonScalar = false;
        foreach ($value as $item) {
            if (is_array($item) || is_object($item)) {
                $hasNonScalar = true;
                break;
            }
        }

        if (!$hasNonScalar) {
            // All values are scalar — use array_values to ensure sequential keys
            return array_values($value);
        }

        // Values contain arrays/objects — use keys as the IN values
        // This matches Doctrine DQL behavior for associative arrays
        $keys = array_keys($value);

        // Validate that keys are scalar
        foreach ($keys as $key) {
            if (!is_scalar($key)) {
                throw new \InvalidArgumentException(
                    'IN clause parameter contains non-scalar values that cannot be normalized. '
                        . 'Pass a flat array of scalar values, or an associative array where keys are the desired IN values.',
                );
            }
        }

        return $keys;
    }

    /**
     * Resolves the entity FQCN from the OQL AST's FROM clause.
     *
     * The FROM clause may contain either a short name (e.g. "Producto") for
     * backward-compatible hand-written OQL, or a FQCN (e.g. "App\Entity\Producto")
     * as now emitted by EntityRepository's internal OQL builders.
     */
    private function resolveEntityFromAst(object $ast): ?string
    {
        if (!isset($ast->from->entityName)) {
            return null;
        }

        // BUG-05: renamed from $shortName to $entityName — it can be a FQCN too.
        $entityName = $ast->from->entityName;

        // If it looks like a FQCN (contains backslash), use directly — no map lookup needed.
        // This is the primary path now that EntityRepository emits FQCN in OQL.
        if (str_contains($entityName, '\\')) {
            return $entityName;
        }

        // Fallback: look up short name in pre-computed map (for hand-written OQL).
        if (isset($this->entityShortNameMap[$entityName])) {
            return $this->entityShortNameMap[$entityName];
        }

        return null;
    }

    /**
     * Returns a cached ReflectionClass instance for the given class name.
     *
     * @param class-string $className
     * @return \ReflectionClass<object>
     */
    private function getReflectionClass(string $className): \ReflectionClass
    {
        if (!isset($this->reflectionClassCache[$className])) {
            // Evict oldest entry if cache is full
            if (count($this->reflectionClassCache) >= self::REFLECTION_CACHE_MAX_SIZE) {
                $oldestKey = array_key_first($this->reflectionClassCache);
                if ($oldestKey !== null) {
                    unset($this->reflectionClassCache[$oldestKey]);
                }
            }

            $this->reflectionClassCache[$className] = new \ReflectionClass($className);
        }

        return $this->reflectionClassCache[$className];
    }
}
