<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Exception\UserNotFoundException;
use App\Domain\Model\Email;
use App\Domain\Model\User;
use App\Domain\Model\UserId;
use App\Domain\Model\UserName;
use App\Domain\Model\UserRole;
use App\Domain\Model\UserStatus;
use App\Domain\Repository\UserRepository;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The behaviour every UserRepository must share (Liskov): one set of cases, run against each implementation by a
 * subclass that only says how to build it. A test double that passes this contract cannot make a test pass that the
 * Doctrine adapter would fail.
 *
 * It extends KernelTestCase so the Doctrine subclass can boot the kernel; the in-memory subclass never boots it.
 * Every case starts from an EMPTY store (checked in setUp): ids are fixed literals so expected orders are written by
 * hand, not computed by the code under test.
 *
 * Not covered on purpose (the two implementations differ and the fix is a design choice, not a test):
 * - saving a second user with an email already taken: Doctrine throws its own UniqueConstraintViolationException,
 *   the in-memory store keeps both.
 */
abstract class UserRepositoryContract extends KernelTestCase
{
    private const string ID_1 = '00000000-0000-4000-8000-000000000001';
    private const string ID_2 = '00000000-0000-4000-8000-000000000002';
    private const string ID_3 = '00000000-0000-4000-8000-000000000003';
    private const string ID_4 = '00000000-0000-4000-8000-000000000004';
    private const string ID_5 = '00000000-0000-4000-8000-000000000005';

    private UserRepository $repository;

    abstract protected function createRepository(): UserRepository;

    protected function setUp(): void
    {
        $this->repository = $this->createRepository();
        self::assertSame([], $this->repository->findAll(), 'The contract needs an empty store to start from.');
    }

    private function user(string $id, UserRole $role = UserRole::Regular, string $email = ''): User
    {
        $createdAt = new \DateTimeImmutable('2026-01-02 03:04:05');

        return User::reconstitute(
            id: UserId::fromString($id),
            email: Email::fromString('' !== $email ? $email : 'user-'.substr($id, -1).'@example.com'),
            name: UserName::fromString('User '.substr($id, -1)),
            status: UserStatus::Active,
            role: $role,
            createdAt: $createdAt,
            updatedAt: new \DateTimeImmutable('2026-01-03 04:05:06'),
        );
    }

    /**
     * @param list<User> $users
     *
     * @return list<string>
     */
    private function ids(array $users): array
    {
        return array_map(static fn (User $u): string => $u->id()->value(), $users);
    }

    #[Test]
    public function itReturnsEveryFieldOfASavedUser(): void
    {
        $this->repository->save($this->user(self::ID_1, UserRole::Moderator, 'round@example.com'));

        $found = $this->repository->getById(UserId::fromString(self::ID_1));

        self::assertSame(self::ID_1, $found->id()->value());
        self::assertSame('round@example.com', $found->email()->value());
        self::assertSame('User 1', $found->name()->value());
        self::assertSame(UserStatus::Active, $found->status());
        self::assertSame(UserRole::Moderator, $found->role());
        self::assertSame('2026-01-02 03:04:05', $found->createdAt()->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-03 04:05:06', $found->updatedAt()->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function itThrowsTheDomainExceptionWhenGettingAnUnknownUser(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->repository->getById(UserId::fromString(self::ID_1));
    }

    #[Test]
    public function itFindsNoUserForAnUnknownId(): void
    {
        $this->repository->save($this->user(self::ID_1));

        self::assertNull($this->repository->findById(UserId::fromString(self::ID_2)));
    }

    #[Test]
    public function itFindsAUserByEmailAndTellsWhetherAnEmailIsTaken(): void
    {
        $this->repository->save($this->user(self::ID_1, email: 'taken@example.com'));

        self::assertSame(self::ID_1, $this->repository->findByEmail(Email::fromString('taken@example.com'))?->id()->value());
        self::assertNull($this->repository->findByEmail(Email::fromString('free@example.com')));
        self::assertTrue($this->repository->existsByEmail(Email::fromString('taken@example.com')));
        self::assertFalse($this->repository->existsByEmail(Email::fromString('free@example.com')));
    }

    #[Test]
    public function itUpdatesInsteadOfAddingWhenTheSameUserIsSavedTwice(): void
    {
        $user = $this->user(self::ID_1);
        $this->repository->save($user);
        $user->rename(UserName::fromString('Renamed'));

        $this->repository->save($user);

        self::assertSame([self::ID_1], $this->ids($this->repository->findAll()));
        self::assertSame('Renamed', $this->repository->getById(UserId::fromString(self::ID_1))->name()->value());
    }

    #[Test]
    public function itDoesNotStoreAChangeToALoadedUserUntilItIsSaved(): void
    {
        $this->repository->save($this->user(self::ID_1));
        $loaded = $this->repository->getById(UserId::fromString(self::ID_1));

        $loaded->rename(UserName::fromString('Not Saved'));

        self::assertSame('User 1', $this->repository->getById(UserId::fromString(self::ID_1))->name()->value());
    }

    #[Test]
    public function itHandsBackALoadedUserWithNoPendingDomainEvents(): void
    {
        // create() records UserCreated; saving without pulling it must not make every later load replay it.
        $this->repository->save(User::create(UserId::fromString(self::ID_1), Email::fromString('new@example.com'), UserName::fromString('New')));

        self::assertSame([], $this->repository->getById(UserId::fromString(self::ID_1))->pullDomainEvents());
        self::assertSame([], $this->repository->findById(UserId::fromString(self::ID_1))?->pullDomainEvents());
        self::assertSame([], $this->repository->findByEmail(Email::fromString('new@example.com'))?->pullDomainEvents());
        self::assertSame([], $this->repository->findAll()[0]->pullDomainEvents());
    }

    #[Test]
    public function itReturnsEverySavedUserOnceFromFindAll(): void
    {
        foreach ([self::ID_3, self::ID_1, self::ID_2] as $id) {
            $this->repository->save($this->user($id));
        }

        $ids = $this->ids($this->repository->findAll());
        sort($ids); // findAll promises no order

        self::assertSame([self::ID_1, self::ID_2, self::ID_3], $ids);
    }

    #[Test]
    public function itPagesByAscendingIdAfterAnExclusiveCursor(): void
    {
        foreach ([self::ID_4, self::ID_2, self::ID_5, self::ID_1, self::ID_3] as $id) {
            $this->repository->save($this->user($id));
        }

        self::assertSame([self::ID_1, self::ID_2], $this->ids($this->repository->findPage(2)));
        self::assertSame([self::ID_3, self::ID_4], $this->ids($this->repository->findPage(2, UserId::fromString(self::ID_2))));
        self::assertSame([self::ID_5], $this->ids($this->repository->findPage(2, UserId::fromString(self::ID_4))));
        self::assertSame([], $this->ids($this->repository->findPage(2, UserId::fromString(self::ID_5))));
    }

    #[Test]
    public function itDeletesAUserAndIgnoresTheDeletionOfAnUnknownOne(): void
    {
        $this->repository->save($this->user(self::ID_1));
        $this->repository->save($this->user(self::ID_2));

        $this->repository->delete($this->user(self::ID_1));
        $this->repository->delete($this->user(self::ID_3)); // never saved: no error

        self::assertSame([self::ID_2], $this->ids($this->repository->findAll()));
    }

    #[Test]
    public function itCountsTheUsersOfOneRole(): void
    {
        $this->repository->save($this->user(self::ID_1, UserRole::Admin));
        $this->repository->save($this->user(self::ID_2, UserRole::Admin));
        $this->repository->save($this->user(self::ID_3, UserRole::Moderator));

        self::assertSame(2, $this->repository->countByRole(UserRole::Admin));
        self::assertSame(1, $this->repository->countByRole(UserRole::Moderator));
        self::assertSame(0, $this->repository->countByRole(UserRole::Regular));
    }
}
