# Pattern: Background Jobs with a Transactional Outbox

## The Problem

You need to send a welcome email to 10,000 new users imported via CSV.

**Naive approach:**

```php
foreach ($users as $user) {
    $this->mailer->sendWelcome($user->email, $user->name); // synchronous SMTP call
}
```

**What happens:**
- Each SMTP call takes ~50-200ms.
- 10,000 users × 150ms = 25 minutes of HTTP request time.
- The request times out (default PHP `max_execution_time` = 30s).
- Even if you extend the timeout: the browser disconnects, the server holds the connection, memory leaks accumulate.

**The second problem, once the work is queued:** where does the message go? Sending it to a broker (RabbitMQ)
from inside the database transaction breaks in two ways:
- The transaction rolls back after the broker accepted the message: the user does not exist, but the welcome
  mail goes out (a ghost event).
- The broker is down: the user's creation fails, although nothing was wrong with it.

---

## Solution: a transactional outbox, delivered by a worker

### Step 1: The handler publishes the aggregate's events

`CreateUserCommandHandler` saves the user, then publishes the events the aggregate recorded through the
`App\Application\Port\EventPublisher` port. The Messenger adapter dispatches each one on `event.bus`.

### Step 2: The event is written to the outbox, in the same transaction

In `config/packages/messenger.yaml`, the whole domain-event namespace is routed to the `outbox` transport:

```yaml
framework:
    messenger:
        transports:
            outbox:
                dsn: 'doctrine://default?queue_name=outbox&auto_setup=0'
        routing:
            'App\Domain\Event\*': outbox
```

`doctrine://default` is the same connection the command bus's `doctrine_transaction` middleware opened, so the
event row in `messenger_messages` commits or rolls back with the user row: a committed change always has its event,
a rolled-back one never does. A new event class in `src/Domain/Event` is routed with no extra line.
(`tests/Integration/Messaging/OutboxTest.php` proves each of these.) The table is created by a migration
(`auto_setup=0`), never at run time.

### Step 3: The worker delivers it

```bash
# docker-compose.yml runs it as the `worker` service; in the foreground:
make worker
# which is:
bin/console messenger:consume outbox --time-limit=3600 -vv
```

The worker reads the row, calls `SendWelcomeEmailOnUserCreated` (registered on `event.bus` because it lives in
`src/Application/EventHandler/`), and deletes the row once the handler returns. `--time-limit=3600` restarts the
worker every hour; with `restart: unless-stopped` in Docker Compose, memory leaks cannot accumulate.

The HTTP response does not wait for the mail: it returns as soon as the transaction commits.

---

## Retry Strategy

When the mail server is down, the handler's exception reaches the worker (`SendWelcomeEmailOnUserCreated` does not
catch it), and the worker retries the message:

```yaml
# config/packages/messenger.yaml
transports:
    outbox:
        dsn: 'doctrine://default?queue_name=outbox&auto_setup=0'
        retry_strategy:
            max_retries: 3
            delay: 1000      # 1 second initial delay
            multiplier: 2    # exponential: 1s → 2s → 4s
            max_delay: 0     # no hard cap on delay
```

These retries cover a blip: after the fourth failure, about 7 seconds after the first, the message moves to the DLQ
below. A longer outage (the mail server down for 5 minutes) therefore lands every message there, and you replay them
with `messenger:failed:retry` once the server is back; raise `max_retries` or `delay` if your outages are longer and
you want them absorbed automatically. A handler that catches its own failure and only logs it turns every retry off:
let the exception through.

---

## Dead Letter Queue (DLQ)

After 3 retries, a message goes to the `failed` transport (`failure_transport: failed`): the same
`messenger_messages` table, queue `failed`.

```bash
bin/console messenger:failed:show              # list failed messages
bin/console messenger:failed:retry 123         # retry one
bin/console messenger:failed:retry --force     # retry all, no confirmation per message (no id = all)
bin/console messenger:failed:remove 123        # drop one
```

**Monitoring the DLQ**: alert when it is not empty. A growing DLQ means a systemic problem (mail server down, a bug
in a handler).

---

## Idempotency

A message is delivered AT LEAST ONCE. If the worker dies after the handler ran but before it deleted the row, the
next worker delivers the same event again. Handlers must therefore be idempotent.

**`SendWelcomeEmailOnUserCreated` is not idempotent today**: a crash at the wrong moment sends a second welcome
mail. To make it idempotent, record what was sent and skip a repeat. An illustration (the `emailLog` port below does
not exist in this starter; you would add it, with an adapter backed by a table):

```php
public function __invoke(UserCreated $event): void
{
    if ($this->emailLog->wasWelcomeSentTo($event->userId->value())) {
        return; // already delivered once: safe to skip
    }

    $this->mailer->sendWelcome(
        to: $event->email->value(),
        name: $event->name->value(),
    );

    $this->emailLog->recordWelcomeSent($event->userId->value());
}
```

This narrows the window to a crash between the send and the record; closing it completely needs the mail provider to
accept an idempotency key.

---

## Monitoring

| Metric | Read it with | Alert threshold |
|--------|--------------|----------------|
| Outbox depth (events not yet delivered) | `bin/console messenger:stats outbox` | > 10,000, or growing for 10 minutes (no worker running) |
| DLQ depth (failed messages) | `bin/console messenger:failed:show` | > 0 |
| Worker uptime | Docker / your process manager | restart within 5 minutes of a crash |
| Delivery latency (commit → handled) | `created_at` vs. now on the oldest outbox row | > 30 seconds |

Nothing in the starter raises these alerts: wire them into your monitoring. Without a worker, the outbox only grows.

RabbitMQ (management UI at `http://localhost:15672`, guest/guest in dev) is used only by the `async` transport, for
commands you choose to run later; domain events never go through it.

---

## Long-Running Jobs

For very long operations (a bulk email to 1M users), dispatch a single `BulkEmailJob` command holding the user
criteria (not the user list), route it to the `async` transport, and let a handler send in batches. Put the handler
in `src/Application/Command/BulkEmail/BulkEmailJobHandler.php`: `config/services.yaml` registers every
`*Handler.php` under `src/Application/Command/` on `command.bus` (no attribute, so the Application stays free of
framework classes; `make arch` checks it).

```yaml
# config/packages/messenger.yaml
routing:
    'App\Application\Command\BulkEmail\BulkEmailJob': async
```

```php
final readonly class BulkEmailJobHandler
{
    public function __construct(
        private UserRepository $users,
        private Mailer $mailer,
    ) {
    }

    public function __invoke(BulkEmailJob $job): void
    {
        $cursor = null;

        do {
            $users = $this->users->findPage(limit: 500, cursor: $cursor);

            foreach ($users as $user) {
                $this->mailer->sendWelcome($user->email()->value(), $user->name()->value());
            }

            $cursor = !empty($users) ? end($users)->id() : null;
            // Allow GC to collect; prevents memory leak in long-running workers
            gc_collect_cycles();
        } while ($cursor !== null);
    }
}
```

The message stays small (just the criteria), and cursor pagination (see `docs/patterns/cursor-pagination.md`) keeps
the users out of memory. Run a worker for it with `bin/console messenger:consume async`.
