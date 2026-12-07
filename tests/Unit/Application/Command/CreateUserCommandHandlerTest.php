<?php

declare(strict_types=1);

use App\Application\Command\CreateUser\CreateUserCommand;
use App\Application\Command\CreateUser\CreateUserCommandHandler;
use App\Domain\Event\UserCreated;
use App\Domain\Exception\UserAlreadyExistsException;
use App\Domain\Model\Email;
use App\Domain\Model\User;
use App\Domain\Repository\UserRepository;
use App\Tests\Support\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

uses(TestCase::class);

describe('CreateUserCommandHandler (Unit)', function (): void {
    beforeEach(function (): void {
        $this->repo = $this->createMock(UserRepository::class);
        $this->events = new RecordingEventPublisher();
        $this->handler = new CreateUserCommandHandler($this->repo, $this->events);
    });

    it('saves a new user to the repository', function (): void {
        $this->repo
            ->method('existsByEmail')
            ->willReturn(false);

        $this->repo
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(User::class));

        ($this->handler)(new CreateUserCommand(email: 'bob@example.com', name: 'Bob Builder'));
    });

    it('publishes exactly one UserCreated event', function (): void {
        $this->repo
            ->method('existsByEmail')
            ->willReturn(false);
        $this->repo->method('save');

        ($this->handler)(new CreateUserCommand(email: 'carol@example.com', name: 'Carol King'));

        expect($this->events->published)->toHaveCount(1);
        $event = $this->events->published[0] instanceof UserCreated
            ? $this->events->published[0]
            : throw new RuntimeException('No UserCreated event was published.');

        expect($event->email->value())->toBe('carol@example.com')
            ->and($event->name->value())->toBe('Carol King');
    });

    it('saves the user with the correct email and name', function (): void {
        $this->repo
            ->method('existsByEmail')
            ->willReturn(false);

        $savedUser = null;
        $this->repo
            ->expects($this->once())
            ->method('save')
            ->willReturnCallback(function (User $user) use (&$savedUser): void {
                $savedUser = $user;
            });

        ($this->handler)(new CreateUserCommand(email: 'dave@example.com', name: 'Dave Duncan'));

        $savedUser ??= throw new RuntimeException('No user was saved.');

        expect($savedUser->email()->value())->toBe('dave@example.com')
            ->and($savedUser->name()->value())->toBe('Dave Duncan');
    });

    it('throws UserAlreadyExistsException when the email is already registered', function (): void {
        $this->repo
            ->expects($this->once())
            ->method('existsByEmail')
            ->with($this->callback(fn (Email $e): bool => $e->value() === 'taken@example.com'))
            ->willReturn(true);

        $this->repo->expects($this->never())->method('save');

        expect(fn () => ($this->handler)(new CreateUserCommand(email: 'taken@example.com', name: 'Taken Name')))
            ->toThrow(UserAlreadyExistsException::class);
        expect($this->events->published)->toBe([]);
    });
});
