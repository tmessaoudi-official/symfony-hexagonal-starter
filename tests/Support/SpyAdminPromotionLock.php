<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\Port\AdminPromotionLock;

/** Counts acquisitions; the real serialization is proven by tests/Integration/Concurrency/AdminPromotionRaceTest. */
final class SpyAdminPromotionLock implements AdminPromotionLock
{
    public int $acquisitions = 0;

    public function acquire(): void
    {
        ++$this->acquisitions;
    }
}
