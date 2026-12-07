<?php

declare(strict_types=1);

namespace App\Tests\Integration\Concurrency;

use App\Domain\Model\Email;
use App\Domain\Model\User;
use App\Domain\Model\UserId;
use App\Domain\Model\UserName;
use App\Domain\Model\UserRole;
use App\Domain\Model\UserStatus;
use App\Domain\Repository\UserRepository;
use App\Tests\Support\PromotionRace;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Two processes promote at the same moment, through the real command bus, against the real database (A2).
 *
 * WHY outside DAMA: each child process commits for real, and rows seeded inside DAMA's transaction would be
 * invisible to them. So this test seeds and deletes with real commits, on FIXED ids, and refuses to run on any
 * database whose name does not end in _test.
 *
 * WHY the hold side waits for a waiter: a round only proves the lock when the plain side was seen WAITING for it
 * (pg_locks) while the hold side had promoted and not yet committed; "waiter=no" means no race happened.
 */
#[SkipDatabaseRollback]
final class AdminPromotionRaceTest extends KernelTestCase
{
    private const int ROUNDS = 20;

    private Connection $db;
    private EntityManagerInterface $em;
    private UserRepository $users;
    private string $database;
    private bool $onTestDatabase = false; // tearDown runs even when setUp failed: never clean up a database the guard refused

    protected function setUp(): void
    {
        $db = self::getContainer()->get('doctrine.dbal.default_connection');
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(Connection::class, $db);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertInstanceOf(UserRepository::class, $users);
        [$this->db, $this->em, $this->users] = [$db, $em, $users];

        $this->database = (string) $this->db->fetchOne('SELECT current_database()');
        self::assertStringEndsWith('_test', $this->database, 'This test commits for real: it runs only on a test database.');
        $this->onTestDatabase = true;

        $this->deleteSeeded(); // a killed run never reached tearDown
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM users'), 'The users table must start empty.');
    }

    protected function tearDown(): void
    {
        if ($this->onTestDatabase) {
            $this->deleteSeeded();
        }
        parent::tearDown();
    }

    #[Test]
    public function itLetsOnlyOneOfTwoConcurrentPromotionsTakeTheLastAdminSeat(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            foreach ([1, 2, 3, 4] as $n) {
                $this->seed($n, UserRole::Admin);
            }
            $this->seed(5, UserRole::Moderator);
            $this->seed(6, UserRole::Moderator);

            $results = PromotionRace::run($this->databaseUrl(), ['hold', $this->id(5), 'admin'], ['plain', $this->id(6), 'admin']);

            self::assertSame(
                ["ok|waiter=yes|db={$this->database}", "refused:The maximum number of Admins (5) has been reached.|db={$this->database}"],
                $results,
                "round $round: one promotion takes the fifth seat, the other waits for the lock, then reads 5 Admins. Got: ".implode(' / ', $results),
            );
            $this->em->clear();
            self::assertSame(5, $this->users->countByRole(UserRole::Admin), "round $round: the Admin cap was broken");
            self::assertSame(1, $this->promotedEvents(), "round $round: one promotion, one UserPromoted in the outbox");
            $this->deleteSeeded();
        }
    }

    #[Test]
    public function itPromotesAUserOnlyOnceWhenTwoPromotionsOfThatUserRace(): void
    {
        // Regular -> Moderator with no Admin anywhere: no cap can refuse the second promotion, only the lock taken
        // BEFORE the load (the second one then loads a Moderator and is refused as not sequential).
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->seed(5, UserRole::Regular);

            $results = PromotionRace::run($this->databaseUrl(), ['hold', $this->id(5), 'moderator'], ['plain', $this->id(5), 'moderator']);

            self::assertSame(
                ["ok|waiter=yes|db={$this->database}", "refused:Cannot promote from Moderator to Moderator — role progression must be sequential.|db={$this->database}"],
                $results,
                "round $round: the second promotion must wait, then load the Moderator the first one saved. Got: ".implode(' / ', $results),
            );
            $this->em->clear();
            self::assertSame(UserRole::Moderator, $this->users->getById(UserId::fromString($this->id(5)))->role(), "round $round");
            self::assertSame(1, $this->promotedEvents(), "round $round: the user was promoted once, so one UserPromoted in the outbox");
            $this->deleteSeeded();
        }
    }

    private function id(int $n): string
    {
        return sprintf('00000000-0000-4000-a000-%012d', $n);
    }

    /** The URL this kernel connected with, read in the order Symfony resolves %env()%: $_ENV, $_SERVER, getenv(). */
    private function databaseUrl(): string
    {
        $url = $_ENV['DATABASE_URL'] ?? $_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL');
        self::assertIsString($url);

        return $url;
    }

    private function seed(int $n, UserRole $role): void
    {
        $createdAt = new \DateTimeImmutable('-200 days'); // old enough for every promotion
        $this->users->save(User::reconstitute(
            id: UserId::fromString($this->id($n)),
            email: Email::fromString("race-{$n}@example.com"),
            name: UserName::fromString('Race Candidate'),
            status: UserStatus::Active,
            role: $role,
            createdAt: $createdAt,
            updatedAt: $createdAt,
        ));
        $this->em->clear();
    }

    /** The committed outbox rows: each promotion writes its UserPromoted there, in its own transaction. */
    private function promotedEvents(): int
    {
        return (int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'outbox'");
    }

    private function deleteSeeded(): void
    {
        $this->db->executeStatement('DELETE FROM messenger_messages'); // only promotions write here: seeding saves without events
        $this->db->executeStatement(
            'DELETE FROM users WHERE id IN (:ids)',
            ['ids' => array_map($this->id(...), range(1, 6))],
            ['ids' => ArrayParameterType::STRING],
        );
        $this->em->clear();
    }
}
