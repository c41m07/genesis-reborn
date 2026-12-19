<?php

namespace App\Service\Colony;

use App\Entity\{Planet, PlayerUniverse};
use App\Service\Catalog\GameCatalog;
use App\Service\Fleet\IntergalacticNavigation;
use App\Service\Combat\TechnologyEffectCalculator;
use App\Service\Requirement\RequirementChecker;

final class CatalogueInsights
{
    public function __construct(
        private GameCatalog $catalog,
        private ResourceService $resources,
        private RequirementChecker $requirements,
        private TechnologyEffectCalculator $technologyEffects,
        private \App\Service\Requirement\CatalogAccess $access,
    )
    {
    }

    public function benefits(
        array $definition,
        string $group,
        ?int $target,
        Planet $planet,
        array $levels,
        array $technologies,
        ?CatalogueProductionContext $context = null,
    ): array
    {
        $tier = (string) ($definition['_tier'] ?? 'basic');
        $factor = GameCatalog::tierFactor($tier);
        $slug = $definition['slug'];
        if ($group === 'buildings') {
            $context?->assertPlanet($planet);
            // Sans projection, les deux lectures utilisent les rangs acquis, jamais la file.
            $rankedLevels = $levels[$slug] ?? [];
            if (is_numeric($rankedLevels)) {
                $rankedLevels = ['basic' => (int) $rankedLevels];
            }
            if ($target !== null) {
                // Pour un gain, comparer uniquement le dernier niveau proposé.
                $rankedLevels[$tier] = max(0, $target - 1);
            }
            $levels[$slug] = $rankedLevels;
            $next = $levels;
            if ($target !== null) {
                $next[$slug][$tier] = $target;
            }
            if (isset($definition['production_resource'])) {
                $benefitResource = $definition['production_resource'];
                $production = $this->resources->rate($planet, $benefitResource, 0, $levels, $context) * 3600;
                $result = [[
                    'label' => 'Production ' . $this->resourceComplement($benefitResource),
                    'short_label' => 'Production nominale',
                    'before' => $production,
                    'after' => $target === null ? $production : $this->resources->rate($planet, $benefitResource, 0, $next, $context) * 3600,
                    'unit' => '/ h',
                ]];
                $beforeUse = $this->resources->factoryConsumption($planet, $slug, $levels, $context);
                $afterUse = $target === null ? $beforeUse : $this->resources->factoryConsumption($planet, $slug, $next, $context);
                foreach (['electricity' => 'Consommation électrique', 'hydrogen' => 'Consommation d’hydrogène'] as $resource => $label) {
                    $usesResource = match ($resource) {
                        'electricity' => $benefitResource !== 'electricity' && ($definition['electricity_use_per_level'] ?? $this->catalog->rules()['factory_electricity_use_per_level']) > 0,
                        'hydrogen' => $benefitResource === 'antimatter' && ($definition['hydrogen_per_output'] ?? $this->catalog->rules()['antimatter_hydrogen_per_unit']) > 0,
                    };
                    if ($usesResource || max($beforeUse[$resource], $afterUse[$resource]) > 0) {
                        $result[] = [
                            'label' => $label,
                            'short_label' => CatalogueEffectLabels::CONSUMPTION[$resource],
                            'before' => $beforeUse[$resource] * 3600,
                            'after' => $afterUse[$resource] * 3600,
                            'unit' => '/ h',
                            'consumption' => true,
                        ];
                    }
                }
                // Une centrale ou une raffinerie peut aussi accueillir des unités civiles du même rang.
                if (in_array($benefitResource, ['electricity', 'hydrogen'], true)) {
                    $ships = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe)['catalog']['ships'];
                    foreach ($ships as $shipSlug => $ship) {
                        $economic = $ship['economic_unit'] ?? null;
                        if (($economic['capacity_building'] ?? null) !== $slug || !in_array($tier, GameCatalog::availableTiers($ship), true)) {
                            continue;
                        }
                        $label = match ($shipSlug) {
                            'solar_satellite' => 'Places de satellites',
                            'hydrogen_collector' => 'Places de récolteurs',
                            default => 'Places : ' . $this->catalog->withTier($ship, $tier)['label'],
                        };
                        $result[] = [
                            'label' => $label,
                            'before' => EconomicUnitCapacity::slotsAtBuildingLevel((int) ($rankedLevels[$tier] ?? 0), $economic),
                            'after' => EconomicUnitCapacity::slotsAtBuildingLevel((int) ($next[$slug][$tier] ?? 0), $economic),
                            'unit' => 'places',
                        ];
                    }
                }
                return $result;
            }
            if (isset($definition['storage_resource'])) {
                $benefitResource = $definition['storage_resource'];
                $capacity = $this->resources->capacity($planet, $benefitResource, $levels);
                $nextCapacity = $target === null ? $capacity : $this->resources->capacity($planet, $benefitResource, $next);
                $protected = max(0.0, min(1.0, (float) ($this->catalog->rules()['combat_loot_protected_storage_ratio'] ?? 0.1)));
                $protected = $context?->protectedRatio($benefitResource, $protected) ?? $protected;
                return [[
                    'label' => 'Stockage ' . $this->resourceComplement($benefitResource),
                    'short_label' => 'Capacité de stockage',
                    'before' => $capacity,
                    'after' => $nextCapacity,
                    'unit' => '',
                ], [
                    'label' => 'Seuil protégé du pillage',
                    'short_label' => 'Seuil protégé',
                    'before' => $capacity * $protected,
                    'after' => $nextCapacity * $protected,
                    'unit' => 'unités',
                ]];
            }
            if (in_array($slug, ['lab', 'shipyard'], true)) {
                $maxLevel = max(1, (int) ($definition['max_level'] ?? 25));
                $afterRanks = $next[$slug];
                $cap = $this->catalog->operationTimeReductionCap($slug === 'lab' ? 'technologies' : 'ships');
                $before = GameCatalog::infrastructureBonus($levels[$slug] ?? [], $cap, $maxLevel, $this->catalog->rules()['building_level_growth'] ?? []);
                $after = GameCatalog::infrastructureBonus($afterRanks, $cap, $maxLevel, $this->catalog->rules()['building_level_growth'] ?? []);
                return [[
                    'label' => $slug === 'lab' ? 'Réduction du temps de recherche' : 'Réduction du temps de construction des vaisseaux',
                    'short_label' => $slug === 'lab' ? CatalogueEffectLabels::RESEARCH_TIME_REDUCTION : CatalogueEffectLabels::SHIP_TIME_REDUCTION,
                    'before' => $before,
                    'after' => $after,
                    'unit' => '%',
                ]];
            }
            if ($slug === 'fortress') {
                $effect = $definition['effect'] ?? [];
                if (($effect['targets'] ?? null) !== 'ground_defenses' || ($effect['stat'] ?? null) !== 'hp') {
                    return [];
                }
                // Le combat et la fiche utilisent le plafond du bunker de cet univers.
                $maxLevel = max(1, (int) ($definition['max_level'] ?? 25));
                $afterRanks = $next[$slug];
                $cap = (float) ($effect['max_bonus'] ?? 25);
                return [[
                    'label' => 'Structure supplémentaire des défenses',
                    'short_label' => 'Structure des défenses',
                    'before' => GameCatalog::infrastructureBonus($levels[$slug] ?? [], $cap, $maxLevel, $this->catalog->rules()['building_level_growth'] ?? []),
                    'after' => GameCatalog::infrastructureBonus($afterRanks, $cap, $maxLevel, $this->catalog->rules()['building_level_growth'] ?? []),
                    'unit' => '%',
                ]];
            }
        }
        if ($group === 'technologies') {
            return $this->technologyBenefits($definition, $target, $technologies, $planet);
        }
        if ($group === 'ships') {
            $definition = $this->technologyEffects->applyToShips([$definition], $technologies, $planet->solarSystem->galaxy->universe)[0];
            $shipBenefits = [
                ['text' => 'Vos recherches sont incluses.'],
            ];
            if (isset($definition['economic_unit'])) {
                $economic = $definition['economic_unit'];
                $shipBenefits[] = ['label' => CatalogueEffectLabels::UNIT_PRODUCTION, 'stat' => 'economic_production',
                    'value' => $this->resources->economicUnitRate($planet, $definition, $context) * 3600,
                    'unit' => $economic['resource'] === 'hydrogen' ? 'H / h' : 'E / h'];
            }
            $primary = $this->primaryAttackBenefit($definition);
            $primary['summary']['description'] = 'Arme principale, avant précision, contres et tirs bonus';
            $shipBenefits[] = $primary;
            foreach (CatalogueEffectLabels::UNIT_COMBAT as $stat => [$label, $unit]) {
                if ($stat !== 'base_attack') {
                    $shipBenefits[] = ['label' => $label, 'value' => $definition[$stat] ?? 0, 'unit' => $unit];
                }
            }
            if (isset($definition['secondary_attack'])) {
                $shipBenefits[] = ['label' => CatalogueShipStats::SECONDARY_ATTACK, 'value' => $definition['secondary_attack'], 'unit' => 'par tir'];
            }
            array_push($shipBenefits, ...CatalogueShipStats::armamentDetails($definition));
            if ($definition['mobile'] ?? true) {
                foreach (CatalogueShipStats::MOBILITY as $stat => [$label, $unit, $decimals]) {
                    $shipBenefits[] = ['label' => $label, 'stat' => $stat, 'value' => $definition[$stat] ?? 0,
                        'unit' => $unit, 'decimals' => $decimals, 'trim_decimals' => true];
                }
            } else {
                $shipBenefits[] = ['text' => 'Installation fixe : ni trajet, ni fret.'];
            }
            foreach ($shipBenefits as &$benefit) {
                if (isset($benefit['value']) && !isset($benefit['decimals'])) {
                    $benefit['decimals'] = (float) $benefit['value'] === floor((float) $benefit['value']) ? 0 : 2;
                }
            }
            unset($benefit);

            return $shipBenefits;
        }
        if ($group === 'defenses') {
            $universe = $planet->solarSystem->galaxy->universe;
            $effective = $this->technologyEffects->groundDefenseProfile($definition, $technologies, $universe, $levels['fortress'] ?? []);
            $result = [
                ['text' => 'Vos recherches et le bunker sont inclus.'],
                $this->primaryAttackBenefit($effective),
                ['label' => CatalogueDefenseStats::MAIN_SHOTS, 'text' => ($effective['shots_min'] ?? 0) . '–' . ($effective['shots_max'] ?? 0) . ' par round'],
            ];
            foreach (CatalogueDefenseStats::PERFORMANCE as $key => [$label, $unit]) {
                if ($key === 'base_attack') {
                    continue;
                }
                $value = $effective[$key] ?? 0;
                $result[] = ['label' => $label,
                    'value' => $value, 'unit' => $unit, 'decimals' => (float) $value === floor((float) $value) ? 0 : 2];
            }
            if (($extraShot = CatalogueDefenseStats::extraShotBenefit($effective)) !== null) {
                $result[] = $extraShot;
            }
            $result[] = ['label' => CatalogueDefenseStats::REBUILD,
                'value' => $this->technologyEffects->defenseRebuildPercent($technologies['automated_defense_repair'] ?? []),
                'unit' => '%', 'decimals' => 2];
            return $result;
        }
        return [];
    }

    private function resourceComplement(string $resource): string
    {
        $label = mb_strtolower($this->catalog->rules()['resources'][$resource]);

        return in_array($resource, ['electricity', 'hydrogen', 'antimatter'], true) ? 'd’' . $label : 'de ' . $label;
    }

    private function primaryAttackBenefit(array $definition): array
    {
        // Le catalogue projette des tirs principaux avec recherches, avant précision, contre ou tirs bonus.
        $perShot = $definition['base_attack'] ?? 0;
        $average = CatalogueShipStats::averagePrimaryAttack($definition);

        return [
            'label' => CatalogueEffectLabels::UNIT_COMBAT['base_attack'][0],
            'stat' => 'base_attack',
            'value' => $perShot,
            'unit' => '',
            'decimals' => (float) $perShot === floor((float) $perShot) ? 0 : 2,
            'summary' => [
                'label' => CatalogueEffectLabels::AVERAGE_ATTACK,
                'value' => $average,
                'unit' => 'par round',
                'decimals' => (float) $average === floor($average) ? 0 : 2,
            ],
        ];
    }

    /** Prépare les effets de recherche sans prendre les niveaux payés pour des niveaux acquis. */
    public function researchProjection(array $definition, Planet $planet, array $acquired, array $queued, ?int $target): array
    {
        return $this->levelProjection($definition, $acquired, $queued, $target,
            fn (array $ranks): array => $this->technologyBenefits($definition, null, $ranks, $planet, cumulative: true),
            in_array($definition['effect']['type'] ?? null, ['stat_bonus', 'cost_discount', 'time_discount', 'extra_shot_chance', 'defense_rebuild'], true));
    }

    /** Les niveaux en file ne modifient jamais les niveaux installés ni le débit réel. */
    public function buildingProjection(array $definition, Planet $planet, array $acquired, array $queued, ?int $target, ?CatalogueProductionContext $context): array
    {
        return $this->levelProjection($definition, $acquired, $queued, $target,
            fn (array $ranks): array => $this->benefits($definition, 'buildings', null, $planet, $ranks, [], $context),
            in_array($definition['slug'], ['lab', 'shipyard', 'fortress'], true));
    }

    private function levelProjection(array $definition, array $acquired, array $queued, ?int $target, callable $benefits, bool $showLimits): array
    {
        $slug = $definition['slug'];
        $tier = $definition['_tier'];
        $actualLevels = $acquired[$slug] ?? [];
        $actualLevels = is_numeric($actualLevels) ? ['basic' => (int) $actualLevels] : $actualLevels;
        $afterQueue = $actualLevels;
        foreach ($queued[$slug] ?? [] as $rank => $level) {
            $afterQueue[$rank] = max((int) ($afterQueue[$rank] ?? 0), $level);
        }
        $afterTarget = $afterQueue;
        if ($target !== null) {
            $afterTarget[$tier] = $target;
        }

        $read = fn (array $ranks): array => array_column($benefits(array_replace($acquired, [$slug => $ranks])), null, 'label');
        $actual = $read($actualLevels);
        $pending = $afterQueue !== $actualLevels ? $read($afterQueue) : $actual;
        $proposed = $target !== null ? $read($afterTarget) : $pending;
        $rows = [];
        foreach ($actual + $pending + $proposed as $label => $row) {
            $numeric = isset($row['before']);
            $rows[] = [
                'label' => $label,
                'short_label' => $row['short_label'] ?? $label,
                'unit' => $row['unit'] ?? '',
                'numeric' => $numeric,
                'acquired' => $actual[$label]['before'] ?? $actual[$label]['text'] ?? 0,
                'after_queue' => $pending[$label]['before'] ?? $pending[$label]['text'] ?? 0,
                'after_target' => $proposed[$label]['before'] ?? $proposed[$label]['text'] ?? 0,
            ];
        }

        // Les plafonds des bonus reprennent le calcul de la famille aux niveaux maximums de ses rangs.
        $limits = [];
        if ($showLimits) {
            $maximumLevels = [];
            foreach (GameCatalog::availableTiers($definition) as $rank) {
                $maximumLevels[$rank] = $definition['effect']['tier_max_levels'][$rank] ?? $definition['max_level'];
            }
            $limits = array_values($read($maximumLevels));
        }

        return ['rows' => $rows, 'limits' => $limits, 'has_queue' => $afterQueue !== $actualLevels, 'target' => $target];
    }

    private function technologyBenefits(
        array $definition,
        ?int $target,
        array $levels,
        Planet $planet,
        bool $cumulative = false,
    ): array
    {
        $effect = $definition['effect'] ?? [];
        $slug = $definition['slug'];
        $tier = (string) ($definition['_tier'] ?? 'basic');
        $ranks = $levels[$slug] ?? [];
        if (is_numeric($ranks)) {
            $ranks = ['basic' => (int) $ranks];
        }
        if ($target !== null) {
            $target = min($target, (int) ($effect['tier_max_levels'][$tier] ?? $definition['max_level'] ?? $target));
            // Compare uniquement le niveau proposé au dernier niveau déjà programmé.
            $ranks[$tier] = max(0, $target - 1);
        }
        $afterRanks = $ranks;
        if ($target !== null) {
            $afterRanks[$tier] = $target;
        }
        $type = $effect['type'] ?? null;
        if ($type === 'intergalactic_navigation') {
            $level = $afterRanks[$tier] ?? 0;
            if ($level > 1) {
                $percent = str_replace('.', ',', (string) (100 * IntergalacticNavigation::crossingFactor($level)));
                return [[
                    'label' => 'Traversée intergalactique',
                    'short_label' => 'Durée entre portes',
                    'text' => $percent.' % du temps de référence',
                    'short_text' => $percent.' %',
                ]];
            }
            return [[
                'label' => 'Traversée intergalactique',
                'short_label' => 'Corridors ouverts',
                'text' => ($afterRanks[$tier] ?? 0) >= 1 ? 'Accès permanent dans cet univers' : 'Non acquis',
                'short_text' => ($afterRanks[$tier] ?? 0) >= 1 ? 'Accès permanent' : 'Non acquis',
            ]];
        }
        if (in_array($slug, ['signature_masking', 'intelligence_countermeasures', 'tactical_intelligence'], true)) {
            // L’espionnage arrondit la somme des niveaux pondérés des trois rangs.
            $effectiveLevel = static function (array $ranks): int {
                $value = 0.0;
                foreach (GameCatalog::TIERS as $rank) {
                    $value += (int) ($ranks[$rank] ?? 0) * GameCatalog::tierFactor($rank);
                }
                return max(0, (int) round($value));
            };
            $before = $effectiveLevel($ranks);
            $after = $effectiveLevel($afterRanks);
            $settings = $this->catalog->all('espionage');
            if ($slug === 'tactical_intelligence') {
                return [[
                    'label' => 'Score de renseignement de vos sondes',
                    'short_label' => 'Score de vos sondes',
                    'before' => $before,
                    'after' => $after,
                    'unit' => 'points',
                ], [
                    'label' => 'Score de renseignement des sondes adverses',
                    'short_label' => 'Score des sondes adverses',
                    'before' => -$before,
                    'after' => -$after,
                    'unit' => 'points',
                ], [
                    'label' => 'Préavis théorique des attaques entrantes',
                    'short_label' => 'Préavis d’attaque',
                    'before' => \App\Service\Fleet\AttackDetection::warningSeconds(array_sum($ranks), PHP_INT_MAX) / 60,
                    'after' => \App\Service\Fleet\AttackDetection::warningSeconds(array_sum($afterRanks), PHP_INT_MAX) / 60,
                    'unit' => 'min',
                ]];
            }
            $weight = (int) $settings[$slug === 'signature_masking' ? 'stealth_weight' : 'intelligence_countermeasures_weight'];
            $sign = $slug === 'signature_masking' ? -1 : 1;
            return [[
                'label' => $slug === 'signature_masking' ? 'Risque de détection de vos sondes' : 'Détection des sondes adverses',
                'short_label' => $slug === 'signature_masking' ? 'Détection de vos sondes' : 'Détection des sondes adverses',
                'before' => $sign * $weight * $before,
                'after' => $sign * $weight * $after,
                'unit' => 'points de %',
            ]];
        }
        if ($type === 'stat_bonus') {
            $cap = (float) ($effect['max_bonus'] ?? 0);
            $before = $this->catalog->technologyBonus($definition, $ranks, $cap);
            $after = $this->catalog->technologyBonus($definition, $afterRanks, $cap);
            $formula = $effect['formula'] ?? 'flat';
            $result = [];
            foreach ($effect['stats'] ?? [$effect['stat'] ?? null] as $stat) {
                if (!is_string($stat)) {
                    continue;
                }
                $label = match ($stat) {
                    'hp', 'shield', 'precision', 'tracking', 'evasion', 'signature' => CatalogueEffectLabels::UNIT_COMBAT[$stat][0],
                    'base_attack' => 'Dégâts des armes',
                    'shots_min' => 'Tirs minimum',
                    'shots_max' => 'Tirs maximum',
                    'speed_system' => CatalogueEffectLabels::LOCAL_SPEED,
                    'speed_galaxy' => CatalogueEffectLabels::INTERSYSTEM_SPEED,
                    'fuel_capacity' => CatalogueEffectLabels::FUEL_CAPACITY,
                    'cargo_capacity' => CatalogueEffectLabels::CARGO_CAPACITY,
                    default => $stat,
                };
                $factor = ($formula === 'percent' ? 100 : 1) * (($effect['direction'] ?? 'increase') === 'decrease' ? -1 : 1);
                $scope = match ($effect['targets'] ?? '') {
                    'all_combat_units' => 'des vaisseaux et défenses',
                    'all_ships' => 'des vaisseaux',
                    'combat_ships' => 'des vaisseaux armés',
                    default => '',
                };
                $result[] = [
                    'label' => in_array($stat, ['speed_system', 'speed_galaxy', 'fuel_capacity', 'cargo_capacity'], true)
                        ? $label : trim($label . ' ' . $scope),
                    'short_label' => $label,
                    'before' => $before * $factor,
                    'after' => $after * $factor,
                    'unit' => $formula === 'percent' ? '%' : '',
                ];
            }
            // Le tableau cumulé inclut les autres rangs. Le gain du niveau ne montre que les effets de ce rang.
            if (isset($effect['travel_fuel_reduction_max']) && ($cumulative || ($effect['travel_fuel_reduction_weights'][$tier] ?? 0) > 0)) {
                $result[] = [
                    'label' => 'Économie de carburant en trajet (hors orbite)',
                    'short_label' => 'Économie de carburant en trajet',
                    'before' => 100 * $this->catalog->travelFuelResearchReduction($definition, $ranks),
                    'after' => 100 * $this->catalog->travelFuelResearchReduction($definition, $afterRanks),
                    'unit' => '%',
                ];
            }
            return $result;
        }
        if (in_array($type, ['time_discount', 'cost_discount'], true)) {
            $cap = $type === 'time_discount' ? $this->catalog->operationTimeReductionCap('buildings') : (float) ($this->catalog->rules()['cost_reduction_max_percent'] ?? 40);
            $before = $this->catalog->technologyBonus($definition, $ranks, $cap);
            $after = $this->catalog->technologyBonus($definition, $afterRanks, $cap);
            [$label, $shortLabel] = match ([$type, $effect['targets'] ?? '']) {
                ['time_discount', 'buildings'] => ['Réduction du temps de construction des bâtiments', CatalogueEffectLabels::BUILDING_TIME_REDUCTION],
                ['cost_discount', 'buildings'] => ['Réduction du coût de construction des bâtiments', CatalogueEffectLabels::BUILDING_COST_REDUCTION],
                ['time_discount', 'ships'] => ['Réduction du temps de construction des vaisseaux', CatalogueEffectLabels::SHIP_TIME_REDUCTION],
                ['cost_discount', 'ships'] => ['Réduction du coût de construction des vaisseaux', CatalogueEffectLabels::SHIP_COST_REDUCTION],
                default => $type === 'time_discount'
                    ? ['Réduction du temps de construction', 'Durée de construction réduite']
                    : ['Réduction du coût de construction', 'Coût de construction réduit'],
            };
            return [[
                'label' => $label,
                'short_label' => $shortLabel,
                'before' => $before,
                'after' => $after,
                'unit' => '%',
            ]];
        }
        if ($type === 'extra_shot_chance') {
            $cap = (float) ($effect['max_bonus'] ?? 0.5);
            return [[
                'label' => 'Chance de tir supplémentaire',
                'short_label' => CatalogueEffectLabels::EXTRA_SHOT_CHANCE,
                'before' => $this->catalog->technologyBonus($definition, $ranks, $cap) * 100,
                'after' => $this->catalog->technologyBonus($definition, $afterRanks, $cap) * 100,
                'unit' => '%',
            ]];
        }
        if ($type === 'defense_rebuild') {
            $cap = (float) ($this->catalog->rules()['defense_rebuild_max_percent'] ?? 40);
            return [[
                'label' => 'Reconstruction des défenses détruites',
                'short_label' => CatalogueEffectLabels::DEFENSE_REBUILD,
                'before' => $this->catalog->technologyBonus($definition, $ranks, $cap),
                'after' => $this->catalog->technologyBonus($definition, $afterRanks, $cap),
                'unit' => '%',
            ]];
        }
        if ($type === 'planet_limit') {
            $limit = (int) $this->catalog->forUniverse($planet->solarSystem->galaxy->universe)['limits']['max_planets'];
            $before = GameCatalog::colonyLimit($ranks, $effect, $limit);
            $after = GameCatalog::colonyLimit($afterRanks, $effect, $limit);
            return [[
                'label' => 'Limite totale de planètes',
                'short_label' => 'Limite de planètes',
                'before' => $before,
                'after' => $after,
                'unit' => 'planètes',
            ]];
        }
        return [];
    }

    public function unlocks(
        string $group,
        string $slug,
        int $target,
        string $sourceTier = 'basic',
        ?\App\Entity\Universe $universe = null,
    ): array
    {
        $catalog = $universe ? $this->catalog->forUniverse($universe)['catalog'] : [];
        return array_values($this->unlocksForTargets($group, [$slug => [$sourceTier => $target]], $catalog)[$slug][$sourceTier] ?? []);
    }

    /** @param array<string,array<string,int>> $targets Niveaux visés par famille et par rang. */
    public function unlocksForTargets(string $group, array $targets, array $catalog): array
    {
        if (!in_array($group, ['buildings', 'technologies'], true)) {
            return [];
        }
        $result = [];
        foreach ([
            'buildings',
            'technologies',
            'ships',
            'defenses',
        ] as $kind) {
            foreach ($catalog[$kind] ?? $this->catalog->all($kind) as $candidate) {
                if (!$this->catalog->isAvailable($candidate)) {
                    continue;
                }
                foreach (GameCatalog::availableTiers($candidate) as $tier) {
                    foreach ($this->requirements->forTier($candidate, $tier)[$group] ?? [] as $requirement) {
                        $slug = $requirement['slug'];
                        $sourceTier = $requirement['tier'] ?? 'basic';
                        $target = $targets[$slug][$sourceTier] ?? null;
                        if ($target === null || (int) $requirement['level'] > $target) {
                            continue;
                        }
                        $definition = $this->catalog->withTier($candidate, $tier);
                        $result[$slug][$sourceTier][$kind . ':' . $candidate['slug'] . ':' . $tier] = [
                            'group' => $kind,
                            'slug' => $candidate['slug'],
                            'tier' => $tier,
                            'tierLabel' => $definition['_tier_label'],
                            'label' => $definition['label'],
                            'requiredLevel' => $requirement['level'],
                        ];
                    }
                }
            }
        }
        return $result;
    }

    public function tree(
        array $levels,
        array $technologies,
        ?PlayerUniverse $membership = null,
        ?Planet $planet = null,
    ): array
    {
        $nodes = [];
        $depths = [];
        $visiting = [];
        $catalog = $membership ? $this->catalog->forUniverse($membership->universe)['catalog'] : [];
        // Construire tous les liens avant les profondeurs : un prérequis peut être déclaré plus loin dans le catalogue.
        foreach ([
            'buildings',
            'technologies',
            'ships',
            'defenses',
        ] as $kind) {
            foreach (GameCatalog::TIERS as $tier) {
                foreach ($catalog[$kind] ?? $this->catalog->all($kind) as $slug => $base) {
                    if (!$this->catalog->isAvailable($base) || !in_array($tier, GameCatalog::availableTiers($base), true)) {
                        continue;
                    }
                    $key = $kind . ':' . $slug . '-' . $tier;
                    $nodes[$key] = $this->technologyNode($kind, $slug, $tier, $base, $levels, $technologies, $catalog, $membership, $planet);
                }
            }
        }
        // Réutiliser les profondeurs connues et refuser les cycles plutôt que masquer un catalogue invalide.
        $depth = function (string $key) use (&$depth, &$depths, &$visiting, $nodes): int {
            if (isset($depths[$key])) {
                return $depths[$key];
            }
            if (isset($visiting[$key])) {
                throw new \LogicException('Cycle dans l’arbre technologique : ' . $key);
            }
            $visiting[$key] = true;
            $parentDepths = [];
            foreach ($nodes[$key]['parents'] as $parent) {
                if (isset($nodes[$parent])) {
                    $parentDepths[] = $depth($parent);
                }
            }
            unset($visiting[$key]);
            return $depths[$key] = $parentDepths ? max($parentDepths) + 1 : 0;
        };
        $columns = [];
        $lookup = static fn (string $candidate): ?array => $nodes[$candidate] ?? null;
        foreach ($nodes as $key => $node) {
            $node['depth'] = $depth($key);
            $node['recommendation'] = TechnologyGuideStep::resolve($key, $lookup);
            $columns[$node['depth']][] = $node;
        }
        ksort($columns);
        return $columns;
    }

    /** Ne prépare que l’objectif suivi et ses prérequis utiles, jamais une vue complète du Guide. */
    public function goalSummary(
        PlayerUniverse $membership,
        Planet $planet,
        string $group,
        string $slug,
        string $tier,
        array $levels,
        array $technologies,
    ): ?array {
        $catalog = $this->catalog->forUniverse($membership->universe)['catalog'];
        $nodes = [];
        $lookup = function (string $key) use (&$nodes, $catalog, $levels, $technologies, $membership, $planet): ?array {
            if (array_key_exists($key, $nodes)) {
                return $nodes[$key];
            }
            [$group, $slug, $tier] = preg_split('/[:-]/', $key);
            $definition = $catalog[$group][$slug] ?? null;
            return $nodes[$key] = $definition === null ? null : $this->technologyNode(
                $group, $slug, $tier, $definition, $levels, $technologies, $catalog, $membership, $planet,
            );
        };
        $key = $group . ':' . $slug . '-' . $tier;
        $node = $lookup($key);
        if ($node === null) {
            return null;
        }
        return [
            'label' => $node['definition']['label'],
            'tier' => $node['definition']['_tier_label'],
            'recommendation' => TechnologyGuideStep::resolve($key, $lookup),
        ];
    }

    private function technologyNode(
        string $kind,
        string $slug,
        string $tier,
        array $base,
        array $levels,
        array $technologies,
        array $catalog,
        ?PlayerUniverse $membership,
        ?Planet $planet,
    ): array {
        $key = $kind . ':' . $slug . '-' . $tier;
        $definition = $this->catalog->withTier($base, $tier);
        $requirements = $this->requirements->forTier($definition, $tier, 1);
        $prerequisites = [];
        $parents = [];
        foreach (['buildings' => $levels, 'technologies' => $technologies] as $group => $owned) {
            foreach ($requirements[$group] ?? [] as $requirement) {
                $requiredTier = $requirement['tier'] ?? 'basic';
                $have = (int) ($owned[$requirement['slug']][$requiredTier] ?? ($requiredTier === 'basic' && is_numeric($owned[$requirement['slug']] ?? null) ? $owned[$requirement['slug']] : 0));
                $requiredDefinition = $this->catalog->withTier($catalog[$group][$requirement['slug']] ?? $this->catalog->get($group, $requirement['slug']), $requiredTier);
                $prerequisites[] = [
                    'group' => $group,
                    'slug' => $requirement['slug'],
                    'tier' => $requiredTier,
                    'label' => $requiredDefinition['label'],
                    'level' => $requirement['level'],
                    'current' => $have,
                    'met' => $have >= (int) $requirement['level'],
                ];
                $parents[] = $group . ':' . $requirement['slug'] . '-' . $requiredTier;
            }
        }
        foreach ($requirements['ships'] ?? [] as $entry) {
            $shipSlug = is_array($entry) ? $entry['slug'] : $entry;
            $shipTier = is_array($entry) ? $entry['tier'] ?? 'basic' : 'basic';
            $parents[] = 'ships:' . $shipSlug . '-' . $shipTier;
            $ship = $this->catalog->withTier($catalog['ships'][$shipSlug] ?? $this->catalog->get('ships', $shipSlug), $shipTier);
            $met = !$this->requirements->check($this->requirements->forTier($ship, $shipTier), $levels, $technologies, [], $catalog ?: null);
            $prerequisites[] = [
                'group' => 'ships',
                'slug' => $shipSlug,
                'tier' => $shipTier,
                'label' => $ship['label'],
                'level' => null,
                'current' => null,
                'met' => $met,
            ];
        }
        $owned = $kind === 'buildings' ? $levels : ($kind === 'technologies' ? $technologies : []);
        $value = $owned[$slug] ?? 0;
        $acquired = $membership && $planet && $this->access->acquired($membership, $planet, $kind, $slug, $tier);
        $available = (!$membership || $this->access->isCurrent($membership))
            && ($acquired || !$this->requirements->check($requirements, $levels, $technologies, [], $catalog ?: null));
        $level = is_array($value) ? (int) ($value[$tier] ?? 0) : ($tier === 'basic' ? (int) $value : 0);
        $maximum = (int) ($definition['effect']['tier_max_levels'][$tier] ?? $definition['max_level'] ?? PHP_INT_MAX);
        $localRequirement = null;
        if ($kind === 'technologies' && $level < $maximum && !$this->access->hasLocalResearchLaboratory($levels, $tier)) {
            // Un accès de recherche appartient à l’empire, mais chaque lancement exige un labo sur place.
            $laboratory = $this->catalog->withTier($catalog['buildings']['lab'] ?? $this->catalog->get('buildings', 'lab'), $tier);
            $localRequirement = [
                'group' => 'buildings', 'slug' => 'lab', 'tier' => $tier, 'label' => $laboratory['label'],
                'level' => 1, 'current' => 0, 'met' => false,
            ];
        }

        return [
            'group' => $kind,
            'key' => $key,
            'definition' => $definition,
            'tier' => $tier,
            'slug' => $slug,
            'level' => $level,
            'prerequisites' => $prerequisites,
            'parents' => array_values(array_unique($parents)),
            'acquired' => (bool) $acquired,
            'available' => $available,
            'localRequirement' => $localRequirement,
            'maximum' => $maximum,
            'canAdvance' => $available && $localRequirement === null && $level < $maximum,
        ];
    }
}
