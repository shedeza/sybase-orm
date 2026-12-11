<?php

declare(strict_types=1);

namespace SybaseORM\Connection;

use Psr\Log\LoggerInterface;
use SybaseORM\Exception\ConnectionLostException;
use SybaseORM\Exception\NestedQueryException;
use SybaseORM\Exception\PersistenceException;
use SybaseORM\Exception\ResultsPendingException;
use SybaseORM\Exception\TransactionException;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hook\StatementExecutedEvent;
use SybaseORM\Instrumentation\OrmCursorInstrumentationInterface;
use SybaseORM\Instrumentation\OrmQueryErrorInstrumentationInterface;

/**
 * Gestiona las conexiones PDO dblib a Sybase ASE.
 *
 * Construye el DSN como dblib:host={host}:{port};dbname={dbname};charset={charset},
 * ejecuta SET ANSINULL ON y SET QUOTED_IDENTIFIER ON al establecer conexión,
 * soporta conexiones persistentes, y gestiona transacciones con niveles de aislamiento.
 */
class ConnectionManager implements FetchableConnectionInterface
{
    private const VALID_ISOLATION_LEVELS = [
        'READ UNCOMMITTED',
        'READ COMMITTED',
        'REPEATABLE READ',
        'SERIALIZABLE',
    ];

    private const CONNECTION_LOST_CODES = [
        '08S01', // Communication link failure
        '08001', // Unable to connect
    ];

    private ?\PDO $connection = null;
    private bool $inTransaction = false;
    private bool $charsetConversion;
    private int $savepointCounter = 0;

    private ?HookDispatcher $hookDispatcher = null;

    /** @var \WeakReference<\PDOStatement>|null */
    private ?\WeakReference $lastOpenStatement = null;

    private ?string $lastOpenStatementSql = null;
    private bool $readOnly;
    private bool $strictCursors;

    /** @var string[] Stack of active savepoint names */
    private array $savepointStack = [];

    /** @var array<string, \PDOStatement> Cache de sentencias preparadas por SQL */
    private array $stmtCache = [];

    /** Maximum number of cached prepared statements (LRU eviction) */
    private const STMT_CACHE_MAX_SIZE = 256;

    /** @var array{host: string, port: int, dbname: string, username: string, password: string, charset: string, persistent: bool} */
    private array $config;

    public function __construct(
        array $config,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\SybaseORM\Instrumentation\OrmInstrumentationInterface $instrumentation = null,
    ) {
        $this->charsetConversion = (bool) ($config['charset_conversion'] ?? false);
        $this->readOnly = (bool) ($config['read_only'] ?? false);
        $this->strictCursors = (bool) ($config['strict_cursors'] ?? false);

        $this->config = array_merge([
            'host' => 'localhost',
            'port' => 5000,
            'dbname' => '',
            'username' => '',
            'password' => '',
            'charset' => 'UTF-8',
            'persistent' => false,
        ], $config);

        if ($this->config['dbname'] === '') {
            throw new \InvalidArgumentException('Connection config requires a non-empty "dbname".');
        }
    }

    public function getConnection(): \PDO
    {
        if ($this->readOnly) {
            throw new PersistenceException(sprintf(
                'Cannot access raw PDO connection on read-only connection "%s". Use executeQuery() for read operations.',
                $this->config['dbname'],
            ));
        }

        return $this->getRawConnection();
    }

    /**
     * Returns the underlying PDO instance, establishing it if needed.
     * Internal methods use this directly so read-only queries can still run
     * while external callers are blocked from bypassing read_only via getConnection().
     */
    private function getRawConnection(): \PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        // Clear statement cache — old statements are invalid for new connections
        $this->stmtCache = [];

        $port = (int) $this->config['port'];
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid port "%d". Must be between 1 and 65535.',
                $port,
            ));
        }

        $dsn = sprintf(
            'dblib:host=%s:%d;dbname=%s;charset=%s',
            $this->config['host'],
            $port,
            $this->config['dbname'],
            $this->config['charset'],
        );

        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_STATEMENT_CLASS => [CursorTrackingStatement::class],
        ];

        if ($this->config['persistent']) {
            $options[\PDO::ATTR_PERSISTENT] = true;
        }

        try {
            $this->connection = $this->createPdo($dsn, $this->config['username'], $this->config['password'], $options);
            $this->connection->exec('SET ANSINULL ON');
            $this->connection->exec('SET QUOTED_IDENTIFIER ON');
        } catch (\PDOException $e) {
            $this->connection = null;

            throw new ConnectionLostException(
                sprintf('Failed to connect to Sybase ASE at %s:%d: %s', $this->config['host'], (int) $this->config['port'], $e->getMessage()),
                0,
                $e,
                is_string($e->getCode()) ? (string) $e->getCode() : null,
            );
        }

        return $this->connection;
    }

    /**
     * Executes a SQL query and returns the open PDOStatement.
     *
     * IMPORTANT (pdo_dblib / Sybase ASE): Only one active result set is allowed per connection.
     * - Leaving unread rows or forgetting closeCursor() causes subsequent beginTransaction() or
     *   exec() calls to fail with DB-Library error 20019.
     * - Calling executeQuery() again inside an active fetch() loop silently truncates the first
     *   result set under pdo_dblib (enable strict_cursors: true to throw NestedQueryException).
     * Prefer fetchAssociative(), fetchAllAssociative(), fetchOne(), or iterateAssociative()
     * which always close the cursor in a finally block.
     */
    public function executeQuery(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->executeQueryInternal($sql, $params, recordEndTiming: true);
        $this->lastOpenStatement = \WeakReference::create($stmt);
        $this->lastOpenStatementSql = $sql;

        return $stmt;
    }

    public function fetchAssociative(string $sql, array $params = []): ?array
    {
        $startTime = microtime(true);
        $stmt = $this->executeQueryInternal($sql, $params, recordEndTiming: false);

        try {
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $timeMs = (microtime(true) - $startTime) * 1000;
            $this->instrumentation?->onQueryEnd($sql, $params, $this->config['dbname'], $timeMs);
            $this->notifyRowsFetched($sql, $row === false ? 0 : 1, $timeMs);

            return $row === false ? null : $this->convertResultRow($row);
        } catch (\PDOException $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, $sql);
        } catch (\Throwable $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);

            throw new PersistenceException('Query failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        } finally {
            $stmt->closeCursor();
        }
    }

    public function fetchAllAssociative(string $sql, array $params = []): array
    {
        $startTime = microtime(true);
        $stmt = $this->executeQueryInternal($sql, $params, recordEndTiming: false);

        try {
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $timeMs = (microtime(true) - $startTime) * 1000;
            $this->instrumentation?->onQueryEnd($sql, $params, $this->config['dbname'], $timeMs);
            $this->notifyRowsFetched($sql, count($rows), $timeMs);

            return array_map(fn(array $row) => $this->convertResultRow($row), $rows);
        } catch (\PDOException $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, $sql);
        } catch (\Throwable $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);

            throw new PersistenceException('Query failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        } finally {
            $stmt->closeCursor();
        }
    }

    public function fetchOne(string $sql, array $params = []): mixed
    {
        $startTime = microtime(true);
        $stmt = $this->executeQueryInternal($sql, $params, recordEndTiming: false);

        try {
            $value = $stmt->fetchColumn();
            $timeMs = (microtime(true) - $startTime) * 1000;
            $this->instrumentation?->onQueryEnd($sql, $params, $this->config['dbname'], $timeMs);
            $this->notifyRowsFetched($sql, $value === false ? 0 : 1, $timeMs);

            if (is_string($value)) {
                return $this->convertResultRow(['v' => $value])['v'];
            }

            return $value;
        } catch (\PDOException $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, $sql);
        } catch (\Throwable $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);

            throw new PersistenceException('Query failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        } finally {
            $stmt->closeCursor();
        }
    }

    public function iterateAssociative(string $sql, array $params = []): \Generator
    {
        $startTime = microtime(true);
        $stmt = $this->executeQueryInternal($sql, $params, recordEndTiming: false);

        try {
            $rowCount = 0;
            while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $rowCount++;
                yield $this->convertResultRow($row);
            }

            $timeMs = (microtime(true) - $startTime) * 1000;
            $this->instrumentation?->onQueryEnd($sql, $params, $this->config['dbname'], $timeMs);
            $this->notifyRowsFetched($sql, $rowCount, $timeMs);
        } catch (\PDOException $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, $sql);
        } catch (\Throwable $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);

            throw new PersistenceException('Query failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        } finally {
            $stmt->closeCursor();
        }
    }

    private function executeQueryInternal(string $sql, array $params, bool $recordEndTiming): \PDOStatement
    {
        if ($this->readOnly) {
            $this->assertReadOnlySql($sql);
        }

        $this->closePendingCursorIfAny('executeQuery', $sql);
        $startTime = microtime(true);

        try {
            $pdo = $this->getRawConnection();
            [$sql, $params] = $this->expandArrayParams($sql, $params);

            $this->instrumentation?->onQueryStart($sql, $params, $this->config['dbname']);
            $startTime = microtime(true);

            $stmt = $pdo->prepare($sql);
            $this->bindParams($stmt, $this->convertParams($params));
            $stmt->execute();

            if ($recordEndTiming) {
                $timeMs = (microtime(true) - $startTime) * 1000;
                $this->instrumentation?->onQueryEnd($sql, $params, $this->config['dbname'], $timeMs);
            }

            return $stmt;
        } catch (\PDOException $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, $sql);
        } catch (\Throwable $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);
            // BUG-03 fix: catch all Throwable (e.g. InvalidArgumentException from bindParams)
            // so the method always either returns or throws, satisfying static analysis
            // and preventing PHP fatal "function did not return a value" errors.
            throw new PersistenceException(
                'Query failed: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    public function executeStatement(string $sql, array $params = []): int
    {
        if ($this->readOnly) {
            throw new PersistenceException(
                sprintf('Cannot execute write operation on read-only connection "%s": %s', $this->config['dbname'], mb_substr($sql, 0, 80)),
            );
        }

        $this->closePendingCursorIfAny('executeStatement');
        $startTime = microtime(true);

        try {
            $pdo = $this->getRawConnection();
            [$sql, $params] = $this->expandArrayParams($sql, $params);

            $this->instrumentation?->onQueryStart($sql, $params, $this->config['dbname']);
            $startTime = microtime(true);

            $stmt = $this->getCachedStatement($pdo, $sql);
            $this->bindParams($stmt, $this->convertParams($params));
            $stmt->execute();
            $rowCount = $stmt->rowCount();
            $stmt->closeCursor();

            $timeMs = (microtime(true) - $startTime) * 1000;
            $this->instrumentation?->onQueryEnd($sql, $params, $this->config['dbname'], $timeMs);
        } catch (\PDOException $e) {
            $this->notifyQueryError($sql, $params, (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, $sql);
        }

        $this->hookDispatcher?->dispatchStatement(new StatementExecutedEvent(
            sql: $sql,
            params: $params,
            rowCount: $rowCount,
            connectionName: $this->hookDispatcher->getConnectionName() ?? $this->config['dbname'],
            timestamp: new \DateTimeImmutable(),
        ));

        return $rowCount;
    }

    public function beginTransaction(): void
    {
        if ($this->readOnly) {
            throw new PersistenceException(
                sprintf('Cannot begin transaction on read-only connection "%s".', $this->config['dbname']),
            );
        }

        $this->closePendingCursorIfAny('beginTransaction');
        $pdo = $this->getRawConnection();
        $startTime = microtime(true);

        try {
            $pdo->beginTransaction();
            $this->inTransaction = true;
            $this->instrumentation?->onTransactionBegin();
        } catch (\PDOException $e) {
            $this->notifyQueryError('BEGIN TRANSACTION', [], (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, 'BEGIN TRANSACTION');
        }
    }

    public function commit(): void
    {
        if (!$this->inTransaction) {
            throw new TransactionException('Cannot commit: no active transaction.');
        }

        $startTime = microtime(true);

        try {
            $this->getRawConnection()->commit();
            $this->inTransaction = false;
            $this->savepointStack = [];
            $this->instrumentation?->onTransactionCommit(0.0);
        } catch (\PDOException $e) {
            $this->notifyQueryError('COMMIT TRANSACTION', [], (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, 'COMMIT TRANSACTION');
        }
    }

    public function rollback(): void
    {
        if (!$this->inTransaction) {
            throw new TransactionException('Cannot rollback: no active transaction.');
        }

        $startTime = microtime(true);

        try {
            $this->getRawConnection()->rollBack();
            $this->inTransaction = false;
            $this->savepointStack = [];
            $this->instrumentation?->onTransactionRollback('explicit');
        } catch (\PDOException $e) {
            $this->notifyQueryError('ROLLBACK TRANSACTION', [], (microtime(true) - $startTime) * 1000, $e);
            $this->handlePdoException($e, 'ROLLBACK TRANSACTION');
        }
    }

    public function setTransactionIsolation(string $level): void
    {
        $normalized = strtoupper(trim($level));

        if (!in_array($normalized, self::VALID_ISOLATION_LEVELS, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid isolation level "%s". Valid levels: %s',
                $level,
                implode(', ', self::VALID_ISOLATION_LEVELS),
            ));
        }

        try {
            $this->getRawConnection()->exec('SET TRANSACTION ISOLATION LEVEL ' . $normalized);
        } catch (\PDOException $e) {
            $this->handlePdoException($e);
        }
    }

    /**
     * Returns true if a transaction is currently active.
     */
    public function isInTransaction(): bool
    {
        return $this->inTransaction;
    }

    /**
     * Creates a savepoint within the current transaction.
     * Sybase ASE uses SAVE TRANSACTION name.
     *
     * @throws TransactionException If no transaction is active.
     * @return string The savepoint name (auto-generated)
     */
    public function createSavepoint(): string
    {
        if (!$this->inTransaction) {
            throw new TransactionException('Cannot create savepoint: no active transaction.');
        }

        $name = 'sp_' . (++$this->savepointCounter);
        $this->getRawConnection()->exec('SAVE TRANSACTION ' . $name);
        $this->savepointStack[] = $name;

        return $name;
    }

    /**
     * Rolls back to a savepoint within the current transaction.
     * Sybase ASE uses ROLLBACK TRANSACTION name.
     *
     * @throws TransactionException If no transaction is active.
     */
    public function rollbackToSavepoint(string $name): void
    {
        if (!$this->inTransaction) {
            throw new TransactionException('Cannot rollback to savepoint: no active transaction.');
        }

        $this->validateSavepointName($name);
        $this->getRawConnection()->exec('ROLLBACK TRANSACTION ' . $name);

        // Remove this savepoint and any created after it from the stack
        $pos = array_search($name, $this->savepointStack, true);
        if ($pos !== false) {
            $this->savepointStack = array_slice($this->savepointStack, 0, $pos);
        }
    }

    /**
     * Releases a savepoint (no-op in Sybase ASE, but cleans up internal state).
     */
    public function releaseSavepoint(string $name): void
    {
        $this->validateSavepointName($name);
        $pos = array_search($name, $this->savepointStack, true);
        if ($pos !== false) {
            array_splice($this->savepointStack, $pos, 1);
        }
    }

    /**
     * Validates that a savepoint name is safe for SQL concatenation.
     * Only allows alphanumeric characters and underscores.
     *
     * @throws \InvalidArgumentException If the name contains invalid characters.
     */
    private function validateSavepointName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid savepoint name "%s". Only alphanumeric characters and underscores are allowed.',
                $name,
            ));
        }
    }

    /**
     * Binds parameters to a PDOStatement with proper PDO types.
     * Integers use PDO::PARAM_INT, nulls use PDO::PARAM_NULL, booleans use PDO::PARAM_BOOL,
     * everything else uses PDO::PARAM_STR. This prevents Sybase implicit conversion errors.
     *
     * Array values are expanded inline as individual binds. This handles cases where
     * upstream code (e.g., direct ConnectionManager usage) passes unexpanded array
     * parameters for IN clauses.
     */
    private function bindParams(\PDOStatement $stmt, array $params): void
    {
        $position = 1; // PDO positional params are 1-based

        foreach ($params as $value) {
            if (is_array($value) || is_object($value)) {
                throw new \InvalidArgumentException(sprintf(
                    'Cannot bind non-scalar value at position %d. '
                    . 'Array/object parameters must be expanded before reaching ConnectionManager. '
                    . 'Got: %s',
                    $position,
                    get_debug_type($value),
                ));
            }

            $this->bindSingleValue($stmt, $position, $value);
            $position++;
        }
    }

    /**
     * Binds a single scalar value to a PDOStatement at the given position.
     */
    private function bindSingleValue(\PDOStatement $stmt, int $position, mixed $value): void
    {
        if ($value === null) {
            $stmt->bindValue($position, null, \PDO::PARAM_NULL);
        } elseif (is_int($value)) {
            $stmt->bindValue($position, $value, \PDO::PARAM_INT);
        } elseif (is_bool($value)) {
            $stmt->bindValue($position, $value ? 1 : 0, \PDO::PARAM_INT);
        } elseif (is_float($value)) {
            // Use sprintf with %.17g to preserve full float precision.
            // Sybase CONVERT(REAL, ?) in the SQL handles the type conversion.
            $stmt->bindValue($position, sprintf('%.17g', $value), \PDO::PARAM_STR);
        } else {
            $stmt->bindValue($position, (string) $value, \PDO::PARAM_STR);
        }
    }

    /**
     * Expands array parameters into individual positional placeholders.
     *
     * When a positional parameter (?) corresponds to an array value, replaces
     * the single ? with multiple ?, ?, ... placeholders and flattens the
     * array values into the params list. This ensures the SQL placeholder
     * count always matches the bind count.
     *
     * @param string $sql SQL with ? placeholders.
     * @param array $params Positional parameters (may contain arrays for IN clauses).
     * @return array{0: string, 1: array} Tuple of [expanded SQL, flat params].
     */
    private function expandArrayParams(string $sql, array $params): array
    {
        $hasArray = false;
        foreach ($params as $value) {
            if (is_array($value)) {
                $hasArray = true;
                break;
            }
        }

        if (!$hasArray) {
            return [$sql, $params];
        }

        // Rebuild SQL and params, expanding arrays
        $flatParams = [];
        $paramIndex = 0;
        $result = '';
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            if ($sql[$i] === '?') {
                $value = $params[$paramIndex] ?? null;

                if (is_array($value)) {
                    // Normalize: if values are non-scalar, use keys instead
                    $scalarValues = $this->normalizeExpandValues($value);
                    $count = count($scalarValues);
                    if ($count === 0) {
                        // Empty array: use impossible condition (1 = 0) to match nothing
                        $result .= '1 = 0';
                    } else {
                        $result .= implode(', ', array_fill(0, $count, '?'));
                        foreach ($scalarValues as $item) {
                            $flatParams[] = $item;
                        }
                    }
                } else {
                    $result .= '?';
                    $flatParams[] = $value;
                }

                $paramIndex++;
            } elseif ($sql[$i] === "'") {
                // Skip string literals to avoid replacing ? inside them
                $result .= "'";
                $i++;
                while ($i < $length && $sql[$i] !== "'") {
                    $result .= $sql[$i];
                    $i++;
                }
                if ($i < $length) {
                    $result .= "'";
                }
            } else {
                $result .= $sql[$i];
            }
        }

        return [$result, $flatParams];
    }

    /**
     * Normalizes array values for SQL expansion.
     * If all values are scalar/null, returns them as-is.
     * If values contain arrays/objects, uses array_keys() instead (Doctrine compatibility).
     *
     * @param array<mixed> $value The array to normalize.
     * @return list<scalar|null> Flat list of scalar values.
     */
    private function normalizeExpandValues(array $value): array
    {
        foreach ($value as $item) {
            if (is_array($item)) {
                // RISK-02: Prevent nested arrays which PDO cannot bind, throwing early.
                throw new \InvalidArgumentException('Nested arrays are not supported in query parameters.');
            }
            if (is_object($item)) {
                // Values are non-scalar — use keys as the actual values
                /** @var list<scalar|null> */
                return array_values(array_map(
                    static fn(int|string $k): int|string => $k,
                    array_keys($value),
                ));
            }
        }

        /** @var list<scalar|null> */
        return array_values($value);
    }

    /**
     * Convierte parámetros string de UTF-8 a ISO-8859-1 antes de enviar al servidor.
     *
     * @param array $params Parámetros de la consulta.
     * @return array Parámetros con strings convertidos si charset_conversion está habilitado.
     */
    private function convertParams(array $params): array
    {
        if (!$this->charsetConversion) {
            return $params;
        }

        return array_map(fn($v) => is_string($v) ? $this->convertToDatabase($v) : $v, $params);
    }

    /**
     * Convierte valores string de un resultado de ISO-8859-1 a UTF-8.
     *
     * @param array $row Fila de resultado de la base de datos.
     * @return array Fila con strings convertidos si charset_conversion está habilitado.
     */
    public function convertResultRow(array $row): array
    {
        if (!$this->charsetConversion) {
            return $row;
        }

        foreach ($row as $k => $v) {
            if (is_string($v)) {
                $row[$k] = $this->convertFromDatabase($v);
            }
        }

        return $row;
    }

    /**
     * Convierte un string UTF-8 a ISO-8859-1 para enviar a la base de datos.
     * Si la conversión falla, preserva el string original (sin excepción).
     */
    private function convertToDatabase(string $value): string
    {
        // RISK-01: Skip conversion for binary strings (null bytes) or invalid UTF-8
        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        // Pure ASCII strings (bytes 0x00 to 0x7F) are identical in UTF-8 and ISO-8859-1
        if ($value === '' || preg_match('/[\x80-\xff]/', $value) === 0) {
            return $value;
        }

        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $value);

        if ($converted === false) {
            $this->logger?->warning('Charset conversion failed (UTF-8 → ISO-8859-1) for value: ' . mb_substr($value, 0, 100));

            return $value;
        }

        return $converted;
    }

    /**
     * Convierte un string ISO-8859-1 de la base de datos a UTF-8.
     * Si la conversión falla, preserva el string original (sin excepción).
     */
    private function convertFromDatabase(string $value): string
    {
        // Pure ASCII strings (bytes 0x00 to 0x7F) are identical in ISO-8859-1 and UTF-8.
        // Skipping iconv avoids expensive C library calls for >90% of database fields.
        if ($value === '' || preg_match('/[\x80-\xff]/', $value) === 0) {
            return $value;
        }

        $converted = @iconv('ISO-8859-1', 'UTF-8', $value);

        if ($converted === false) {
            $this->logger?->warning('Charset conversion failed (ISO-8859-1 → UTF-8) for value: ' . mb_substr($value, 0, 100));

            return $value;
        }

        return $converted;
    }

    /**
     * Wraps PDOExceptions into appropriate ORM exceptions.
     *
     * Connection-related errors become ConnectionLostException.
     * Other errors become PersistenceException to avoid masking SQL errors
     * as connection issues.
     *
     * @throws ConnectionLostException When the connection is lost.
     * @throws \SybaseORM\Exception\PersistenceException For other database errors.
     * @return never
     */
    /**
     * Returns the SQL of the last executeQuery() statement if it is still referenced/open, or null.
     */
    public function getLastOpenStatementSql(): ?string
    {
        $stmt = $this->lastOpenStatement?->get();
        if ($stmt === null) {
            return null;
        }

        if ($stmt instanceof CursorTrackingStatement && !$stmt->isCursorOpen()) {
            return null;
        }

        return $this->lastOpenStatementSql;
    }

    /**
     * Closes a still-open PDOStatement from a prior executeQuery() before starting
     * a new operation, preventing DB-Library error 20019 (results pending) and
     * detecting nested queries that truncate an active fetch loop.
     */
    private function closePendingCursorIfAny(string $nextOperation, ?string $nextSql = null): void
    {
        if ($this->lastOpenStatement === null) {
            return;
        }

        $stmt = $this->lastOpenStatement->get();
        $openSql = $this->lastOpenStatementSql;
        $this->lastOpenStatement = null;
        $this->lastOpenStatementSql = null;

        if (!$stmt instanceof \PDOStatement) {
            return;
        }

        if ($stmt instanceof CursorTrackingStatement && !$stmt->isCursorOpen()) {
            return;
        }

        $wasReading = $stmt instanceof CursorTrackingStatement && $stmt->isReading();

        try {
            $stmt->closeCursor();
        } catch (\Throwable) {
            // Best-effort cursor release
        }

        if ($this->instrumentation instanceof OrmCursorInstrumentationInterface) {
            $this->instrumentation->onPendingCursorClosed($openSql ?? '', $nextOperation, $wasReading);
        }

        if ($nextOperation === 'executeQuery' && $wasReading) {
            $this->logger?->error('Nested executeQuery() truncated an active cursor on connection "{dbname}": {open_sql} -> {new_sql}', [
                'dbname' => $this->config['dbname'],
                'open_sql' => $openSql,
                'new_sql' => $nextSql,
            ]);

            if ($this->strictCursors) {
                throw new NestedQueryException(
                    sprintf(
                        'Nested executeQuery() on connection "%s" truncated an active cursor ("%s") before executing "%s". Read all rows with fetchAllAssociative() before starting a nested query.',
                        $this->config['dbname'],
                        mb_substr((string) $openSql, 0, 120),
                        mb_substr((string) $nextSql, 0, 120),
                    ),
                    $nextSql,
                    $openSql,
                );
            }

            return;
        }

        $this->logger?->warning('Closing pending cursor before {operation}: {sql}', [
            'operation' => $nextOperation,
            'sql' => $openSql,
        ]);
    }

    private function notifyRowsFetched(string $sql, int $rowCount, float $totalTimeMs): void
    {
        if ($this->instrumentation instanceof OrmCursorInstrumentationInterface) {
            $this->instrumentation->onQueryRowsFetched($sql, $this->config['dbname'], $rowCount, $totalTimeMs);
        }
    }

    private function notifyQueryError(string $sql, array $params, float $timeMs, \Throwable $error): void
    {
        if ($this->instrumentation instanceof OrmQueryErrorInstrumentationInterface) {
            $this->instrumentation->onQueryError($sql, $params, $this->config['dbname'], $timeMs, $error);
        }
    }

    private function handlePdoException(\PDOException $e, ?string $failedSql = null): never
    {
        $sqlState = $e->getCode();

        if (in_array((string) $sqlState, self::CONNECTION_LOST_CODES, true) || $this->isConnectionLostMessage($e->getMessage())) {
            $this->connection = null;
            $this->inTransaction = false;
            $this->stmtCache = [];

            throw new ConnectionLostException(
                'Connection to Sybase ASE was lost: ' . $e->getMessage(),
                0,
                $e,
                is_string($sqlState) ? $sqlState : null,
            );
        }

        if ($this->isResultsPendingError($e)) {
            $openSql = $this->lastOpenStatementSql;
            $details = sprintf(
                'Pending unread results on connection "%s": read all rows or call closeCursor() before executing "%s".',
                $this->config['dbname'],
                $failedSql ?? 'next operation',
            );
            if ($openSql !== null) {
                $details .= sprintf(' Previous open query: "%s".', mb_substr($openSql, 0, 120));
            }

            throw new ResultsPendingException($details, $failedSql, $openSql, $e);
        }

        // Para errores no relacionados con la conexión (syntax error, constraint violation, etc.)
        throw new PersistenceException(
            'Database operation failed: ' . $e->getMessage(),
            0,
            $e,
        );
    }

    private function isResultsPendingError(\PDOException $e): bool
    {
        if ((string) $e->getCode() === '20019') {
            return true;
        }

        if (isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 20019) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, '20019') || str_contains($message, 'results pending');
    }

    private function isConnectionLostMessage(string $message): bool
    {
        $patterns = [
            'server has gone away',
            'lost connection',
            'connection reset',
            'broken pipe',
            'connection timed out',
            'no connection to the server',
        ];

        $lower = strtolower($message);
        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if a PDOException indicates a deadlock.
     * Sybase ASE deadlock messages typically contain "deadlock" or error 1205.
     */
    public static function isDeadlock(\PDOException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'deadlock')
            || str_contains($message, 'error 1205')
            || str_contains($message, 'chosen as the deadlock victim');
    }

    /**
     * Factory method for PDO creation — allows overriding in tests.
     */
    protected function createPdo(string $dsn, string $username, string $password, array $options): \PDO
    {
        return new \PDO($dsn, $username, $password, $options);
    }

    public function ping(): bool
    {
        try {
            $this->getRawConnection()->exec('SELECT 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Forces a reconnection by closing the current connection.
     * The next call to getConnection() will establish a new connection.
     */
    public function reconnect(): void
    {
        $this->connection = null;
        $this->stmtCache = [];
        $this->inTransaction = false;
        $this->savepointStack = [];
        $this->savepointCounter = 0;
    }

    /**
     * Gets or creates a cached prepared statement with LRU eviction.
     */
    private function getCachedStatement(\PDO $pdo, string $sql): \PDOStatement
    {
        if (isset($this->stmtCache[$sql])) {
            // Move to end (most recently used) by re-inserting
            $stmt = $this->stmtCache[$sql];
            unset($this->stmtCache[$sql]);
            $this->stmtCache[$sql] = $stmt;

            return $stmt;
        }

        $stmt = $pdo->prepare($sql);

        // Evict oldest entry if cache is full
        if (count($this->stmtCache) >= self::STMT_CACHE_MAX_SIZE) {
            $oldestKey = array_key_first($this->stmtCache);
            if ($oldestKey !== null) {
                unset($this->stmtCache[$oldestKey]);
            }
        }

        $this->stmtCache[$sql] = $stmt;

        return $stmt;
    }

    public function getServerVersion(): string
    {
        $pdo = $this->getRawConnection();
        $stmt = $this->getCachedStatement($pdo, 'SELECT @@version');
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_NUM);
        $stmt->closeCursor();

        return is_array($row) ? ($row[0] ?? 'unknown') : 'unknown';
    }

    /**
     * Returns the query execution plan using Sybase ASE's SHOWPLAN.
     *
     * @param string $sql The SQL query to explain
     * @param array $params Query parameters (not used in execution)
     * @return array<int, array{step: int, description: string}> Plan steps
     */
    public function explain(string $sql, array $params = []): array
    {
        if ($this->readOnly) {
            $this->assertReadOnlySql($sql);
        }

        $pdo = $this->getRawConnection();

        try {
            $pdo->exec('SET SHOWPLAN ON');
            $pdo->exec('SET NOEXEC ON');

            $stmt = $pdo->prepare($sql);
            $stmt->execute();

            $plans = [];
            $step = 0;

            // SHOWPLAN output comes as result messages
            do {
                $row = $stmt->fetch(\PDO::FETCH_NUM);
                if ($row !== false && isset($row[0])) {
                    $plans[] = ['step' => ++$step, 'description' => trim((string) $row[0])];
                }
            } while ($row !== false);

            $stmt->closeCursor();

            // If no rows from the statement, try fetching messages via exec
            if (empty($plans)) {
                // Some dblib drivers return SHOWPLAN as informational messages
                $plans[] = ['step' => 1, 'description' => '(Plan output may require server-side message capture)'];
            }

            return $plans;
        } finally {
            $pdo->exec('SET SHOWPLAN OFF');
            $pdo->exec('SET NOEXEC OFF');
        }
    }

    /**
     * Returns the current database name from the configuration.
     */
    public function getDatabaseName(): string
    {
        return $this->config['dbname'] ?? '';
    }

    /**
     * Returns the configured host.
     */
    public function getHost(): string
    {
        return $this->config['host'] ?? 'localhost';
    }

    /**
     * Returns the configured port.
     */
    public function getPort(): int
    {
        return (int) ($this->config['port'] ?? 5000);
    }

    /**
     * Returns true if this connection is configured as read-only.
     * Read-only connections reject executeStatement(), beginTransaction(),
     * and non-SELECT SQL passed to executeQuery().
     */
    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /**
     * Attaches a HookDispatcher to emit StatementExecutedEvent on write statements.
     */
    public function setHookDispatcher(?HookDispatcher $hookDispatcher): void
    {
        $this->hookDispatcher = $hookDispatcher;
    }

    /**
     * Ensures that a query executed on a read-only connection is strictly a read-only SELECT/WITH statement.
     *
     * @throws PersistenceException When a write, DDL, procedural, or multi-statement write SQL is detected.
     */
    private function assertReadOnlySql(string $sql): void
    {
        // Strip SQL comments, string literals, and bracketed identifiers so data/names do not affect analysis
        $stripped = preg_replace(
            '/--[^\r\n]*|\/\*[\s\S]*?\*\/|\'(?:\'\'|[^\'])*\'|"(?:""|[^"])*"|\[[^\]]*\]/',
            ' ',
            $sql,
        ) ?? $sql;

        $isReadPrefix = preg_match('/^\s*\(*\s*(SELECT|WITH)\b/i', $stripped) === 1;
        $hasForbiddenKeyword = preg_match(
            '/\b(INSERT|UPDATE|DELETE|MERGE|DROP|ALTER|CREATE|TRUNCATE|EXEC|EXECUTE|GRANT|REVOKE|INTO|WRITETEXT|UPDATETEXT|BULK|SET|DECLARE|BEGIN|COMMIT|ROLLBACK|SAVE|DBCC|USE|WAITFOR|SHUTDOWN|KILL)\b/i',
            $stripped,
        ) === 1;

        if (!$isReadPrefix || $hasForbiddenKeyword) {
            throw new PersistenceException(sprintf(
                'Cannot execute write or non-SELECT operation on read-only connection "%s": %s',
                $this->config['dbname'],
                mb_substr(trim($sql), 0, 80),
            ));
        }
    }

    /**
     * Returns the connection configuration for inspection (password is masked).
     *
     * @return array<string, mixed>
     */
    public function getConfigSafe(): array
    {
        $safe = $this->config;
        $safe['password'] = '***';
        $safe['read_only'] = $this->readOnly;
        $safe['strict_cursors'] = $this->strictCursors;

        return $safe;
    }
}
