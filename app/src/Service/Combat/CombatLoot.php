<?php

namespace App\Service\Combat;

/** Part transportable, avant répartition entre les flottes victorieuses. */
final class CombatLoot
{
    public static function cargo(array $stocks, int $space, float $ratio, ?float $protectedRatio = null): array
    {
        $available = [];
        foreach ($stocks as $slug => $row) {
            $protected = $protectedRatio === null ? $row['protectedCapacity'] : $row['capacity'] * $protectedRatio;
            $available[$slug] = max(0, (int) floor(($row['stock'] - $protected) * $ratio));
        }
        $total = array_sum($available);
        if ($total <= $space) return $available;

        $cargo = [];
        $fractions = [];
        foreach ($available as $slug => $amount) {
            $exact = $amount * $space / $total;
            $cargo[$slug] = (int) floor($exact);
            $fractions[$slug] = $exact - $cargo[$slug];
        }
        uksort($fractions, static fn (string $a, string $b): int => ($fractions[$b] <=> $fractions[$a]) ?: strcmp($a, $b));
        foreach (array_slice(array_keys($fractions), 0, $space - array_sum($cargo)) as $slug) {
            ++$cargo[$slug];
        }
        return $cargo;
    }
}
