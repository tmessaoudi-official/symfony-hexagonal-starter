<?php

declare(strict_types=1);

namespace App\Application\Port;

/**
 * Publishes the domain events an aggregate recorded, once the handler has saved it.
 *
 * WHY a port and not Messenger's MessageBusInterface: the Application decides THAT events are published, the
 * Infrastructure decides HOW (today: Messenger's event.bus, routed to the transactional outbox). Handlers and their
 * unit tests then import no framework class, which deptrac.yaml enforces.
 *
 * Contract: publish() is called inside the command's transaction, so an event is delivered only if that transaction
 * commits (the outbox row is written by it). Events are delivered in the order given, at least once: a handler of
 * an event must be idempotent.
 */
interface EventPublisher
{
    public function publish(object ...$events): void;
}
