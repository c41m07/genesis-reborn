<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

final class VoraclysHealth
{
    public const RECOVERY_PER_HOUR = 1;

    /** Vie en pourcentage du maximum au dernier changement d’état. Une origine nulle suspend la récupération. */
    public static function percentageAt(float $health, ?\DateTimeImmutable $restingSince, \DateTimeImmutable $at): float
    {
        if (!is_finite($health) || $health < 0 || $health > 100) {
            throw new \DomainException('La vie de Voraclys doit être comprise entre 0 et 100 %.');
        }
        if ($health === 0.0 || $health === 100.0 || $restingSince === null) {
            return $health;
        }

        // Repartir du même instant conserve les fractions et rend deux lectures sans effet sur la suivante.
        $seconds = max(0, $at->getTimestamp() - $restingSince->getTimestamp());
        return min(100.0, $health + $seconds * self::RECOVERY_PER_HOUR / 3600);
    }
}
