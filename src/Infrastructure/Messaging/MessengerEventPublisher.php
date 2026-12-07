<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Application\Port\EventPublisher;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The Messenger implementation of EventPublisher: one dispatch per event on event.bus, in order. messenger.yaml routes
 * the domain events to the `outbox` transport (a row written by the current transaction); a worker delivers them.
 */
final readonly class MessengerEventPublisher implements EventPublisher
{
    public function __construct(
        // Named $eventBus: services.yaml binds that name to event.bus. Any other bus rejects an event with no handler.
        private MessageBusInterface $eventBus,
    ) {
    }

    public function publish(object ...$events): void
    {
        foreach ($events as $event) {
            $this->eventBus->dispatch($event);
        }
    }
}
