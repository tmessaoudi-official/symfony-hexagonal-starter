<?php

declare(strict_types=1);

use App\Application\Command\PromoteUser\PromoteUserCommand;
use App\Application\Command\PromoteUser\PromoteUserCommandHandler;
use App\Domain\Event\UserPromoted;
use App\Domain\Exception\PromotionRefused;
use App\Domain\Model\Email;
use App\Domain\Model\User;
use App\Domain\Model\UserId;
use App\Domain\Model\UserName;
use App\Domain\Model\UserRole;
use App\Domain\Model\UserStatus;
use App\Tests\Support\InMemoryUserRepository;
use App\Tests\Support\SpyAdminPromotionLock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

uses(TestCase::class);

describe('PromoteUserCommandHandler (Unit)', function (): void {
    beforeEach(function (): void {
        // Real aggregate rules + in-memory repository: the event bus and the promotion lock are the test doubles
        // (the lock's real behaviour is proven by tests/Integration/Concurrency/AdminPromotionRaceTest).
        $this->repo = new InMemoryUserRepository();
        $this->dispatched = [];
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->bus->method('dispatch')->willReturnCallback(function (object $event): Envelope {
            $this->dispatched[] = $event;

            return new Envelope($event);
        });
        $this->lock = new SpyAdminPromotionLock();
        $this->handler = new PromoteUserCommandHandler($this->repo, $this->lock, $this->bus);

        $this->seed = function (UserRole $role, int $ageDays): User {
            $createdAt = new DateTimeImmutable("-{$ageDays} days");
            $user = User::reconstitute(
                id: UserId::generate(),
                email: Email::fromString(uniqid('promote', true).'@example.com'),
                name: UserName::fromString('Candidate'),
                status: UserStatus::Active,
                role: $role,
                createdAt: $createdAt,
                updatedAt: $createdAt,
            );
            $this->repo->save($user);

            return $user;
        };
    });

    it('promotes an eligible user, saves it and publishes UserPromoted', function (): void {
        $user = ($this->seed)(UserRole::Regular, 60);

        ($this->handler)(new PromoteUserCommand(userId: $user->id()->value(), targetRole: 'moderator'));

        $event = $this->dispatched[0] ?? null;
        expect($this->repo->getById($user->id())->role())->toBe(UserRole::Moderator)
            ->and($this->dispatched)->toHaveCount(1)
            ->and($event)->toBeInstanceOf(UserPromoted::class);
        expect($event->userId->equals($user->id()))->toBeTrue()
            ->and($event->previousRole)->toBe(UserRole::Regular)
            ->and($event->newRole)->toBe(UserRole::Moderator);
    });

    it('rejects an ineligible promotion with the rule that refused it and publishes nothing', function (): void {
        $user = ($this->seed)(UserRole::Regular, 5);

        expect(fn () => ($this->handler)(new PromoteUserCommand(userId: $user->id()->value(), targetRole: 'moderator')))
            ->toThrow(PromotionRefused::class, '30');

        expect($this->repo->getById($user->id())->role())->toBe(UserRole::Regular)
            ->and($this->dispatched)->toBe([]);
    });

    it('refuses an Admin promotion once five Admins exist: it counts the Admins in the repository', function (): void {
        for ($i = 0; $i < 5; ++$i) {
            ($this->seed)(UserRole::Admin, 200);
        }
        ($this->seed)(UserRole::Moderator, 200); // a Moderator in the count would not change the answer
        $candidate = ($this->seed)(UserRole::Moderator, 200);

        expect(fn () => ($this->handler)(new PromoteUserCommand(userId: $candidate->id()->value(), targetRole: 'admin')))
            ->toThrow(PromotionRefused::class, 'maximum number of Admins (5)');

        expect($this->repo->getById($candidate->id())->role())->toBe(UserRole::Moderator)
            ->and($this->dispatched)->toBe([]);
    });

    it('promotes to Admin while fewer than five Admins exist', function (): void {
        for ($i = 0; $i < 4; ++$i) {
            ($this->seed)(UserRole::Admin, 200);
        }
        $candidate = ($this->seed)(UserRole::Moderator, 200);

        ($this->handler)(new PromoteUserCommand(userId: $candidate->id()->value(), targetRole: 'admin'));

        expect($this->repo->getById($candidate->id())->role())->toBe(UserRole::Admin);
    });

    it('takes the promotion lock once per promotion, whatever the target role, and for a refused one too', function (): void {
        $regular = ($this->seed)(UserRole::Regular, 60);
        ($this->handler)(new PromoteUserCommand(userId: $regular->id()->value(), targetRole: 'moderator'));
        expect($this->lock->acquisitions)->toBe(1);

        $young = ($this->seed)(UserRole::Regular, 5);
        expect(fn () => ($this->handler)(new PromoteUserCommand(userId: $young->id()->value(), targetRole: 'moderator')))
            ->toThrow(PromotionRefused::class);
        expect($this->lock->acquisitions)->toBe(2);
    });

    it('rejects an unknown target role', function (): void {
        $user = ($this->seed)(UserRole::Regular, 60);

        ($this->handler)(new PromoteUserCommand(userId: $user->id()->value(), targetRole: 'superuser'));
    })->throws(ValueError::class);
});
