<?php

namespace App\Service\Fleet;

use App\Entity\{Planet, PlayerDiscovery, PlayerUniverse, SolarSystem};
use App\Repository\GameRepository;
use App\Service\Combat\CombatEventService;
use App\Service\Player\{FirstStepRewardPolicy, RelationResolver, VacationCalendar};
use App\Service\Universe\CoordinateResolver;

final class DestinationCatalogue
{
    public const MISSIONS = [
        'explore',
        'colonize',
        'transport',
        'attack',
        'conquer',
        'defend',
        'orbit',
        'spy',
        'station',
    ];
    public const UNEXPLORED_SYSTEM_UNAVAILABLE = 'Système non exploré indisponible dans cet univers.';

    public const GROUPS = [
        'unexplored' => 'Systèmes non explorés',
        'neutral' => 'Planètes neutres',
        'owned' => 'Mes planètes',
        'allied' => 'Planètes alliées',
        'npc' => 'PNJ',
        'enemies' => 'Ennemis',
    ];
    private const MISSION_GROUPS = [
        'explore' => ['unexplored'],
        'colonize' => ['neutral'],
        'transport' => ['owned', 'allied'],
        'attack' => ['npc', 'enemies'],
        'spy' => ['npc', 'enemies'],
        'conquer' => ['npc'],
        'defend' => ['owned', 'allied'],
        'orbit' => ['owned', 'allied'],
        'station' => ['owned'],
    ];
    public function __construct(
        private GameRepository $repo,
        private CombatEventService $combats,
        private TransportService $transports,
        private RelationResolver $relations,
        private VacationCalendar $vacations,
        private CoordinateResolver $coordinates,
        private OrbitPolicy $orbitPolicy,
    )
    {
    }

    public function choices(PlayerUniverse $viewer, string $mission, ?string $query = null, bool $tutorialSpy = false): array
    {
        $this->assertMission($mission);
        $tutorialSpy = $tutorialSpy && $mission === 'spy';
        $modes = $tutorialSpy ? ['npc'] : self::MISSION_GROUPS[$mission];
        $result = [
            'groups' => array_fill_keys(array_keys(self::GROUPS), []),
            'labels' => self::GROUPS,
            'modes' => $modes,
            'targetType' => $mission === 'explore' ? 'system' : 'planet',
            'suggestions' => [],
        ];
        if (!$viewer->isPlayerControlled() || $this->vacations->isActive($viewer)) {
            return $result;
        }
        $query = $query === null ? null : mb_substr(trim($query), 0, 40);
        if ($query !== null && mb_strlen($query) < 2) {
            return $result;
        }
        if ($mission === 'explore') {
            $known = [];
            foreach ($this->repo->all(PlayerDiscovery::class, ['playerUniverse' => $viewer]) as $discovery) {
                $known[$discovery->solarSystem->id] = true;
            }
            foreach ($this->repo->systems($viewer->universe) as $system) {
                if (isset($known[$system->id])) {
                    continue;
                }
                $coordinates = $system->galaxy->coordinateCode() . ':' . $system->number();
                if ($query !== null && mb_stripos($coordinates, $query) === false) {
                    continue;
                }
                $row = [
                    'id' => $system->id,
                    'type' => 'system',
                    'coordinates' => $coordinates,
                    'systemCoordinates' => $coordinates,
                    'label' => $coordinates,
                ];
                if ($query === null) {
                    $result['groups']['unexplored'][] = $row;
                } else {
                    $result['suggestions'][] = $row;
                    if (count($result['suggestions']) === 20) {
                        break;
                    }
                }
            }
            return $result;
        }
        // Filtrer les mondes connus côté serveur avant toute suggestion ; le filtre du navigateur ne suffit pas.
        $ownerIds = null;
        if ($mission === 'station') {
            $ownerIds = [$viewer->id];
        }
        if ($query !== null && !$tutorialSpy && $mission !== 'station') {
            // Le même filtre Unicode sert aux identités historiques, indépendamment de la collation SQL.
            $ownerIds = [];
            foreach ($this->repo->discoveredCommanders($viewer) as $commander) {
                if (mb_stripos($commander['username'], $query) !== false) {
                    $ownerIds[] = (int) $commander['id'];
                }
            }
        }
        $owned = [];
        $others = [];
        foreach ($this->repo->discoveredPlanets($viewer, ownerIds: $ownerIds) as $planet) {
            if ($planet->owner?->id === $viewer->id) {
                $owned[] = $planet;
            } else {
                $others[] = $planet;
            }
        }
        $candidates = [...$viewer->orderedColonies($owned), ...$others];
        $allows = $this->destinationFilter($viewer, $mission, false, $candidates);
        $categories = [];
        foreach ($candidates as $planet) {
            if ($tutorialSpy && !FirstStepRewardPolicy::isNativeNpc($planet)) {
                continue;
            }
            if ($query !== null) {
                $searchValue = $tutorialSpy
                    ? $planet->name.' '.$planet->coordinates()
                    : $planet->owner?->player?->username;
                if ($searchValue === null || mb_stripos($searchValue, $query) === false) {
                    continue;
                }
            }
            if (!$allows($planet)) {
                continue;
            }
            $owner = $planet->owner?->getDisplayName() ?? ($planet->npcPlanet ? 'PNJ' : 'Inhabitée');
            $row = [
                'id' => $planet->id,
                'type' => 'planet',
                'name' => $planet->name,
                'owner' => $owner,
                'coordinates' => $planet->coordinates(),
                'systemCoordinates' => $planet->solarSystem->galaxy->coordinateCode() . ':' . $planet->solarSystem->number(),
                'label' => $planet->name . ' · ' . $planet->coordinates() . ' · ' . $owner,
            ];
            if ($query !== null) {
                $result['suggestions'][] = $row;
                if (count($result['suggestions']) === 20) {
                    break;
                }
            } else {
                $category = $planet->owner === null
                    ? $this->category($viewer, $planet, $mission)
                    : ($categories[$planet->owner->id] ??= $this->category($viewer, $planet, $mission));
                if (in_array($category, $modes, true)) {
                    $result['groups'][$category][] = $row;
                }
            }
        }
        return $result;
    }

    public function category(PlayerUniverse $viewer, Planet $planet, ?string $mission = null): string
    {
        $owner = $planet->owner;
        if ($owner?->id === $viewer->id) {
            return 'owned';
        }
        if ($owner === null && $planet->npcPlanet || $owner?->isForgotten()) {
            return 'npc';
        }
        if ($owner === null) {
            return 'neutral';
        }
        if ($this->relations->allied($viewer, $owner) || in_array($mission, ['defend', 'orbit'], true) && $this->relations->canStationDefenders($viewer, $owner)) {
            return 'allied';
        }
        if ($this->relations->enemy($viewer, $owner)) {
            return 'enemies';
        }
        return 'custom';
    }

    public function canPrefill(
        PlayerUniverse $viewer,
        Planet $planet,
        string $mission,
        bool $checkDiscovery = true,
    ): bool
    {
        return $this->prefillFilter($viewer, $mission, $checkDiscovery)($planet);
    }

    /** @return \Closure(Planet): bool */
    private function prefillFilter(PlayerUniverse $viewer, string $mission, bool $checkDiscovery, array $candidates = []): \Closure
    {
        $this->assertMission($mission);
        $attackFilter = $mission === 'attack' ? $this->combats->attackFilter($viewer, candidates: $candidates) : null;
        return function (Planet $planet) use ($viewer, $mission, $checkDiscovery, $attackFilter): bool {
            if (!$viewer->isPlayerControlled() || $planet->solarSystem->galaxy->universe->id !== $viewer->universe->id) {
                return false;
            }
            if ($planet->owner !== null && $planet->owner->universe->id !== $viewer->universe->id) {
                return false;
            }
            if ($checkDiscovery && !$this->repo->one(PlayerDiscovery::class, ['playerUniverse' => $viewer, 'solarSystem' => $planet->solarSystem])) {
                return false;
            }
            return match ($mission) {
                'explore', 'transport' => true,
                'colonize' => $planet->owner === null && !$planet->npcPlanet,
                'attack' => $attackFilter($planet),
                'conquer' => $this->combats->canConquer($viewer, $planet),
                'defend' => $this->combats->canDefend($viewer, $planet),
                'orbit' => $this->orbitPolicy->canRequest($viewer, $planet),
                'spy' => $planet->owner?->id !== $viewer->id,
                'station' => $planet->owner?->id === $viewer->id,
            };
        };
    }

    public function allows(
        PlayerUniverse $viewer,
        Planet $planet,
        string $mission,
        bool $checkDiscovery = true,
    ): bool
    {
        return $this->destinationFilter($viewer, $mission, $checkDiscovery)($planet);
    }

    /** @return \Closure(Planet): bool */
    private function destinationFilter(PlayerUniverse $viewer, string $mission, bool $checkDiscovery, array $candidates = []): \Closure
    {
        $prefill = $this->prefillFilter($viewer, $mission, $checkDiscovery, $candidates);
        $vacations = [];
        return function (Planet $planet) use ($viewer, $mission, $prefill, &$vacations): bool {
            if (!$prefill($planet) || ($vacations[$viewer->id] ??= $this->vacations->isActive($viewer))) {
                return false;
            }
            $owner = $planet->owner;
            if ($owner !== null && ($vacations[$owner->id] ??= $this->vacations->isActive($owner))) {
                return false;
            }
            return $mission !== 'transport' || $this->transports->canReceive($viewer, $planet);
        };
    }

    public function resolve(
        PlayerUniverse $viewer,
        string $mission,
        string $mode,
        string $coordinates,
        mixed $selection = null,
    ): Planet|SolarSystem
    {
        // Une suggestion peut être périmée : vérifier de nouveau la sélection reçue du formulaire.
        $this->assertMission($mission);
        if (!$viewer->isPlayerControlled()) {
            throw new \DomainException('Destination inaccessible.');
        }
        if ($mode === 'custom') {
            if ($mission === 'explore') {
                return $this->requireUnexploredSystem($viewer, $this->coordinates->system($viewer->universe, $coordinates));
            }
            $planet = $this->coordinates->planet($viewer->universe, $coordinates);
            if (!$this->repo->one(PlayerDiscovery::class, ['playerUniverse' => $viewer, 'solarSystem' => $planet->solarSystem])) {
                throw new \DomainException('Explorez ce système avant de cibler une planète.');
            }
            if (!$this->allows($viewer, $planet, $mission)) {
                throw new \DomainException('Destination indisponible pour cette mission.');
            }
            return $planet;
        }
        if (!in_array($mode, self::MISSION_GROUPS[$mission], true)) {
            throw new \DomainException('Mode de destination invalide pour cette mission.');
        }
        $id = filter_var($selection, FILTER_VALIDATE_INT);
        if ($mission === 'explore') {
            $system = $id !== false && $id > 0 ? $this->repo->find(SolarSystem::class, $id) : null;
            return $this->requireUnexploredSystem($viewer, $system);
        }
        $planet = $id !== false && $id > 0 ? $this->repo->find(Planet::class, $id) : null;
        if (!$planet instanceof Planet || !$this->allows($viewer, $planet, $mission) || $this->category($viewer, $planet, $mission) !== $mode) {
            throw new \DomainException('Destination indisponible pour ce mode ou cette mission.');
        }
        return $mission === 'explore' ? $planet->solarSystem : $planet;
    }

    private function requireUnexploredSystem(PlayerUniverse $viewer, ?SolarSystem $system): SolarSystem
    {
        if (!$system || $system->galaxy->universe->id !== $viewer->universe->id
            || $this->repo->one(PlayerDiscovery::class, ['playerUniverse' => $viewer, 'solarSystem' => $system])) {
            throw new \DomainException(self::UNEXPLORED_SYSTEM_UNAVAILABLE);
        }

        return $system;
    }

    private function assertMission(string $mission): void
    {
        if (!in_array($mission, self::MISSIONS, true)) {
            throw new \DomainException('Mission indisponible.');
        }
    }
}
