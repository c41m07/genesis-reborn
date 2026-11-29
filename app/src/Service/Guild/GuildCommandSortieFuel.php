<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\Fleet;

/** Le carburant financé par le Hall ne devient ni fret ni carburant privé. */
final class GuildCommandSortieFuel
{
    /**
     * Retire le carburant du Hall utilisé sur un segment de vol.
     * L’appelant vérifie le jeton et consomme l’étape dans la même transaction.
     */
    public static function burnSegment(Fleet $fleet, float $hallAboard, float $spent, float $privateReserve): void
    {
        if (!is_finite($spent) || $spent < 0.0 || $spent > $hallAboard) {
            throw new \DomainException('Consommation de sortie du Centre invalide.');
        }
        self::assertBalances($fleet, $hallAboard, $privateReserve);
        $fleet->reservedFuel = $privateReserve + ($hallAboard - $spent);
        $fleet->cargo['hydrogen'] = max($fleet->reservedFuel, (float) ($fleet->cargo['hydrogen'] ?? 0.0) - $spent);
    }

    /**
     * Le reliquat quitte la soute : son remboursement au seul Hall d’origine
     * ou son abandon doit partager la transaction de ce retrait.
     */
    public static function unload(Fleet $fleet, float $hallAboard, float $privateReserve): void
    {
        self::burnSegment($fleet, $hallAboard, $hallAboard, $privateReserve);
    }

    private static function assertBalances(Fleet $fleet, float $hallAboard, float $privateReserve): void
    {
        $cargo = (float) ($fleet->cargo['hydrogen'] ?? 0.0);
        $expected = $hallAboard + $privateReserve;
        $tolerance = max(1.0e-8, abs($expected) * PHP_FLOAT_EPSILON * 64);
        if (!is_finite($expected) || $hallAboard < 0.0 || $privateReserve < 0.0
            || !is_finite($cargo) || !is_finite($fleet->reservedFuel)
            || abs($fleet->reservedFuel - $expected) > $tolerance || $cargo < $expected - $tolerance) {
            throw new \DomainException('Réserves privée et collective incohérentes.');
        }
    }
}
