<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence;

use App\Domain\Repository\UserRepository;
use App\Tests\Support\UserRepositoryContract;

/** The Doctrine adapter against the shared contract, on the real test database (rolled back by DAMA). */
final class DoctrineUserRepositoryContractTest extends UserRepositoryContract
{
    protected function createRepository(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}
