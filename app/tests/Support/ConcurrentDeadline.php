<?php

namespace App\Tests\Support;

trait ConcurrentDeadline
{
    private function race(string $kind, int $id, string $token): void
    {
        $children = [];
        try {
            for ($i = 0; $i < 2; ++$i) {
                $process = proc_open([PHP_BINARY, __DIR__.'/concurrent_deadline.php', $kind, (string) $id,
                    $this->clock->now()->format(DATE_ATOM)], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
                $children[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 30);
                self::assertSame("ready\n", fgets($pipes[1]));
            }
            foreach ($children as [$process, $pipes]) {
                fwrite($pipes[0], $token."\n");
            }
            foreach ($children as [$process, $pipes]) {
                self::assertSame(0, proc_close($process));
            }
        } finally {
            foreach ($children as [$process]) {
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
        }
        $this->em->clear();
    }
}
