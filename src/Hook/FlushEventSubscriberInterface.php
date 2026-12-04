<?php

declare(strict_types=1);

namespace SybaseORM\Hook;

/**
 * Interface for subscribers that react to flush-level outcomes (PostFlush / OnRollback).
 */
interface FlushEventSubscriberInterface
{
    /**
     * Called after UnitOfWork::commit() completes (after DB COMMIT when ownTransaction is true).
     */
    public function onPostFlush(FlushEvent $event): void;

    /**
     * Called when UnitOfWork::commit() fails and rolls back.
     */
    public function onRollback(FlushEvent $event): void;
}
