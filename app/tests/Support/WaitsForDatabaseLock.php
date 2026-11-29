<?php

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

trait WaitsForDatabaseLock
{
    private function waitForLock(Process $process, string $table): void
    {
        $db = $this->em->getConnection();
        $deadline = microtime(true) + 12;
        while ($process->isRunning() && microtime(true) < $deadline) {
            if (preg_match('/connection=(\d+)/', $process->getOutput(), $matches)) {
                foreach ($db->fetchAllAssociative('SHOW FULL PROCESSLIST') as $row) {
                    $sql = strtolower((string) $row['Info']);
                    if ((int) $row['Id'] === (int) $matches[1] && str_contains($sql, 'from '.$table.' ') && str_contains($sql, 'for update')) {
                        return;
                    }
                }
            }
            usleep(10000);
        }
        self::fail('Attente du verrou sur '.$table.' absente. '.$process->getErrorOutput());
    }
}
