<?php

declare(strict_types=1);

namespace SybaseORM\Connection;

/**
 * PDOStatement subclass that tracks whether its cursor is still open
 * and whether rows have started being read.
 *
 * Prevents false-positive "pending cursor" warnings when closeCursor()
 * or end-of-stream fetch() has already occurred, and enables detecting
 * nested queries that would truncate an active fetch loop under pdo_dblib.
 */
class CursorTrackingStatement extends \PDOStatement
{
    private bool $cursorOpen = false;
    private bool $reading = false;

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        $this->cursorOpen = $result;
        $this->reading = false;

        return $result;
    }

    public function fetch(
        int $mode = \PDO::FETCH_DEFAULT,
        int $cursorOrientation = \PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0,
    ): mixed {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if ($row === false) {
            $this->cursorOpen = false;
            $this->reading = false;
        } else {
            $this->reading = true;
        }

        return $row;
    }

    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        $this->cursorOpen = false;
        $this->reading = false;

        return $rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $val = parent::fetchColumn($column);
        if ($val === false) {
            $this->cursorOpen = false;
            $this->reading = false;
        } else {
            $this->reading = true;
        }

        return $val;
    }

    public function fetchObject(?string $class = \stdClass::class, array $constructorArgs = []): object|false
    {
        $obj = parent::fetchObject($class, $constructorArgs);
        if ($obj === false) {
            $this->cursorOpen = false;
            $this->reading = false;
        } else {
            $this->reading = true;
        }

        return $obj;
    }

    public function closeCursor(): bool
    {
        $this->cursorOpen = false;
        $this->reading = false;

        return parent::closeCursor();
    }

    public function isCursorOpen(): bool
    {
        return $this->cursorOpen;
    }

    public function isReading(): bool
    {
        return $this->cursorOpen && $this->reading;
    }
}
