<?php

namespace App\Service\Colony;

/** Libellés partagés entre les cartes, les projections et les fiches du catalogue. */
final class CatalogueEffectLabels
{
    public const BUILDING_COST_REDUCTION = 'Coût réduit : bâtiments';
    public const SHIP_COST_REDUCTION = 'Coût réduit : vaisseaux';
    public const BUILDING_TIME_REDUCTION = 'Durée réduite : bâtiments';
    public const SHIP_TIME_REDUCTION = 'Durée réduite : vaisseaux';
    public const RESEARCH_TIME_REDUCTION = 'Durée réduite : recherches';
    public const DEFENSE_REBUILD = 'Défenses reconstruites';
    public const AVERAGE_ATTACK = 'Attaque moyenne';
    public const CARGO_CAPACITY = 'Capacité de fret';
    public const LOCAL_SPEED = 'Vitesse locale';
    public const INTERSYSTEM_SPEED = 'Vitesse intersystème';
    public const FUEL_CAPACITY = 'Réservoir d’hydrogène';
    public const UNIT_PRODUCTION = 'Production par unité active';
    public const CONSUMPTION = ['electricity' => 'Électricité consommée', 'hydrogen' => 'Hydrogène consommé'];
    public const DEPLOYMENT = [
        'active' => 'Unités actives',
        'reserved' => 'Places réservées',
        'inactive' => 'Unités inactives',
        'waiting_reservations' => 'Réservations en attente',
    ];
    public const MAIN_SHOTS = 'Tirs principaux';
    public const EXTRA_SHOT_CHANCE = 'Chance de tir bonus';
    public const UNIT_COMBAT = [
        'base_attack' => ['Attaque principale par tir', ''],
        'hp' => ['Structure', ''],
        'shield' => ['Bouclier', ''],
        'precision' => ['Précision', 'points'],
        'tracking' => ['Suivi de cible', 'points'],
        'evasion' => ['Esquive', 'points'],
        'signature' => ['Signature', ''],
    ];
}
