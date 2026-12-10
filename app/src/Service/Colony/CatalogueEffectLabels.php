<?php

namespace App\Service\Colony;

/** Libellés communs aux gains des recherches et aux caractéristiques des vaisseaux. */
final class CatalogueEffectLabels
{
    public const LOCAL_SPEED = 'Vitesse locale';
    public const INTERSYSTEM_SPEED = 'Vitesse intersystème';
    public const FUEL_CAPACITY = 'Réservoir d’hydrogène';
    public const UNIT_PRODUCTION = 'Production par unité active';
    public const MAIN_SHOTS = 'Tirs principaux';
    public const EXTRA_SHOT_CHANCE = 'Chance de tir bonus';
    public const UNIT_COMBAT = [
        'base_attack' => ['Attaque par tir', ''],
        'hp' => ['Structure', ''],
        'shield' => ['Bouclier', ''],
        'precision' => ['Précision', 'points'],
        'tracking' => ['Suivi de cible', 'points'],
        'evasion' => ['Esquive', 'points'],
        'signature' => ['Signature', ''],
    ];

    public const CARGO_CAPACITY = 'Capacité de soute';
}
