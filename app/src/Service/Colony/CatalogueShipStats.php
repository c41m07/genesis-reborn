<?php

namespace App\Service\Colony;

/** Définitions partagées par la carte du chantier et la fiche détaillée du même rang. */
final class CatalogueShipStats
{
    public const PRIMARY_ATTACK = CatalogueEffectLabels::UNIT_COMBAT['base_attack'][0];
    public const SECONDARY_ATTACK = 'Attaque secondaire';
    public const EXTRA_SHOT_CHANCE = CatalogueEffectLabels::EXTRA_SHOT_CHANCE;

    public const MOBILITY = [
        'speed_system' => [CatalogueEffectLabels::LOCAL_SPEED, 'indice', 2],
        'speed_galaxy' => [CatalogueEffectLabels::INTERSYSTEM_SPEED, 'indice', 2],
        'cargo_capacity' => [CatalogueEffectLabels::CARGO_CAPACITY, 'unités', 2],
        'fuel_capacity' => [CatalogueEffectLabels::FUEL_CAPACITY, 'unités', 2],
        'fuel_travel_system' => ['Carburant local', 'H / unité de distance', 6],
        'fuel_travel_galaxy' => ['Carburant intersystème', 'H / unité de distance', 6],
        'fuel_orbit' => ['Carburant en orbite', 'H / h', 6],
    ];

    public static function averagePrimaryAttack(array $unit): float
    {
        return ($unit['base_attack'] ?? 0) * (($unit['shots_min'] ?? 0) + ($unit['shots_max'] ?? 0)) / 2;
    }

    public static function armamentDetails(array $ship): array
    {
        $armed = (float) ($ship['base_attack'] ?? 0) > 0;
        $rows = [[
            'label' => CatalogueEffectLabels::MAIN_SHOTS,
            'text' => $armed ? self::range($ship['shots_min'] ?? 0, $ship['shots_max'] ?? null) . ' par round' : 'Aucun',
        ]];
        if ($armed) {
            // Les jets sont indépendants : on présente la probabilité d’au moins un tir bonus.
            $noExtraShot = 1.0;
            foreach ($ship['extra_shot_chances'] ?? [] as $chance) {
                $noExtraShot *= 1.0 - (float) $chance;
            }
            $rows[] = ['label' => self::EXTRA_SHOT_CHANCE, 'value' => (1.0 - $noExtraShot) * 100, 'unit' => '%', 'decimals' => 2];
        }
        if (isset($ship['secondary_attack'])) {
            $rows[] = ['label' => 'Tirs secondaires', 'text' => self::range($ship['secondary_shots_min'] ?? 0, $ship['secondary_shots_max'] ?? null) . ' par round'];
            $rows[] = ['label' => 'Écart de précision secondaire', 'value' => $ship['secondary_precision_modifier'] ?? 0, 'unit' => 'points'];
            if (isset($ship['secondary_target_category'])) {
                $rows[] = ['label' => 'Cibles secondaires', 'text' => match ($ship['secondary_target_category']) {
                    'light' => 'Vaisseaux légers',
                    'bomber' => 'Bombardiers',
                    'escort' => 'Escorteurs',
                    'heavy' => 'Vaisseaux lourds',
                    'capital' => 'Vaisseaux capitaux',
                    'support' => 'Vaisseaux de soutien',
                    default => $ship['secondary_target_category'],
                }];
            }
        }

        return $rows;
    }

    private static function range(int $min, ?int $max): string
    {
        return $min . '–' . ($max ?? $min);
    }
}
