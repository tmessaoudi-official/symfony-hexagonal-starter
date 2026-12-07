<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Model\UserRole;

/**
 * Thrown by User::promote() when a promotion rule is broken. The message says which rule, so an adapter can show it.
 *
 * WHY \DomainException: a refused promotion is a business outcome the caller can recover from (ask again later),
 * not a bug; adapters map it to a client error, never to a 500.
 */
final class PromotionRefused extends \DomainException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    public static function notActive(): self
    {
        return new self('User account is not active.');
    }

    public static function notSequential(UserRole $from, UserRole $to): self
    {
        return new self(sprintf('Cannot promote from %s to %s — role progression must be sequential.', $from->name, $to->name));
    }

    public static function tooRecent(UserRole $to, int $minimumDays, int $ageDays): self
    {
        return new self(sprintf('Account must be at least %d days old to become %s (currently %d days).', $minimumDays, $to->name, $ageDays));
    }

    public static function adminCapReached(int $maximum): self
    {
        return new self(sprintf('The maximum number of Admins (%d) has been reached.', $maximum));
    }
}
