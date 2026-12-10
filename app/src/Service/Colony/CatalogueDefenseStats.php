<?php

namespace App\Service\Colony;

use App\Service\Catalog\GameCatalog;

/** Nomenclature commune à la carte de défense et à sa fiche. */
final class CatalogueDefenseStats
{
    public const PERFORMANCE = [
        'base_attack' => ['Attaque principale par tir', ''],
        'hp' => ['Structure maximale', ''],
        'shield' => ['Bouclier maximal', ''],
        'precision' => ['Précision', 'points'],
        'tracking' => ['Suivi de cible', 'points'],
        'evasion' => ['Esquive', 'points'],
        'signature' => ['Signature', ''],
    ];

    public const MAIN_SHOTS = 'Tirs principaux par round';
    public const REBUILD = 'Taux actuel de reconstruction';

    /** @return array{label:string,value:float,unit:string,decimals:int}|null */
    public static function extraShotBenefit(array $effective): ?array
    {
        $withoutExtraShot = 1.0;
        foreach ($effective['extra_shot_chances'] ?? [] as $chance) {
            $withoutExtraShot *= 1.0 - (float) $chance;
        }
        $percent = (1.0 - $withoutExtraShot) * 100;

        return $percent > 0.0 && ($effective['base_attack'] ?? 0) > 0.0
            ? ['label' => 'Chance de tir supplémentaire', 'value' => $percent, 'unit' => '%', 'decimals' => 2]
            : null;
    }

    /** @return list<string> Familles de vaisseaux contre lesquelles la défense a un bonus. */
    public static function counteredShipLabels(GameCatalog $catalog, array $definition): array
    {
        $modifiers = $catalog->all('combat_modifiers')['modifiers'][$definition['slug']] ?? [];
        // L’ordre et les noms courts peuvent venir de la fiche du catalogue. Seul le moteur détermine
        // le périmètre du contre ; une famille présente ne devient pas pour autant une cible exclusive.
        $ordered = $definition['countered_ships'] ?? [];
        $ships = $catalog->all('ships');
        $labels = [];
        foreach (array_unique([...$ordered, ...array_keys($modifiers)]) as $slug) {
            if (($modifiers[$slug] ?? 1.0) <= 1.0 || !isset($ships[$slug])) {
                continue;
            }
            $index = array_search($slug, $ordered, true);
            $labels[] = $index !== false && isset($definition['countered_ship_labels'][$index])
                ? $definition['countered_ship_labels'][$index]
                : mb_strtolower($catalog->combatLabel($slug));
        }

        return $labels;
    }
}
