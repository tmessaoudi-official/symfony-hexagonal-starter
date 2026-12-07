<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Port\AdminPromotionLock;
use Doctrine\DBAL\Connection;

/**
 * AdminPromotionLock as a PostgreSQL transaction-level advisory lock.
 *
 * WHY pg_advisory_xact_lock: PostgreSQL releases it at the end of the transaction that took it, never earlier, which
 * is the port's contract: the command bus's doctrine_transaction middleware commits after the handler returns. A
 * Symfony Lock (LOCK_DSN=flock) is host-local and released by the handler itself, before that commit.
 *
 * WHY no row lock (SELECT ... FOR UPDATE): the cap is a COUNT over other users; locking rows that exist cannot stop
 * another promotion from creating the sixth Admin.
 *
 * Requires READ COMMITTED (PostgreSQL's default): each statement after the lock sees what the previous holder
 * committed. Under REPEATABLE READ the snapshot would be taken by the lock statement itself, so the count read after
 * the wait would be stale. tests/Integration/Concurrency/AdminPromotionRaceTest proves the behaviour on the real
 * database.
 */
final readonly class PostgresAdminPromotionLock implements AdminPromotionLock
{
    /** Any constant shared by every process; below 2^31 so pg_locks shows it as classid 0, objid KEY. */
    public const int KEY = 7_340_001;

    public function __construct(private Connection $connection)
    {
    }

    public function acquire(): void
    {
        if (!$this->connection->isTransactionActive()) {
            // In autocommit mode the lock would be released when this statement ends: a lock that protects nothing.
            throw new \LogicException('The admin promotion lock needs an open transaction: it is held until that transaction ends.');
        }

        $this->connection->executeQuery('SELECT pg_advisory_xact_lock(:key)', ['key' => self::KEY]);
    }
}
