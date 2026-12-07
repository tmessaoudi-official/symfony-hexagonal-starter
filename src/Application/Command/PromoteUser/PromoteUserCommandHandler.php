<?php

declare(strict_types=1);

namespace App\Application\Command\PromoteUser;

use App\Application\Port\AdminPromotionLock;
use App\Application\Port\EventPublisher;
use App\Domain\Model\UserId;
use App\Domain\Model\UserRole;
use App\Domain\Repository\UserRepository;

// Registered on command.bus by config/services.yaml (no framework attribute here: deptrac.yaml).
final readonly class PromoteUserCommandHandler
{
    public function __construct(
        private UserRepository $repository,
        private AdminPromotionLock $lock,
        private EventPublisher $events,
    ) {
    }

    public function __invoke(PromoteUserCommand $command): void
    {
        // FIRST, before the load: the user and the Admin count are then read after any concurrent promotion committed,
        // and nobody else can promote until this command's transaction ends (see AdminPromotionLock).
        $this->lock->acquire();

        $user = $this->repository->getById(UserId::fromString($command->userId));

        // The aggregate enforces every promotion rule and throws PromotionRefused; it only needs the number of
        // Admins in place, which it cannot read itself.
        $user->promote(
            UserRole::from($command->targetRole),
            new \DateTimeImmutable(),
            $this->repository->countByRole(UserRole::Admin),
        );

        $this->repository->save($user);

        $this->events->publish(...$user->pullDomainEvents());
    }
}
