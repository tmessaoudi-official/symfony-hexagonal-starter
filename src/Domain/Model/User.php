<?php

declare(strict_types=1);

namespace App\Domain\Model;

use App\Domain\Event\UserCreated;
use App\Domain\Event\UserPromoted;
use App\Domain\Exception\PromotionRefused;

/**
 * User Aggregate Root.
 *
 * WHY an Aggregate and not just an entity?
 * - An Aggregate is a cluster of domain objects treated as a unit for data changes.
 * - User is simple enough to be its own aggregate boundary: it owns its identity,
 *   email, and name. Nothing else is nested here yet.
 * - All changes go through the aggregate — no direct property mutation from outside.
 *
 * WHY NOT Doctrine annotations here?
 * - Domain entities must be pure PHP. Infrastructure\Persistence\Doctrine\Entity\User
 *   is the Doctrine-aware counterpart. A UserMapper bridges the two.
 * - This separation means you can swap Doctrine for any other ORM without touching
 *   the domain — the core business logic never changes.
 *
 * WHY record events inside the aggregate?
 * - Domain events are a side-effect of domain state changes.
 * - The aggregate records them; the CommandHandler collects them and publishes them through the EventPublisher port.
 * - This keeps the aggregate in full control of WHAT events it produces.
 */
final class User
{
    private const int MAX_ADMINS = 5;
    private const int MIN_AGE_MODERATOR_DAYS = 30;
    private const int MIN_AGE_ADMIN_DAYS = 90;

    /** @var list<object> */
    private array $domainEvents = [];

    private function __construct(
        private readonly UserId $id,
        private Email $email,
        private UserName $name,
        private UserStatus $status,
        private UserRole $role,
        private readonly \DateTimeImmutable $createdAt,
        private \DateTimeImmutable $updatedAt,
    ) {
    }

    public static function create(
        UserId $id,
        Email $email,
        UserName $name,
    ): self {
        $now = new \DateTimeImmutable();

        $user = new self(
            id: $id,
            email: $email,
            name: $name,
            status: UserStatus::Active,
            role: UserRole::Regular, // Admins exist only through promote(), so the Admin cap holds on every path
            createdAt: $now,
            updatedAt: $now,
        );

        $user->record(new UserCreated($id, $email, $name));

        return $user;
    }

    /**
     * Reconstitute a User from persistence without raising events.
     *
     * WHY a separate factory method?
     * - Loading from the DB should NOT fire UserCreated again.
     * - Named constructors make the distinction explicit — no silent bugs.
     */
    public static function reconstitute(
        UserId $id,
        Email $email,
        UserName $name,
        UserStatus $status,
        UserRole $role,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            email: $email,
            name: $name,
            status: $status,
            role: $role,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    public function rename(UserName $name): void
    {
        $this->name = $name;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function changeEmail(Email $email): void
    {
        $this->email = $email;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function deactivate(): void
    {
        $this->status = UserStatus::Inactive;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function activate(): void
    {
        $this->status = UserStatus::Active;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * Promotes this user one step, or throws PromotionRefused and changes nothing.
     *
     * WHY the rules live here and not in a policy service: an aggregate guards its own invariants, so no caller can
     * change a role without them (the starter used to keep them in UserPromotionPolicy, which a caller could skip:
     * see docs/adr/003).
     *
     * WHY $adminsInPlace is a parameter: the Admin cap spans other users, which this aggregate cannot see. The caller
     * reads the count under the lock that serializes promotions (PromoteUserCommandHandler), so the number cannot
     * change between the read and the save.
     *
     * @throws PromotionRefused
     */
    public function promote(UserRole $newRole, \DateTimeImmutable $now, int $adminsInPlace): void
    {
        if (!$this->status->isActive()) {
            throw PromotionRefused::notActive();
        }

        if (!$newRole->isDirectPromotionOf($this->role)) {
            throw PromotionRefused::notSequential($this->role, $newRole);
        }

        $ageDays = (int) $this->createdAt->diff($now)->days;
        $minimumDays = UserRole::Admin === $newRole ? self::MIN_AGE_ADMIN_DAYS : self::MIN_AGE_MODERATOR_DAYS;
        if ($ageDays < $minimumDays) {
            throw PromotionRefused::tooRecent($newRole, $minimumDays, $ageDays);
        }

        if (UserRole::Admin === $newRole && $adminsInPlace >= self::MAX_ADMINS) {
            throw PromotionRefused::adminCapReached(self::MAX_ADMINS);
        }

        $previousRole = $this->role;
        $this->role = $newRole;
        $this->updatedAt = $now;

        $this->record(new UserPromoted($this->id, $previousRole, $newRole));
    }

    // ─── Accessors ───────────────────────────────────────────────────────────

    public function id(): UserId
    {
        return $this->id;
    }

    public function email(): Email
    {
        return $this->email;
    }

    public function name(): UserName
    {
        return $this->name;
    }

    public function status(): UserStatus
    {
        return $this->status;
    }

    public function role(): UserRole
    {
        return $this->role;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    // ─── Domain Events ───────────────────────────────────────────────────────

    private function record(object $event): void
    {
        $this->domainEvents[] = $event;
    }

    /**
     * Pull recorded events and clear the internal queue.
     *
     * @return list<object>
     */
    public function pullDomainEvents(): array
    {
        $events = $this->domainEvents;
        $this->domainEvents = [];

        return $events;
    }
}
