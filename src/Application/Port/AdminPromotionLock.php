<?php

declare(strict_types=1);

namespace App\Application\Port;

/**
 * Serializes promotions, so the Admin cap holds when two of them run at once.
 *
 * WHY a lock and not just the aggregate's check: User::promote() refuses a sixth Admin from the count it is given,
 * but two concurrent promotions can both read "4 Admins" before either one saves, and both pass. Whoever holds this
 * lock is the only one reading the count and saving, so the count cannot change in between.
 *
 * WHY every promotion takes it, whatever the target role: it also serializes two promotions of the same user, which
 * would otherwise both load the same role and both succeed.
 *
 * Contract: acquire() blocks until the lock is free, and the lock is held until the surrounding database transaction
 * ends (commit or rollback), never released earlier: the command bus commits AFTER the handler returns, so a lock
 * released inside the handler would leave the race open. Calling it outside a transaction is a bug and throws.
 */
interface AdminPromotionLock
{
    public function acquire(): void;
}
