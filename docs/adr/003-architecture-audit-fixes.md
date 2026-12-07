# ADR-003: What the 2026-11 architecture audit found, and how each finding was settled

**Status**: Accepted
**Date**: 2026-12-07
**Deciders**: Architecture team

---

## Context

An architecture audit in November 2026 read this starter at commit `5dc1c2c`, kept reachable by the tag
`pre-audit-2026-11` (so anything written about the old code, a post or an interview answer, can still be checked
against it). The starter claimed a hexagonal architecture (ADR 001) and CQRS (ADR 002); the audit found seven places
where the code did not do what those records, or the domain rules, said. This record lists them, what fixed each one,
and what proves the fix. Each fix is anchored on the tests that prove it: run them, rather than trusting this text.

---

## Findings and decisions

| | Found at `pre-audit-2026-11` | Decision | Proof |
|---|---|---|---|
| A1 | `User::promote()` was public and unguarded; the promotion rules lived in a separate `UserPromotionPolicy` the caller could skip. | The aggregate guards its own invariant: `User::promote(UserRole $newRole, DateTimeImmutable $now, int $adminsInPlace)` refuses every illegal promotion with `PromotionRefused`. `UserPromotionPolicy` is gone. | `tests/Unit/Domain/Model/UserPromotionTest.php`; Infection on `src/Domain`. |
| A2 | "At most 5 Admins" was checked by counting, with no lock: two concurrent promotions could both read 4 and both pass. Two promotions of the same user could both succeed. | Every promotion takes `App\Application\Port\AdminPromotionLock` first; `PostgresAdminPromotionLock` uses `pg_advisory_xact_lock`, held until the command's transaction ends. | `tests/Integration/Concurrency/AdminPromotionRaceTest.php` (two OS processes, 20 rounds per case); `tests/Integration/Infrastructure/Persistence/PostgresAdminPromotionLockTest.php`. |
| A3 | Domain events went to RabbitMQ from inside the command's transaction: a rolled-back creation still sent its welcome mail, and a broker outage failed the creation. `UserPromoted` had no route. | Transactional outbox: every class in `App\Domain\Event` routes to the `outbox` transport (Messenger's Doctrine transport, same connection), so the event row commits or rolls back with the change. A worker delivers it. | `tests/Integration/Messaging/OutboxTest.php` (same-transaction visibility, rollback, delivery, unrouted-namespace probe). |
| A4 | The Application imported Symfony: `#[AsMessageHandler]` and `MessageBusInterface` in the handlers, API Platform and Validator attributes on the input DTO, Messenger mocks in the unit tests. ADR 001 said the opposite. | `App\Application\Port\EventPublisher` with a Messenger adapter; handlers registered by folder in `config/services.yaml`; the input DTO moved to `src/Infrastructure/Http/Input`. Deptrac enforces it. | `make arch` (`deptrac.yaml`, also a CI job); `tests/Unit/Infrastructure/Messaging/MessengerEventPublisherTest.php`. |
| A5 | The in-memory repository threw `RuntimeException` where the Doctrine one threw `UserNotFoundException` (a Liskov break hidden by the unit tests). | One `UserRepositoryContract` run against both implementations. | `tests/Support/UserRepositoryContract.php`, run by `tests/Unit/Support/InMemoryUserRepositoryContractTest.php` and `tests/Integration/Infrastructure/Persistence/DoctrineUserRepositoryContractTest.php`. |
| A6 | `default_bus` was missing although three buses are declared. | `default_bus: command.bus` in `config/packages/messenger.yaml`. | The application boots (fixed with the "make the starter run" work, commit `9295cb0`). |
| A7 | Query handlers are called directly by the API Platform state providers, not through `query.bus`. | **Kept, as a choice.** A query bus adds a dispatch and an envelope to every read and buys nothing here: no middleware runs on reads, and the handlers return typed DTOs the caller needs at once. `query.bus` stays declared, with no handler, for a team that wants read middleware (cache, tracing); ADR 002 says so. | `bin/console debug:messenger` lists no handler on `query.bus`; `src/Infrastructure/Http/StateProvider/UserProvider.php`. |

The fixes were made test-first, one per commit, on the branch `refactor/architecture-a1-a5`: A5 `3e95f4b`, A1
`5557375`, A2 `8e4aa4e`, A3 `7724075` (widened to the whole event namespace just before this record), A4 `196a2e7` (the commit ids are a convenience: a squash merge would drop
them, the tests above would not). Each guard was also checked by sabotage: break it on purpose, watch the named test
fail, restore it.

---

## What is NOT proven

Stated so nobody reads more into the fixes than they give:

- **Delivery is at least once, not exactly once.** A worker that crashes after the handler ran but before it
  acknowledged the row delivers the event again. The welcome-mail handler is not idempotent: a duplicate mail is
  possible. Make handlers idempotent before they do anything that must not happen twice.
- **The outbox grows when no worker runs.** Rows wait in `messenger_messages` until a worker consumes them; nothing
  alerts on the backlog (see `docs/patterns/background-jobs.md`, Monitoring).
- **The test-only bound on the worker's idle wait** (`get_notify_timeout=1000` on the test DSN) is not proven by a
  test here: idle-worker timing could not separate it from its absence.
- **Deptrac checks `src`, `tests/Unit/Application` and `tests/Support`.** The Domain unit tests are outside its paths, and a bare,
  unused `use` line is not a dependency to it (php-cs-fixer's `no_unused_imports` removes such a line, and the CI
  style job fails on it).
- **The lock needs PostgreSQL and READ COMMITTED.** On another database, or a stricter isolation level, A2 has to be
  solved again.

---

## Consequences

- ADR 001's testability claim and ADR 002's query-bus claim were corrected to match the code (each says so).
- A new domain event goes to the outbox by living in `src/Domain/Event`; a new handler is registered by living in
  `src/Application/Command/**/*Handler.php` (command bus) or `src/Application/EventHandler/` (event bus). An event
  handler in any other folder is never called, silently: `bin/console debug:messenger` shows what is registered.
