<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bridge\Doctrine\Middleware\Debug\{DebugDataHolder, Query};

final class PageQueries extends DebugDataHolder
{
    private array $calls = [];
    public bool $trace = false;

    public function addQuery(string $connectionName, Query $query): void
    {
        parent::addQuery($connectionName, $query);
        if (!$this->trace || !preg_match('/^\s*SELECT\b.*?\bFROM\s+\x60?(\w+)/is', $query->getSql(), $table)) {
            return;
        }

        // Les valeurs servent seulement à distinguer les lectures. Ne jamais les imprimer.
        $key = hash('sha256', serialize([$connectionName, $query->getSql(), $query->getParams(), $query->getTypes()]));
        $stack = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            if (str_starts_with($class, 'App\\') && !str_starts_with($class, 'App\\Tests\\')) {
                $stack[] = substr($class, strrpos($class, '\\') + 1).'::'.$frame['function'];
            }
        }
        $this->calls[$table[1]][$key][] = implode(' ← ', array_slice($stack, 0, 5));
    }

    public function reset(): void
    {
        parent::reset();
        $this->calls = [];
    }

    public function report(string $label): void
    {
        foreach ($this->calls as $table => $groups) {
            $byCaller = [];
            $duplicates = [];
            foreach ($groups as $calls) {
                foreach (array_unique($calls) as $caller) {
                    $byCaller[$caller] = ($byCaller[$caller] ?? 0) + 1;
                }
                if (count($calls) > 1) {
                    $callers = implode(' | ', array_unique($calls));
                    $duplicates[$callers] = ($duplicates[$callers] ?? 0) + count($calls) - 1;
                }
            }
            foreach ($duplicates as $callers => $count) {
                fprintf(STDERR, "DUP %s %s %d %s\n", $label, $table, $count, $callers);
            }
            foreach ($byCaller as $caller => $count) {
                if ($count >= 3) {
                    fprintf(STDERR, "SERIES %s %s %d %s\n", $label, $table, $count, $caller);
                }
            }
        }
    }
}
