<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Starts one `test:race-promote` process per side, waits until all are booted, then releases them together.
 * Adapted from the architecture playbook's tests/Support/Race.php.
 *
 * The children get an explicit environment, never the parent's guesswork: APP_ENV=test and the parent's OWN database
 * URL (KernelTestCase prefers $_ENV, which can differ from the real environment), and each one prints the database it
 * used, so a test can assert both sides raced on its database.
 */
final class PromotionRace
{
    /**
     * @param list<string> ...$sides each: [hold|plain, userId, targetRole]
     *
     * @return list<string> the last output line of each process, in order
     */
    public static function run(string $databaseUrl, array ...$sides): array
    {
        $barrier = sys_get_temp_dir().'/promotion-race-'.bin2hex(random_bytes(6));
        $env = [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1', // the parent's container, already compiled: two children never compile it at once
            'DATABASE_URL' => $databaseUrl,
            'MESSENGER_TRANSPORT_DSN' => 'in-memory://',
            'MAILER_DSN' => 'null://null',
        ];
        $processes = [];
        foreach ($sides as $side) {
            $process = new Process(['php', 'bin/console', 'test:race-promote', $barrier, ...$side], \dirname(__DIR__, 2), $env);
            $process->start();
            $processes[] = $process;
        }
        foreach ($processes as $process) {
            $process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'ready'));
        }
        touch($barrier);

        try {
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException('Race process failed: '.$process->getErrorOutput().$process->getOutput());
                }
                $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
                $results[] = (string) end($lines);
            }

            return $results;
        } finally {
            foreach ([$barrier, $barrier.'.held'] as $file) {
                if (is_file($file)) { // .held is missing when the hold side failed before it
                    unlink($file);
                }
            }
        }
    }
}
