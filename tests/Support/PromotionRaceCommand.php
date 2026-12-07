<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\Command\PromoteUser\PromoteUserCommand;
use App\Application\Port\AdminPromotionLock;
use App\Domain\Exception\PromotionRefused;
use App\Infrastructure\Persistence\PostgresAdminPromotionLock;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Test-only (config/services_test.yaml), started twice by PromotionRace. Boots, prints "ready", waits for the barrier
 * file, then plays one side of a promotion race:
 *
 * - hold: opens a transaction, takes the lock through the real adapter, promotes through the command bus, signals
 *   "<barrier>.held", then keeps its transaction open until the other process is seen WAITING for the lock in
 *   pg_locks (at most 5 s), and commits. Prints "<answer>|waiter=yes|no|db=<database>".
 * - plain: waits for "<barrier>.held", then promotes through the command bus and the UNMODIFIED handler. Prints
 *   "<answer>|db=<database>".
 *
 * <answer> is "ok" or "refused:<PromotionRefused message>". Only the hold side takes the lock itself, so the plain
 * side proves what the handler does: if the handler took no lock, the plain side would not wait, and would read the
 * count before the hold side commits.
 */
#[AsCommand('test:race-promote')]
final class PromotionRaceCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly AdminPromotionLock $lock,
        private readonly MessageBusInterface $commandBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('barrier', InputArgument::REQUIRED)
            ->addArgument('side', InputArgument::REQUIRED)
            ->addArgument('userId', InputArgument::REQUIRED)
            ->addArgument('targetRole', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $database = (string) $this->connection->fetchOne('SELECT current_database()');
        if (!str_ends_with($database, '_test')) {
            throw new \RuntimeException(sprintf('Refusing to race on "%s": this command commits for real and runs only on a test database.', $database));
        }

        $barrier = (string) $input->getArgument('barrier');
        $command = new PromoteUserCommand(userId: (string) $input->getArgument('userId'), targetRole: (string) $input->getArgument('targetRole'));

        $output->writeln('ready');
        $this->waitForFile($barrier);

        if ('hold' === $input->getArgument('side')) {
            $this->connection->beginTransaction();
            $this->lock->acquire();
            $answer = $this->promote($command);
            touch($barrier.'.held');
            $waiter = $this->waitForAWaiter();
            $this->connection->commit();
            $output->writeln(sprintf('%s|waiter=%s|db=%s', $answer, $waiter ? 'yes' : 'no', $database));

            return Command::SUCCESS;
        }

        $this->waitForFile($barrier.'.held');
        $output->writeln(sprintf('%s|db=%s', $this->promote($command), $database));

        return Command::SUCCESS;
    }

    private function promote(PromoteUserCommand $command): string
    {
        try {
            $this->commandBus->dispatch($command);

            return 'ok';
        } catch (HandlerFailedException $e) {
            $refusal = $e->getPrevious();
            if ($refusal instanceof PromotionRefused) {
                return 'refused:'.$refusal->getMessage();
            }

            throw $e;
        }
    }

    /** True once another session waits for the promotion lock: an ungranted advisory lock on its key, in this database. */
    private function waitForAWaiter(): bool
    {
        $deadline = microtime(true) + 5;
        do {
            $waiting = (int) $this->connection->fetchOne(
                "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted AND classid = 0 AND objid = :key"
                .' AND objsubid = 1 AND database = (SELECT oid FROM pg_database WHERE datname = current_database())',
                ['key' => PostgresAdminPromotionLock::KEY],
            );
            if ($waiting > 0) {
                return true;
            }
            usleep(2_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function waitForFile(string $path): void
    {
        $deadline = microtime(true) + 10;
        while (!file_exists($path)) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException(sprintf('"%s" never appeared.', $path));
            }
            usleep(200);
        }
    }
}
