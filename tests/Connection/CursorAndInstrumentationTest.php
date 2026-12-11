<?php

declare(strict_types=1);

namespace SybaseORM\Tests\Connection;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SybaseORM\Connection\ConnectionManager;
use SybaseORM\Connection\ConnectionManagerInterface;
use SybaseORM\Connection\ConnectionUrlParser;
use SybaseORM\Connection\CursorTrackingStatement;
use SybaseORM\Connection\DelegatingConnectionManagerTrait;
use SybaseORM\Connection\RetryConnectionManager;
use SybaseORM\Exception\NestedQueryException;
use SybaseORM\Exception\ResultsPendingException;
use SybaseORM\Instrumentation\InstrumentationCollector;

final class CursorAndInstrumentationTest extends TestCase
{
    public function testFetchHelpersAlwaysCloseCursorAndRecordTotalTime(): void
    {
        $stmt = $this->createMock(\PDOStatement::class);
        $stmt->expects($this->exactly(3))->method('execute')->willReturn(true);
        $stmt->expects($this->once())->method('fetch')->with(\PDO::FETCH_ASSOC)->willReturn(['id' => 1, 'name' => 'Ana']);
        $stmt->expects($this->once())->method('fetchAll')->with(\PDO::FETCH_ASSOC)->willReturn([['id' => 1], ['id' => 2]]);
        $stmt->expects($this->once())->method('fetchColumn')->willReturn(42);
        $stmt->expects($this->exactly(3))->method('closeCursor')->willReturn(true);

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($stmt);

        $collector = new InstrumentationCollector();
        $cm = $this->createConnectionManagerWithPdo($pdo, $collector);

        $this->assertSame(['id' => 1, 'name' => 'Ana'], $cm->fetchAssociative('SELECT id, name FROM users'));
        $this->assertSame([['id' => 1], ['id' => 2]], $cm->fetchAllAssociative('SELECT id FROM users'));
        $this->assertSame(42, $cm->fetchOne('SELECT COUNT(*) FROM users'));

        $this->assertSame(3, $collector->getQueryCount());
        foreach ($collector->getQueries() as $query) {
            $this->assertNotNull($query['time_ms']);
        }
    }

    public function testIterateAssociativeClosesCursorOnEarlyBreak(): void
    {
        $stmt = $this->createMock(\PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturnOnConsecutiveCalls(['id' => 1], ['id' => 2]);
        $stmt->expects($this->once())->method('closeCursor')->willReturn(true);

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($stmt);

        $cm = $this->createConnectionManagerWithPdo($pdo);

        foreach ($cm->iterateAssociative('SELECT id FROM users') as $row) {
            $this->assertSame(1, $row['id']);
            break;
        }
    }

    public function testPendingCursorGuardClosesOpenStatementAndLogsWarning(): void
    {
        $stmt = $this->createMock(\PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->expects($this->once())->method('closeCursor')->willReturn(true);

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($stmt);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Closing pending cursor before {operation}: {sql}',
                $this->callback(fn(array $ctx): bool => $ctx['operation'] === 'beginTransaction' && $ctx['sql'] === 'SELECT * FROM plaza'),
            );

        $cm = $this->createConnectionManagerWithPdo($pdo, logger: $logger);

        // Keep $openStmt in scope so WeakReference remains alive
        $openStmt = $cm->executeQuery('SELECT * FROM plaza');
        $this->assertSame('SELECT * FROM plaza', $cm->getLastOpenStatementSql());

        $cm->beginTransaction();
        $this->assertNull($cm->getLastOpenStatementSql());
        unset($openStmt);
    }

    public function testHandlePdoExceptionThrowsResultsPendingExceptionOn20019(): void
    {
        $pdoException = new \PDOException('SQLSTATE[HY000]: General error: 20019 Changed database context to \'aabdd02\'. [20019] (severity 7)');
        $pdoException->errorInfo = ['HY000', 20019, 'Attempt to initiate a new Adaptive Server operation with results pending'];

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('beginTransaction')->willThrowException($pdoException);

        $collector = new InstrumentationCollector();
        $cm = $this->createConnectionManagerWithPdo($pdo, $collector);

        try {
            $cm->beginTransaction();
            $this->fail('Expected ResultsPendingException');
        } catch (ResultsPendingException $e) {
            $this->assertStringContainsString('Pending unread results on connection "test_db"', $e->getMessage());
            $this->assertStringContainsString('closeCursor()', $e->getMessage());
            $this->assertSame('BEGIN TRANSACTION', $e->failedSql);
            $this->assertSame($pdoException, $e->getPrevious());
        }

        $this->assertSame(1, $collector->getErrorCount());
        $errors = $collector->getErrors();
        $this->assertSame('BEGIN TRANSACTION', $errors[0]['sql']);
        $this->assertSame(\PDOException::class, $errors[0]['exception_class']);
        $this->assertSame(1, $collector->getStats()['error_count']);

        $collector->reset();
        $this->assertSame(0, $collector->getErrorCount());
    }

    public function testInstrumentationCollectorRecordsFailedExecuteQuery(): void
    {
        $stmt = $this->createMock(\PDOStatement::class);
        $stmt->method('execute')->willThrowException(new \PDOException('Invalid column name'));

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($stmt);

        $collector = new InstrumentationCollector();
        $cm = $this->createConnectionManagerWithPdo($pdo, $collector);

        try {
            $cm->executeQuery('SELECT bad_col FROM users');
            $this->fail('Expected PersistenceException');
        } catch (\Throwable) {
            // expected
        }

        $this->assertSame(1, $collector->getQueryCount());
        $this->assertNotNull($collector->getQueries()[0]['time_ms']);
        $this->assertSame(1, $collector->getErrorCount());
        $this->assertSame('SELECT bad_col FROM users', $collector->getErrors()[0]['sql']);
    }

    public function testRetryConnectionManagerDelegatesFetchHelpers(): void
    {
        $stmt = $this->createMock(\PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(['id' => 9]);
        $stmt->method('closeCursor')->willReturn(true);

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($stmt);

        $inner = $this->createConnectionManagerWithPdo($pdo);
        $retry = new RetryConnectionManager($inner);

        $this->assertSame(['id' => 9], $retry->fetchAssociative('SELECT id FROM users'));
    }

    public function testClosedCursorDoesNotEmitFalsePositiveWarning(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_STATEMENT_CLASS => [CursorTrackingStatement::class],
        ]);
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO items VALUES (1), (2)');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $logger->expects($this->never())->method('error');

        $collector = new InstrumentationCollector();
        $cm = $this->createConnectionManagerWithPdo($pdo, $collector, $logger);

        // 1. Partial read + explicit closeCursor() while variable stays in scope
        $stmt = $cm->executeQuery('SELECT id FROM items ORDER BY id');
        $this->assertInstanceOf(CursorTrackingStatement::class, $stmt);
        $this->assertSame(['id' => 1], $stmt->fetch(\PDO::FETCH_ASSOC));
        $stmt->closeCursor();

        $this->assertNull($cm->getLastOpenStatementSql());
        $cm->beginTransaction();
        $cm->rollback();

        // 2. Full read to EOF (fetch returns false)
        $stmt2 = $cm->executeQuery('SELECT id FROM items ORDER BY id');
        while ($stmt2->fetch(\PDO::FETCH_ASSOC)) {
        }
        $this->assertNull($cm->getLastOpenStatementSql());
        $cm->beginTransaction();
        $cm->rollback();

        $this->assertSame([], $collector->getPendingCursorsClosed());
        unset($stmt, $stmt2);
    }

    public function testNestedExecuteQueryLogsErrorAndThrowsInStrictMode(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_STATEMENT_CLASS => [CursorTrackingStatement::class],
        ]);
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO items VALUES (1), (2), (3)');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $logger->expects($this->never())->method('warning');

        $collector = new InstrumentationCollector();
        $cm = $this->createConnectionManagerWithPdo($pdo, $collector, $logger, strictCursors: false);

        $outer = $cm->executeQuery('SELECT id FROM items ORDER BY id');
        $this->assertSame(['id' => 1], $outer->fetch(\PDO::FETCH_ASSOC));

        $inner = $cm->executeQuery('SELECT 1 AS uno');
        $inner->closeCursor();

        $closed = $collector->getPendingCursorsClosed();
        $this->assertCount(1, $closed);
        $this->assertTrue($closed[0]['was_reading']);
        $this->assertSame('executeQuery', $closed[0]['next_operation']);

        // Strict mode throws NestedQueryException
        $cmStrict = $this->createConnectionManagerWithPdo($pdo, strictCursors: true);
        $outer2 = $cmStrict->executeQuery('SELECT id FROM items ORDER BY id');
        $this->assertSame(['id' => 1], $outer2->fetch(\PDO::FETCH_ASSOC));

        $this->expectException(NestedQueryException::class);
        $this->expectExceptionMessage('truncated an active cursor');

        $cmStrict->executeQuery('SELECT 1 AS uno');
    }

    public function testFetchAllAssociativeRecordsRowCountInCollector(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_STATEMENT_CLASS => [CursorTrackingStatement::class],
        ]);
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO items VALUES (1), (2), (3)');

        $collector = new InstrumentationCollector();
        $cm = $this->createConnectionManagerWithPdo($pdo, $collector);

        $rows = $cm->fetchAllAssociative('SELECT id FROM items');
        $this->assertCount(3, $rows);
        $this->assertSame(3, $collector->getQueries()[0]['row_count'] ?? null);
    }

    public function testConnectionUrlParserParsesAndBuildsStrictCursors(): void
    {
        $parsed = ConnectionUrlParser::parse('sybase://sa:secret@localhost:5000/aabdd02?read_only=true&strict_cursors=true');
        $this->assertTrue($parsed['read_only']);
        $this->assertTrue($parsed['strict_cursors']);

        $cm = new ConnectionManager($parsed);
        $this->assertTrue($cm->getConfigSafe()['strict_cursors']);

        $url = ConnectionUrlParser::build($parsed);
        $this->assertStringContainsString('read_only=true', $url);
        $this->assertStringContainsString('strict_cursors=true', $url);

        $defaultParsed = ConnectionUrlParser::parse('sybase://sa:secret@localhost:5000/aabdd02');
        $this->assertFalse($defaultParsed['strict_cursors']);
    }

    public function testDelegatingConnectionManagerTraitForwardsFetchMethods(): void
    {
        $inner = $this->createMock(ConnectionManagerInterface::class);
        $inner->expects($this->once())->method('fetchAssociative')->with('SELECT 1', [])->willReturn(['uno' => 1]);
        $inner->expects($this->once())->method('fetchOne')->with('SELECT 1', [])->willReturn(1);

        $decorator = new class ($inner) implements ConnectionManagerInterface {
            use DelegatingConnectionManagerTrait;

            public function __construct(private readonly ConnectionManagerInterface $inner) {}

            protected function getWrappedConnection(): ConnectionManagerInterface
            {
                return $this->inner;
            }
        };

        $this->assertSame(['uno' => 1], $decorator->fetchAssociative('SELECT 1'));
        $this->assertSame(1, $decorator->fetchOne('SELECT 1'));
    }

    private function createConnectionManagerWithPdo(
        \PDO $pdo,
        ?InstrumentationCollector $collector = null,
        ?LoggerInterface $logger = null,
        bool $strictCursors = false,
    ): ConnectionManager {
        $cm = new ConnectionManager(
            ['dbname' => 'test_db', 'charset_conversion' => false, 'strict_cursors' => $strictCursors],
            $logger,
            $collector,
        );

        $prop = new \ReflectionProperty(ConnectionManager::class, 'connection');
        $prop->setValue($cm, $pdo);

        return $cm;
    }
}
