<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence;

use App\Infrastructure\Persistence\PostgresAdminPromotionLock;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Outside DAMA on purpose: the lock must outlive the statement and end with a REAL commit, which DAMA's wrapping
 * transaction would hide. These tests write no rows.
 */
#[SkipDatabaseRollback]
final class PostgresAdminPromotionLockTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $db = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    #[Test]
    public function itRefusesToLockOutsideATransaction(): void
    {
        // In autocommit mode pg_advisory_xact_lock would be released as soon as its own statement ends: a lock that
        // protects nothing. The adapter says so instead.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('open transaction');

        new PostgresAdminPromotionLock($this->db)->acquire();
    }

    #[Test]
    public function itHoldsTheLockUntilTheTransactionCommits(): void
    {
        $other = DriverManager::getConnection($this->db->getParams());
        $otherCanLock = static fn (): bool => 1 === (int) $other->fetchOne(
            'SELECT pg_try_advisory_xact_lock(:key)::int', // in autocommit: taken and released by this one statement
            ['key' => PostgresAdminPromotionLock::KEY],
        );

        $this->db->beginTransaction();
        try {
            new PostgresAdminPromotionLock($this->db)->acquire();

            self::assertFalse($otherCanLock(), 'another session could take the lock while this transaction holds it');
        } finally {
            $this->db->commit();
        }

        self::assertTrue($otherCanLock(), 'the lock outlived the transaction that took it');
        $other->close();
    }
}
