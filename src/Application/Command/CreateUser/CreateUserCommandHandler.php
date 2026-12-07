<?php

declare(strict_types=1);

namespace App\Application\Command\CreateUser;

use App\Application\Port\EventPublisher;
use App\Domain\Exception\UserAlreadyExistsException;
use App\Domain\Model\Email;
use App\Domain\Model\User;
use App\Domain\Model\UserId;
use App\Domain\Model\UserName;
use App\Domain\Repository\UserRepository;

/**
 * CreateUserCommandHandler — the orchestrator for user creation.
 *
 * WHY does the handler return void?
 * - Commands change state. The result of the change is observable via a subsequent Query.
 * - Returning data from a CommandHandler mixes Command and Query concerns (violates CQRS).
 * - If the caller needs the new user's ID immediately, it should generate it before dispatch
 *   (note: CreateUserCommand does NOT include a pre-generated ID here — the handler generates one.
 *    An alternative pattern pre-generates the ID in the Command itself; choose based on your needs.)
 *
 * WHY the EventPublisher port for events?
 * - Domain events are recorded on the aggregate during creation.
 * - The handler pulls them and publishes them; Infrastructure decides how (Messenger, the outbox).
 * - If Messenger is swapped for something else tomorrow, only the adapter changes, not this handler.
 *
 * Registered on command.bus by config/services.yaml (no framework attribute here: deptrac.yaml).
 */
final readonly class CreateUserCommandHandler
{
    public function __construct(
        private UserRepository $users,
        private EventPublisher $events,
    ) {
    }

    public function __invoke(CreateUserCommand $command): void
    {
        $email = Email::fromString($command->email);

        if ($this->users->existsByEmail($email)) {
            throw UserAlreadyExistsException::withEmail($email);
        }

        $user = User::create(
            id: UserId::generate(),
            email: $email,
            name: UserName::fromString($command->name),
        );

        $this->users->save($user);

        $this->events->publish(...$user->pullDomainEvents());
    }
}
