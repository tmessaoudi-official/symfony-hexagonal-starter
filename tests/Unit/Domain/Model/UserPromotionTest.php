<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Model;

use App\Domain\Event\UserPromoted;
use App\Domain\Exception\PromotionRefused;
use App\Domain\Model\Email;
use App\Domain\Model\User;
use App\Domain\Model\UserId;
use App\Domain\Model\UserName;
use App\Domain\Model\UserRole;
use App\Domain\Model\UserStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The promotion rules live on the User aggregate (audit A1): no caller can change a role without them.
 *
 *   1. the account is active;
 *   2. promotion is sequential: Regular -> Moderator -> Admin (no skipping, no demotion);
 *   3. the account is at least 30 days old to become Moderator, 90 days to become Admin (inclusive);
 *   4. at most 5 Admins: the caller passes the number of Admins in place, read under the lock that serializes
 *      promotions (PromoteUserCommandHandler), since the aggregate cannot see other users.
 *
 * PHPUnit class on purpose (Infection gates src/Domain); see ValueObject/EmailTest.
 */
final class UserPromotionTest extends TestCase
{
    private const string NOW = '2026-06-15 12:00:00';

    private function user(UserRole $role, int $ageDays, UserStatus $status = UserStatus::Active): User
    {
        $createdAt = new \DateTimeImmutable(self::NOW)->modify("-{$ageDays} days");

        return User::reconstitute(
            id: UserId::fromString('00000000-0000-4000-8000-000000000001'),
            email: Email::fromString('candidate@example.com'),
            name: UserName::fromString('Candidate'),
            status: $status,
            role: $role,
            createdAt: $createdAt,
            updatedAt: $createdAt,
        );
    }

    private function refusal(User $user, UserRole $to, int $adminsInPlace = 0): string
    {
        $from = $user->role();
        try {
            $user->promote($to, new \DateTimeImmutable(self::NOW), $adminsInPlace);
        } catch (PromotionRefused $refused) {
            return $refused->getMessage();
        }

        self::fail(sprintf('Promotion from %s to %s was not refused.', $from->name, $to->name));
    }

    // ── Rule 1: active ───────────────────────────────────────────────────────

    #[Test]
    public function itRefusesToPromoteAnInactiveUser(): void
    {
        self::assertStringContainsString('not active', $this->refusal($this->user(UserRole::Regular, 60, UserStatus::Inactive), UserRole::Moderator));
    }

    // ── Rule 2: sequential ───────────────────────────────────────────────────

    #[Test]
    public function itRefusesToSkipFromRegularToAdmin(): void
    {
        self::assertStringContainsString('sequential', $this->refusal($this->user(UserRole::Regular, 200), UserRole::Admin));
    }

    #[Test]
    public function itRefusesADemotion(): void
    {
        self::assertStringContainsString('sequential', $this->refusal($this->user(UserRole::Admin, 200), UserRole::Regular));
        self::assertStringContainsString('sequential', $this->refusal($this->user(UserRole::Moderator, 200), UserRole::Regular));
    }

    // ── Rule 3: account age (inclusive minimum) ──────────────────────────────

    #[Test]
    public function itRefusesModeratorBefore30Days(): void
    {
        self::assertStringContainsString('30 days', $this->refusal($this->user(UserRole::Regular, 29), UserRole::Moderator));
    }

    #[Test]
    public function itRefusesAdminBefore90Days(): void
    {
        self::assertStringContainsString('90 days', $this->refusal($this->user(UserRole::Moderator, 89), UserRole::Admin));
    }

    #[Test]
    public function itPromotesOnTheExactMinimumAge(): void
    {
        $regular = $this->user(UserRole::Regular, 30);
        $regular->promote(UserRole::Moderator, new \DateTimeImmutable(self::NOW), 0);

        $moderator = $this->user(UserRole::Moderator, 90);
        $moderator->promote(UserRole::Admin, new \DateTimeImmutable(self::NOW), 4);

        self::assertSame(UserRole::Moderator, $regular->role());
        self::assertSame(UserRole::Admin, $moderator->role());
    }

    // ── Rule 4: at most 5 Admins ─────────────────────────────────────────────

    #[Test]
    public function itRefusesAdminWhenFiveAdminsAreInPlace(): void
    {
        self::assertStringContainsString('(5)', $this->refusal($this->user(UserRole::Moderator, 91), UserRole::Admin, 5));
    }

    #[Test]
    public function itDoesNotApplyTheAdminCapToAModeratorPromotion(): void
    {
        $user = $this->user(UserRole::Regular, 31);

        $user->promote(UserRole::Moderator, new \DateTimeImmutable(self::NOW), 5);

        self::assertSame(UserRole::Moderator, $user->role());
    }

    // ── Effects ──────────────────────────────────────────────────────────────

    #[Test]
    public function itChangesTheRoleAndRecordsUserPromotedWhenAllowed(): void
    {
        $user = $this->user(UserRole::Moderator, 91);

        $user->promote(UserRole::Admin, new \DateTimeImmutable(self::NOW), 4);

        self::assertSame(UserRole::Admin, $user->role());
        $events = $user->pullDomainEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(UserPromoted::class, $events[0]);
        self::assertSame(UserRole::Moderator, $events[0]->previousRole);
        self::assertSame(UserRole::Admin, $events[0]->newRole);
    }

    #[Test]
    public function aRefusalChangesNothing(): void
    {
        $user = $this->user(UserRole::Moderator, 91);
        $updatedAt = $user->updatedAt();

        $this->refusal($user, UserRole::Admin, 5);

        self::assertSame(UserRole::Moderator, $user->role());
        self::assertSame($updatedAt, $user->updatedAt());
        self::assertSame([], $user->pullDomainEvents());
    }
}
