<?php

namespace App\Service\Colony;

use App\Entity\{Planet, PlayerUniverse, PlanetBuilding, PlayerTechnology, Fleet, FleetShip, PlanetDefense};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Northpol\NorthpolArrival;
use App\Service\Queue\{LiveQueueTiming, OperationCalculator, QueueService};
use App\Service\Requirement\CatalogAccess;
use Psr\Clock\ClockInterface;

final class ColonyView
{
    public function __construct(
        private GameRepository $repo,
        private GameCatalog $catalog,
        private ResourceService $resources,
        private QueueService $queueService,
        private OperationCalculator $calculator,
        private CatalogueInsights $insights,
        private CatalogueDetails $details,
        private CatalogAccess $access,
        private CatalogFilters $filters,
        private EmpireDetails $empireDetails,
        private \App\Service\Market\MarketTraffic $marketTraffic,
        private EconomicUnitCapacity $economicUnits,
        private ClockInterface $clock,
    )
    {
    }

    public function data(
        PlayerUniverse $membership,
        Planet $planet,
        bool $revealLockedItems = false,
        string $section = 'overview',
        bool $productionOnly = false,
    ): array
    {
        // La synchronisation peut terminer des commandes : lire les niveaux seulement après.
        $this->queueService->synchronize($membership);
        $buildings = $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $planet]);
        $technologies = $this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $membership]);
        $universeConfig = $this->catalog->forUniverse($membership->universe);
        $definitions = $universeConfig['catalog'];
        $missingResearchLaboratories = [];
        if ($section === 'technologies') {
            foreach (GameCatalog::TIERS as $tier) {
                if (!$this->access->hasLocalResearchLaboratory($buildings, $tier)) {
                    $missingResearchLaboratories[$tier] = $this->catalog->withTier($definitions['buildings']['lab'], $tier)['label'];
                }
            }
        }
        $cards = [];
        $targets = [];
        $filterOptions = [];
        $queues = [];
        $showLockedItems = $revealLockedItems || (bool) ($membership->player->preferences['showLockedItems'] ?? false);
        if ($section === 'tree') {
            return ['membership' => $membership, 'planet' => $planet, 'technology_tree' => $this->insights->tree($buildings, $technologies, $membership, $planet)];
        }
        $planetQueue = $this->repo->queue($planet);
        $queuedBuildingLevels = [];
        if ($section === 'buildings') {
            foreach ($planetQueue as $item) {
                if ($item->queueType === 'building' && $item->itemLevel !== null) {
                    $queuedBuildingLevels[$item->itemSlug][$item->tier] = max(
                        $queuedBuildingLevels[$item->itemSlug][$item->tier] ?? 0,
                        $item->itemLevel,
                    );
                }
            }
        }
        $idleFleets = $section === 'ships' ? $this->repo->all(Fleet::class, ['homePlanet' => $planet, 'playerUniverse' => $membership, 'status' => 'idle']) : [];
        $shipRows = $idleFleets === [] ? [] : $this->repo->all(FleetShip::class, ['fleet' => $idleFleets]);
        $ships = [];
        $cardShipQuantities = [];
        foreach ($shipRows as $ship) {
            $ships[$ship->slug][$ship->tier] = ($ships[$ship->slug][$ship->tier] ?? 0) + $ship->quantity;
            if ($ship->fleet->id === $idleFleets[0]->id) {
                $cardShipQuantities[$ship->slug][$ship->tier] = $ship->quantity;
            }
        }
        $defenses = $section === 'defenses' ? $this->repo->all(PlanetDefense::class, ['planet' => $planet]) : [];
        $defenseQuantities = [];
        foreach ($defenses as $defense) {
            $defenseQuantities[$defense->slug][$defense->tier] = $defense->quantity;
        }
        foreach (['building', 'shipyard'] as $type) {
            $sum = 0;
            foreach ($planetQueue as $queueItem) {
                if ($queueItem->queueType !== $type) {
                    continue;
                }
                $field = $type . 'QueueStartedAt';
                $start = $planet->{$field};
                $group = match ($type) {
                    'building' => 'buildings',
                    'research' => 'technologies',
                    default => isset($definitions['defenses'][$queueItem->itemSlug]) ? 'defenses' : 'ships',
                };
                $duration = $queueItem->durationSeconds;
                if ($queueItem->startedAt === null && $queueItem->liveTiming !== null) {
                    $speedLevels = $type === 'building' ? ($technologies['engineering_foundations'] ?? []) : ($buildings['shipyard'] ?? []);
                    $duration = LiveQueueTiming::waitingDuration($queueItem->liveTiming, $speedLevels);
                }
                $sum += $duration;
                $tierDefinition = $this->catalog->getTierForUniverse($membership->universe, $group, $queueItem->itemSlug, $queueItem->tier);
                $queues[$type][] = [
                    'item' => $queueItem, 'label' => $tierDefinition['label'],
                    'finish' => $start?->modify('+' . $sum . ' seconds'), 'duration' => $duration,
                    'progress' => LiveQueueTiming::progress($queueItem),
                ];
            }
        }
        $research = $this->repo->researchQueue($membership);
        $queuedResearchLevels = [];
        if ($section === 'technologies') {
            foreach ($research as $item) {
                if ($item->itemLevel !== null) {
                    $queuedResearchLevels[$item->itemSlug][$item->tier] = max(
                        $queuedResearchLevels[$item->itemSlug][$item->tier] ?? 0,
                        $item->itemLevel,
                    );
                }
            }
        }
        $researchActive = array_values(array_filter($research, fn(\App\Entity\QueueItem $item) => $item->startedAt !== null));
        $researchWaiting = array_values(array_filter($research, fn(\App\Entity\QueueItem $item) => $item->startedAt === null));
        $labsByOrigin = [$planet->id => $buildings['lab'] ?? []];
        $otherOrigins = [];
        foreach ($researchWaiting as $item) {
            $origin = $item->planet;
            if ($origin->id !== $planet->id && $origin->owner?->id === $membership->id && $item->liveTiming !== null) {
                $otherOrigins[$origin->id] = $origin;
            }
        }
        if ($otherOrigins !== []) {
            // Une seule lecture pour les laboratoires des colonies qui ont des recherches en attente.
            foreach ($this->repo->all(PlanetBuilding::class, ['planet' => array_values($otherOrigins), 'slug' => 'lab']) as $lab) {
                $labsByOrigin[$lab->planet->id][$lab->tier] = $lab->level;
            }
        }
        usort($researchActive, fn($a, $b) => $a->finishAt() <=> $b->finishAt() ?: $a->id <=> $b->id);
        $latest = $researchActive ? max(array_map(fn($item) => $item->finishAt()->getTimestamp(), $researchActive)) : null;
        foreach ([...$researchActive, ...$researchWaiting] as $item) {
            if ($item->startedAt !== null) {
                $duration = $item->durationSeconds;
                $finish = $item->finishAt();
            } else {
                $duration = $item->liveTiming !== null && $item->planet->owner?->id === $membership->id
                    ? LiveQueueTiming::waitingDuration($item->liveTiming, $labsByOrigin[$item->planet->id] ?? [])
                    : $item->durationSeconds;
                $latest = max($latest ?? $item->queuedAt->getTimestamp(), $item->queuedAt->getTimestamp()) + $duration;
                $finish = $item->queuedAt->setTimestamp($latest);
            }
            $definition = $this->catalog->getTierForUniverse($membership->universe, 'technologies', $item->itemSlug, $item->tier);
            $queues['research'][] = ['item' => $item, 'label' => $definition['label'], 'finish' => $finish, 'duration' => $duration, 'progress' => LiveQueueTiming::progress($item)];
        }
        $observedAt = $this->clock->now();
        $resourceSnapshot = $this->resources->snapshot($planet, true, $observedAt);
        // Le même relevé alimente la barre de ressources, les fiches et les devis de la colonie.
        $productionContext = in_array($section, ['buildings','ships'], true)
            ? $this->resources->catalogueContext($planet, $section === 'buildings' ? $resourceSnapshot : null, $observedAt)
            : null;
        $economicStates = $section === 'ships' ? $this->economicUnits->state($planet, $buildings, $productionContext?->economicInventory) : [];
        foreach (in_array($section, [
            'buildings',
            'technologies',
            'ships',
            'defenses',
        ], true) ? [$section] : [] as $group) {
            $groupDefinitions = $definitions[$group];
            $filterOptions[$group] = $this->filters->options($group, $groupDefinitions);
            $categoryOrder = array_flip(array_keys($filterOptions[$group]));
            if ($group === 'technologies') {
                $groupDefinitions = array_merge(...array_values($this->filters->groupedDefinitions($group, $groupDefinitions)));
            } elseif ($group === 'buildings') {
                $order = array_flip([
                    'power_plant',
                    'mine_metal',
                    'mine_nano',
                    'mine_hydrogen',
                    'mine_antimatter',
                    'storage_metal',
                    'storage_nano',
                    'storage_hydrogen',
                    'storage_electricity',
                    'storage_antimatter',
                    'lab',
                    'shipyard',
                    'fortress',
                ]);
                uksort($groupDefinitions, fn(string $a, string $b): int => $categoryOrder[$this->filters->category($group, $groupDefinitions[$a])] <=> $categoryOrder[$this->filters->category($group, $groupDefinitions[$b])] ?: ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
            } elseif ($group === 'ships') {
                $shipCategory = fn(array $ship): string => $this->filters->category('ships', $ship);
                uksort($groupDefinitions, static function (string $a, string $b) use ($groupDefinitions, $shipCategory, $categoryOrder): int {
                    $left = $groupDefinitions[$a];
                    $right = $groupDefinitions[$b];
                    $leftType = $shipCategory($left);
                    $rightType = $shipCategory($right);
                    $typeComparison = $categoryOrder[$leftType] <=> $categoryOrder[$rightType];
                    if ($typeComparison !== 0) {
                        return $typeComparison;
                    }
                    if (in_array($leftType, [
                        'light',
                        'escort',
                        'bomber',
                        'heavy',
                        'capital',
                    ], true)) {
                        $attackComparison = ($left['base_attack'] ?? 0) <=> ($right['base_attack'] ?? 0);
                        if ($attackComparison !== 0) {
                            return $attackComparison;
                        }
                    }
                    if ($leftType === 'transport') {
                        $cargoComparison = ($left['cargo_capacity'] ?? 0) <=> ($right['cargo_capacity'] ?? 0);
                        if ($cargoComparison !== 0) {
                            return $cargoComparison;
                        }
                    }
                    $hullComparison = ($left['hp'] ?? 0) <=> ($right['hp'] ?? 0);
                    return $hullComparison !== 0 ? $hullComparison : strcmp($a, $b);
                });
            }
            foreach ($groupDefinitions as $slug => $base) {
                if (!$this->catalog->isAvailable($base) && empty($technologies[$slug])) {
                    continue;
                }
                $tiers = GameCatalog::availableTiers($base);
                foreach ($tiers as $tier) {
                    $definition = $this->catalog->withTier($base, $tier);
                    $level = match ($group) {
                        'buildings' => (int) ($buildings[$slug][$tier] ?? 0),
                        'technologies' => (int) ($technologies[$slug][$tier] ?? 0),
                        default => 0,
                    };
                    $target = $level + 1;
                    $queued = null;
                    foreach ($group === 'technologies' ? $research : $planetQueue as $queueItem) {
                        if ($queueItem->itemSlug === $slug && $queueItem->tier === $tier && $queueItem->itemLevel) {
                            $queued = $queueItem;
                            $target = max($target, $queueItem->itemLevel + 1);
                        }
                    }
                    $maxLevel = ($group === 'technologies' ? ($definition['effect']['tier_max_levels'][$tier] ?? null) : null) ?? $definition['max_level'] ?? null;
                    $maximum = $maxLevel !== null && $target > $maxLevel;
                    $failures = $this->access->failures($membership, $planet, $group, $definition, $tier, $buildings, $technologies);
                    if ($group === 'defenses') {
                        $level = 0;
                    }
                    $operation = $this->calculator->calculate($definition, $group, $target, 1, $buildings, $universeConfig, $technologies, withPoints: true);
                    $benefitTechnologies = $technologies;
                    if ($group === 'technologies' && isset($queuedResearchLevels[$slug])) {
                        // Le gain du prochain achat part des niveaux déjà prévus dans cette famille.
                        foreach ($queuedResearchLevels[$slug] as $rank => $queuedLevel) {
                            $benefitTechnologies[$slug][$rank] = max($technologies[$slug][$rank] ?? 0, $queuedLevel);
                        }
                    }
                    $benefitBuildings = $buildings;
                    if ($group === 'buildings' && isset($queuedBuildingLevels[$slug])) {
                        foreach ($queuedBuildingLevels[$slug] as $rank => $queuedLevel) {
                            $benefitBuildings[$slug][$rank] = max($buildings[$slug][$rank] ?? 0, $queuedLevel);
                        }
                    }
                    $benefits = $this->insights->benefits($definition, $group, $maximum ? null : $target, $planet, $maximum ? $buildings : $benefitBuildings, $maximum ? $technologies : $benefitTechnologies, $productionContext);
                    // Le résultat acquis reste celui du rang réellement installé. Un dernier niveau dans la
                    // file se présente comme une projection, jamais comme un bonus déjà actif.
                    $queuedBenefits = $maximum && $queued !== null && $level < $maxLevel
                        ? $this->insights->benefits($definition, $group, $target - 1, $planet, $benefitBuildings, $benefitTechnologies, $productionContext)
                        : [];
                    $targets[$slug][$tier] = $target;
                    $cards[$group][] = [
                        'filter_category' => $this->filters->category($group, $base),
                        'details' => $this->details->describe($definition, $group, $target, $planet, $buildings, $technologies, $productionContext),
                        'benefits' => $benefits,
                        'level_projection' => match ($group) {
                            'technologies' => $this->insights->researchProjection($definition, $planet, $technologies, $queuedResearchLevels, $maximum ? null : $target),
                            'buildings' => $this->insights->buildingProjection($definition, $planet, $buildings, $queuedBuildingLevels, $maximum ? null : $target, $productionContext),
                            default => null,
                        },
                        'queued_benefit' => $queuedBenefits[0] ?? null,
                        'queued_benefits' => $queuedBenefits,
                        'definition' => $definition,
                        'tier' => $tier,
                        'level' => $level,
                        'target' => $target,
                        'quantity' => $group === 'ships' ? $cardShipQuantities[$slug][$tier] ?? 0 : ($group === 'defenses' ? $defenseQuantities[$slug][$tier] ?? 0 : 0),
                        'duration' => $operation['duration'],
                        'duration_without_lab' => $operation['durationWithoutLab'] ?? null,
                        'costs' => $operation['costs'],
                        'scorePoints' => $operation['scorePoints'],
                        'failures' => array_values(array_unique($failures)),
                        'missing_research_laboratory' => $missingResearchLaboratories[$tier] ?? null,
                        'maximum' => $maximum,
                        'max_level' => $maxLevel,
                        'queued' => $queued !== null,
                        'economic' => $economicStates[$slug][$tier] ?? null,
                        'capacity_full' => isset($definition['economic_unit']) && !($definition['mobile'] ?? true)
                            && ($economicStates[$slug][$tier]['available'] ?? 0) === 0,
                    ];
                }
            }
        }
        // Un seul relevé cohérent pour les montants manquants et les délais de toutes les cartes.
        if (isset($cards[$section])) {
            $unlocks = $this->insights->unlocksForTargets($section, $targets, $definitions);
            foreach ($cards[$section] as $index => $card) {
                $cards[$section][$index]['unlocks'] = array_values($unlocks[$card['definition']['slug']][$card['tier']] ?? []);
                $cards[$section][$index]['payment'] = ResourceWaitEstimate::forCosts($card['costs'], $resourceSnapshot, $observedAt);
            }
        }

        $data = [
            'catalog_filter_options' => $filterOptions,
            'show_locked_items' => $showLockedItems,
            'defense_quantities' => $defenseQuantities,
            'membership' => $membership,
            'planet' => $planet,
            'resources' => $resourceSnapshot,
            'building_levels' => $buildings,
            'technology_levels' => $technologies,
            'cards' => $cards,
            'queues' => $queues,
            'research_parallel_count' => count($researchActive),
            'ships' => $ships,
            'defenses' => $defenses,
            'defense_catalog' => $definitions['defenses'],
            'ship_catalog' => $definitions['ships'],
        ];
        if ($productionOnly) {
            return $data;
        }
        $activeFleets = $this->repo->all(Fleet::class, ['playerUniverse' => $membership, 'status' => [
            'traveling',
            'returning',
            'attacking',
            'defending',
            'occupying',
            'station_waiting',
            NorthpolArrival::WAITING,
        ]], ['arrivalAt' => 'ASC']);
        $combatEvents = $this->repo->fleetCombatEvents($membership, $activeFleets);
        return $data + [
            'fleet_details' => $this->empireDetails->fleets($membership, $activeFleets),
            'combat_events' => $combatEvents,
            'active_fleets' => $activeFleets,
            'market_flights' => $this->marketTraffic->forViewer($membership),
            'planets' => $this->repo->colonyChoices($membership),
        ];
    }
}
