<?php

declare(strict_types=1);

namespace App\Service\Northpol;

final readonly class NorthpolOutcome
{
    public const VICTORIES_REQUIRED = 9;

    public const FIRST_TIER = 2;

    /** @param array<int,bool> $resolvedWaves */
    public function survived(array $resolvedWaves): bool
    {
        $victories = 0;
        for ($wave = 1; $wave <= NorthpolSchedule::WAVE_COUNT; ++$wave) {
            if (!array_key_exists($wave, $resolvedWaves) || !is_bool($resolvedWaves[$wave])) {
                // N’autoriser aucun départ tant que le dernier résultat valide ne peut pas être établi.
                return false;
            }

            if ($resolvedWaves[$wave]) {
                ++$victories;
            }
        }

        return $victories >= self::VICTORIES_REQUIRED;
    }

    /**
     * @param array<int,bool> $resolvedWaves Résultat collectif par numéro de vague ; les vagues reportées sont absentes.
     * @param list<int> $qualifyingWaves Vagues où ce joueur a réellement contribué aux combats, victoires ou défaites.
     */
    public function rewardTier(array $resolvedWaves, array $qualifyingWaves): ?int
    {
        if (!$this->survived($resolvedWaves)) {
            return null;
        }

        // Plusieurs flottes d’un même joueur peuvent combattre dans une vague ;
        // le palier personnel ne compte chaque vague résolue qu’une seule fois.
        $creditedWaves = [];
        foreach ($qualifyingWaves as $wave) {
            if (is_int($wave) && $wave >= 1 && $wave <= NorthpolSchedule::WAVE_COUNT) {
                $creditedWaves[$wave] = true;
            }
        }

        return match (true) {
            count($creditedWaves) >= 4 => 4,
            count($creditedWaves) === 3 => 3,
            count($creditedWaves) === self::FIRST_TIER => self::FIRST_TIER,
            default => null,
        };
    }
}
