<?php

declare(strict_types=1);

namespace App\Tests\Integration\Messaging;

use App\Application\Command\CreateUser\CreateUserCommand;
use App\Application\Command\PromoteUser\PromoteUserCommand;
use App\Domain\Event\UserCreated;
use App\Domain\Event\UserPromoted;
use App\Domain\Model\Email;
use App\Domain\Model\User;
use App\Domain\Model\UserId;
use App\Domain\Model\UserName;
use App\Domain\Model\UserRole;
use App\Domain\Model\UserStatus;
use App\Domain\Repository\UserRepository;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * The domain events travel through a transactional outbox (A3): the event row is written by the SAME database
 * transaction as the change that raised it, so a committed change always has its event and a rolled-back change never
 * does. A worker then delivers the rows.
 *
 * WHY outside DAMA: the claims are about commit and rollback, which DAMA's wrapping transaction would hide. So this
 * test commits for real, refuses any database whose name does not end in _test, and cleans up its fixed emails and
 * ids and the messenger_messages table, in setUp (a killed run) and tearDown (only once the guards passed).
 */
#[SkipDatabaseRollback]
final class OutboxTest extends KernelTestCase
{
    private const array EMAILS = ['outbox-1@example.com', 'outbox-2@example.com', 'outbox-3@example.com'];
    private const string PROMOTED_ID = '00000000-0000-4000-b000-000000000001';

    private Connection $db;
    private EntityManagerInterface $em;
    private MessageBusInterface $commandBus;
    private bool $safeToClean = false; // tearDown runs even when setUp failed: never clean up what the guards refused

    protected function setUp(): void
    {
        $db = self::getContainer()->get('doctrine.dbal.default_connection');
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $commandBus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(Connection::class, $db);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertInstanceOf(MessageBusInterface::class, $commandBus);
        [$this->db, $this->em, $this->commandBus] = [$db, $em, $commandBus];

        self::assertStringEndsWith('_test', (string) $this->db->fetchOne('SELECT current_database()'), 'This test commits for real: it runs only on a test database.');
        self::assertTrue($this->db->createSchemaManager()->tablesExist(['messenger_messages']), 'No outbox table: the messenger_messages migration is missing.');
        $this->safeToClean = true;

        $this->clean();
        self::assertSame(0, $this->outboxRows($this->db), 'The outbox must start empty.');
    }

    protected function tearDown(): void
    {
        if ($this->safeToClean) {
            $this->clean();
        }
        parent::tearDown();
    }

    #[Test]
    public function itWritesOneUserCreatedRowWhenACreationCommits(): void
    {
        $this->commandBus->dispatch(new CreateUserCommand(email: self::EMAILS[0], name: 'Outbox One'));

        self::assertSame([UserCreated::class], $this->queuedEventClasses());
    }

    #[Test]
    public function itWritesTheEventInTheSameTransactionAsTheUser(): void
    {
        $other = DriverManager::getConnection($this->db->getParams());

        $this->db->beginTransaction();
        try {
            $this->commandBus->dispatch(new CreateUserCommand(email: self::EMAILS[1], name: 'Outbox Two'));

            self::assertSame(1, $this->outboxRows($this->db), 'the event was not written by this transaction');
            self::assertSame(0, $this->outboxRows($other), 'the event was visible before its transaction committed: a dual write');
        } finally {
            $this->db->rollBack();
        }

        self::assertSame(0, $this->outboxRows($this->db), 'a rolled-back creation left its event behind');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM users WHERE email = ?', [self::EMAILS[1]]));
        $other->close();
    }

    #[Test]
    public function itWritesOneUserPromotedRowWhenAPromotionCommits(): void
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $createdAt = new \DateTimeImmutable('-60 days');
        $users->save(User::reconstitute(
            id: UserId::fromString(self::PROMOTED_ID),
            email: Email::fromString(self::EMAILS[2]),
            name: UserName::fromString('Outbox Three'),
            status: UserStatus::Active,
            role: UserRole::Regular,
            createdAt: $createdAt,
            updatedAt: $createdAt,
        ));
        $this->em->clear();

        $this->commandBus->dispatch(new PromoteUserCommand(userId: self::PROMOTED_ID, targetRole: UserRole::Moderator->value));

        self::assertSame([UserPromoted::class], $this->queuedEventClasses());
    }

    #[Test]
    public function aWorkerDeliversTheRowAndTheWelcomeEmailIsSent(): void
    {
        $this->commandBus->dispatch(new CreateUserCommand(email: self::EMAILS[0], name: 'Outbox One'));
        self::assertSame(1, $this->outboxRows($this->db));
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        $consume = new CommandTester(new Application($kernel)->find('messenger:consume'));
        // '--no-reset' => null is the bare CLI flag: never reset. The option takes an optional interval, so `true` would
        // read as 1 (reset after every message) and clear the mailer's message log before the assertion.
        $consume->execute(['receivers' => ['outbox'], '--limit' => 1, '--time-limit' => 5, '--no-reset' => null]);

        self::assertSame(0, $consume->getStatusCode(), $consume->getDisplay());
        self::assertEmailCount(1, null, 'outbox rows after the worker: '.$this->outboxRows($this->db).'; worker output: '.$consume->getDisplay());
        self::assertSame(0, $this->outboxRows($this->db), 'the delivered row is still in the outbox');
    }

    #[Test]
    public function aWorkerAcknowledgesAUserPromotedThatNoHandlerListensTo(): void
    {
        // UserPromoted has no handler yet (the event bus allows that): the worker must acknowledge it, not retry it
        // three times into the failed queue.
        $this->itWritesOneUserPromotedRowWhenAPromotionCommits();
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        $consume = new CommandTester(new Application($kernel)->find('messenger:consume'));
        $consume->execute(['receivers' => ['outbox'], '--limit' => 1, '--time-limit' => 5]);

        self::assertSame(0, $consume->getStatusCode(), $consume->getDisplay());
        self::assertSame([], $this->db->fetchFirstColumn('SELECT queue_name FROM messenger_messages'), 'the event was not acknowledged');
    }

    #[Test]
    public function anyClassInTheDomainEventNamespaceGoesToTheOutboxWithoutItsOwnRoutingLine(): void
    {
        // A new domain event must not skip the outbox because nobody added a routing line for it: messenger.yaml
        // routes the namespace. The probe is declared at run time because a class file in App\Domain\Event cannot
        // live under tests/ (PSR-4 maps tests/ to App\Tests) and must not live in src/.
        $probe = 'App\\Domain\\Event\\OutboxRoutingProbe';
        if (!class_exists($probe, false)) {
            eval('namespace App\\Domain\\Event; final readonly class OutboxRoutingProbe {}');
        }
        $eventBus = self::getContainer()->get('event.bus');
        self::assertInstanceOf(MessageBusInterface::class, $eventBus);

        $eventBus->dispatch(new $probe()); // @phpstan-ignore class.notFound (declared by the eval above: no file may hold it)

        self::assertSame([$probe], $this->queuedEventClasses(), 'an event with no routing line of its own was not sent to the outbox');
    }

    private function outboxRows(Connection $connection): int
    {
        return (int) $connection->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'outbox'");
    }

    /** @return list<class-string> the classes of the events waiting in the outbox, decoded by the transport itself */
    private function queuedEventClasses(): array
    {
        $outbox = self::getContainer()->get('messenger.transport.outbox');
        self::assertInstanceOf(ListableReceiverInterface::class, $outbox);
        $classes = [];
        foreach ($outbox->all() as $envelope) {
            $classes[] = $envelope->getMessage()::class;
        }

        return $classes;
    }

    private function clean(): void
    {
        $this->db->executeStatement('DELETE FROM messenger_messages');
        $this->db->executeStatement(
            'DELETE FROM users WHERE email IN (:emails) OR id = :id',
            ['emails' => self::EMAILS, 'id' => self::PROMOTED_ID],
            ['emails' => ArrayParameterType::STRING],
        );
        $this->em->clear();
    }
}
