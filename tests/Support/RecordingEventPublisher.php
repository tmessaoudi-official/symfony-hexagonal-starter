<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\Port\EventPublisher;

/**
 * Records what the Application published, in order. Delivery (the outbox, the worker, the handlers) is proven by
 * tests/Integration/Messaging/OutboxTest against the real MessengerEventPublisher.
 */
final class RecordingEventPublisher implements EventPublisher
{
    /** @var list<object> */
    public array $published = [];

    public function publish(object ...$events): void
    {
        foreach ($events as $event) {
            $this->published[] = $event;
        }
    }
}
