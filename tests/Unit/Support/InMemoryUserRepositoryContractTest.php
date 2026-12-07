<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Domain\Repository\UserRepository;
use App\Tests\Support\InMemoryUserRepository;
use App\Tests\Support\UserRepositoryContract;

/** The in-memory test double must keep the same contract as the Doctrine adapter (audit A5). */
final class InMemoryUserRepositoryContractTest extends UserRepositoryContract
{
    protected function createRepository(): UserRepository
    {
        return new InMemoryUserRepository();
    }
}
