<?php

declare(strict_types=1);

use App\Infrastructure\Messaging\MessengerEventPublisher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

uses(TestCase::class);

/*
 * The adapter's own contract: one dispatch per event, in the order given. That the dispatch lands in the outbox, in
 * the command's transaction, is proven through the container by tests/Integration/Messaging/OutboxTest.
 */
describe('MessengerEventPublisher (Unit)', function (): void {
    beforeEach(function (): void {
        $this->bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $dispatched = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                return Envelope::wrap($message, $stamps);
            }
        };
        $this->publisher = new MessengerEventPublisher($this->bus);
    });

    it('dispatches each event once, in the order given', function (): void {
        $first = new stdClass();
        $second = new ArrayObject();

        $this->publisher->publish($first, $second);

        expect($this->bus->dispatched)->toBe([$first, $second]);
    });

    it('dispatches nothing when there is nothing to publish', function (): void {
        $this->publisher->publish();

        expect($this->bus->dispatched)->toBe([]);
    });
});
