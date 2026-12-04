<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

final class VoraclysHealth
{
    public const RECOVERY_PER_HOUR = 1;

    /** Vie en pourcentage du maximum au dernier changement d’état. Une origine nulle suspend la récupération. */
    public static function percentageAt(float $health, ?\DateTimeImmutable $restingSince, \DateTimeImmutable $at, int $recovery = self::RECOVERY_PER_HOUR): float
    {
        if (!is_finite($health) || $health < 0 || $health > 100) {
            throw new \DomainException('La vie de Voraclys doit être comprise entre 0 et 100 %.');
        }
        if ($health === 0.0 || $health === 100.0 || $restingSince === null) {
            return $health;
        }

        // Repartir du même instant conserve les fractions et rend deux lectures sans effet sur la suivante.
        $seconds = max(0, $at->getTimestamp() - $restingSince->getTimestamp());
        return min(100.0, $health + $seconds * $recovery / 3600);
    }

    /** Les apparitions historiques récupèrent toujours 1 % par heure. */
    public static function recovery(array $state): int
    {
        return $state['rules']['recovery_percent_per_hour'] ?? self::RECOVERY_PER_HOUR;
    }

    public static function at(array $state, \DateTimeImmutable $at): float
    {
        return self::percentageAt(
            $state['health'],
            isset($state['resting_since']) ? new \DateTimeImmutable('@'.$state['resting_since']) : null,
            $at,
            self::recovery($state),
        );
    }

    /** Le repos gagné reste calculé avec l’ancien barème jusqu’au basculement. */
    public static function carry(array $state, array $newRules, string $basis, ?float $selected, \DateTimeImmutable $at): float
    {
        $health = self::at($state, $at);

        return match ($basis) {
            'absolute' => min(100.0, $health * $state['rules']['max_health'] / $newRules['max_health']),
            'percent' => $health,
            'set_percent' => $selected ?? throw new \LogicException('Pourcentage de vie manquant.'),
            default => throw new \LogicException('Mode de report de vie inconnu.'),
        };
    }
}
