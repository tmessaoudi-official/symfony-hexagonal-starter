<?php

declare(strict_types=1);

namespace App\Application\EventHandler;

use App\Application\Port\Mailer;
use App\Domain\Event\UserCreated;
use Psr\Log\LoggerInterface;

/**
 * Reacts to UserCreated domain events and queues a welcome email.
 *
 * WHY this lives in Application (not Infrastructure)?
 * - This handler orchestrates application-level behaviour: "when a user is created,
 *   send a welcome email". It knows the WHAT but not the HOW.
 * - The HOW is the Mailer port (Application\Port\Mailer) — implemented by Infrastructure.
 *
 * WHY no #[AsMessageHandler]?
 * - config/services.yaml registers every class in Application/EventHandler on event.bus, so this layer imports no
 *   framework class (deptrac.yaml enforces it).
 * - CreateUserCommandHandler publishes UserCreated; the outbox worker delivers it here (config/packages/messenger.yaml).
 */
final readonly class SendWelcomeEmailOnUserCreated
{
    public function __construct(
        private Mailer $mailer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(UserCreated $event): void
    {
        $this->logger->info('Sending welcome email', [
            'userId' => $event->userId->value(),
            'email' => $event->email->value(),
        ]);

        $this->mailer->sendWelcome(
            to: $event->email->value(),
            name: $event->name->value(),
        );
    }
}
