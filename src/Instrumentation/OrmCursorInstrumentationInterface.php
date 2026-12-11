<?php

declare(strict_types=1);

namespace SybaseORM\Instrumentation;

/**
 * Optional instrumentation extension for tracking pending cursor closures
 * and full read-duration + row-count metrics.
 */
interface OrmCursorInstrumentationInterface extends OrmInstrumentationInterface
{
    /**
     * Called when an unclosed cursor from a prior executeQuery() is automatically closed
     * before a subsequent operation.
     */
    public function onPendingCursorClosed(string $openSql, string $nextOperation, bool $wasReading): void;

    /**
     * Called after a fetch helper finishes reading rows and closes the cursor.
     */
    public function onQueryRowsFetched(string $sql, string $connection, int $rowCount, float $totalTimeMs): void;
}
