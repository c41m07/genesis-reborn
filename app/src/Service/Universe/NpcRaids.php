<?php
namespace App\Service\Universe;

use App\Entity\{Fleet, FleetShip, Planet, PlanetBuilding, PlanetNpcShip, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\{AttackCommitmentRepository, GameRepository};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ResourceService;
use App\Service\Combat\{AttackStrength, CombatLoot, CombatUnitFactory};
use App\Service\Fleet\{FleetDispatch, FleetNavigation, MovementCalculator};
use App\Service\Player\LeaderboardService;

final class NpcRaids
{
    public const MINIMUM_LEVEL = 5;
    public const MAX_RECEIVED = 1;
    private const RAID_INTERVAL_SECONDS = 86400;
    private const SCORE_BATCH_SIZE = 16;

    public function __construct(private GameManager $manager, private GameRepository $repo, private GameCatalog $catalog,
        private ResourceService $resources, private LeaderboardService $leaderboard, private CombatUnitFactory $units,
        private AttackCommitmentRepository $commitments, private MovementCalculator $movement, private FleetNavigation $navigation,
        private FleetDispatch $dispatch) {}

    /** Sous les verrous de l’univers et de l’origine, renvoie l’horodatage de la prochaine tentative. */
    public function depart(Planet $origin, array $points, \DateTimeImmutable $now): ?int
    {
        if ($origin->owner !== null || !$origin->npcPlanet || $origin->conquestLevel < self::MINIMUM_LEVEL) return null;
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $next = $origin->npcDevelopment['next_raid_at'] ?? null;
        if ($next === null) {
            $last = $this->commitments->lastNativeDeparture($origin);
            $next = $last === null ? $now->getTimestamp() : $last + self::RAID_INTERVAL_SECONDS;
        }
        if ($next <= $now->getTimestamp()) {
            // Le verrou de l’origine et la transaction couvrent aussi les tentatives sans cible.
            $next = $now->getTimestamp() + self::RAID_INTERVAL_SECONDS;
            $pilot = $this->repo->one(PlayerUniverse::class, ['nativeNpcOrigin' => $origin]);
            if ($pilot === null || $this->repo->remainingNpcFleets($origin, $pilot) === []) {
                $this->attempt($origin, $points, $now);
            }
        }
        $origin->npcDevelopment['next_raid_at'] = $next;
        return $next;
    }

    private function attempt(Planet $origin, array $points, \DateTimeImmutable $now): void
    {
        $universe = $origin->solarSystem->galaxy->universe;
        $garrison = $this->repo->all(PlanetNpcShip::class, ['planet' => $origin]);
        $config = $this->catalog->forUniverse($universe);
        $remaining = $config['limits']['max_fleet_size'];
        $composition = [];
        $manifest = [];
        foreach ($garrison as $unit) {
            if ($unit->quantity < 1) continue;
            $model = $this->catalog->getTierForUniverse($universe, 'ships', $unit->slug, $unit->tier);
            if (($model['mobile'] ?? true) && ($model['base_attack'] ?? 0) > 0 && in_array('attack', $model['allowed_missions'] ?? ['attack'], true)) {
                $count = min($unit->quantity, $remaining);
                if ($count <= 0) break;
                $remaining -= $count;
                $composition[$unit->slug][$unit->tier] = $count;
                $ship = new FleetShip();
                $ship->slug = $unit->slug;
                $ship->tier = $unit->tier;
                $ship->quantity = $count;
                $manifest[$unit->id] = $ship;
            }
        }
        if ($composition === []) return;
        $research = $origin->npcDevelopment['research'];
        $ships = $this->units->ships($universe, $composition, $research);
        $rules = $this->catalog->rules();
        $raidPoints = $this->leaderboard->fleetStrength($universe, $manifest)['fleetPoints'];
        $window = (int) $rules['combat_window_seconds'];
        $hydrogen = $this->resources->materialize($origin, $now)['hydrogen']->currentStock ?? 0;
        $destination = $this->bestDestination($origin, $points, $raidPoints, $now, $hydrogen, $ships, $config, $rules);
        if ($destination === null) return;
        [$target, $quote] = $destination;
        $to = $this->coordinates($target);
        $defender = $target->owner;
        $fuel = $quote['total_fuel'];
        $this->resources->consume($origin, ['hydrogen' => $fuel]);
        $pilot = $this->repo->one(PlayerUniverse::class, ['nativeNpcOrigin' => $origin]);
        if ($pilot === null) {
            $pilot = new PlayerUniverse();
            $pilot->universe = $universe;
            $pilot->joinedAt = $now;
            $pilot->nativeNpcOrigin = $origin;
            $this->manager->save($pilot);
        }
        $fleet = new Fleet();
        $fleet->playerUniverse = $pilot;
        $fleet->homePlanet = $origin;
        $fleet->destination = $target;
        $fleet->destinationSystem = $target->solarSystem;
        $fleet->mission = 'attack';
        $fleet->status = 'traveling';
        $fleet->departureAt = $now;
        $fleet->travelSeconds = $quote['seconds'];
        $fleet->arrivalAt = $now->modify('+'.$fleet->travelSeconds.' seconds');
        $fleet->cargo = ['hydrogen' => $fuel];
        $fleet->reservedFuel = $fuel;
        $fleet->orbitFuel = $quote['orbit_fuel'];
        $fleet->orbitDurationSeconds = $window;
        $fleet->navigation = $this->navigation->freeze($this->coordinates($origin), $to, $ships, 1, $rules['fuel_ratio_policy'], $quote, $now);
        $fleet->navigation['npc_target'] = $defender->id;
        $fleet->navigation['npc_raid_points'] = $raidPoints;
        $fleet->navigation['npc_research'] = $research;
        $this->manager->save($fleet);
        foreach ($garrison as $unit) {
            if (!isset($manifest[$unit->id])) continue;
            $ship = $manifest[$unit->id];
            $ship->fleet = $fleet;
            $unit->quantity -= $ship->quantity;
            $this->manager->save($ship);
        }
        $this->manager->flush();
        $this->commitments->reserve($fleet, $defender, null, true);
        $this->dispatch->schedule($fleet);
    }

    /** Filtrer d’abord par portée et par défenses, puis projeter les stocks des seules ex æquo. */
    private function bestDestination(Planet $origin, array $points, int $raidPoints, \DateTimeImmutable $now,
        float $hydrogen, array $ships, array $config, array $rules): ?array
    {
        $from = $this->coordinates($origin);
        $minimum = PHP_INT_MAX;
        $targets = [];
        $quotes = [];
        foreach ($this->candidates($origin, $points, $raidPoints, $now) as [$candidate, $defensePoints]) {
            if ($defensePoints > $minimum) continue;
            $quote = $this->movement->quote($from, $this->coordinates($candidate), $ships, 1, $config['multipliers']['travel_time'],
                $rules['fuel_ratio_policy'], $rules['combat_window_seconds'] / 3600);
            if ($quote['total_fuel'] > min($quote['capacity'], $hydrogen)) continue;
            if ($defensePoints < $minimum) {
                $minimum = $defensePoints;
                $targets = $quotes = [];
            }
            $targets[$candidate->owner->id][] = $candidate;
            $quotes[$candidate->id] = $quote;
        }

        $best = null;
        $bestRank = null;
        $ratio = max(0.0, min(1.0, $rules['combat_loot_ratio'] ?? 1.0));
        foreach ($targets as $colonies) {
            if (count($quotes) === 1) return [$colonies[0], $quotes[$colonies[0]->id]];
            $stocks = $this->resources->empireSnapshots($colonies[0]->owner, $colonies);
            foreach ($colonies as $candidate) {
                $quote = $quotes[$candidate->id];
                // Au contact, le trajet aller est consommé. Retour et réserve orbitale restent à bord.
                $fuel = $quote['total_fuel'] - $quote['one_way_fuel'];
                $space = (int) floor($quote['cargo_capacity'] - max(0, $fuel - $quote['fuel_capacity']));
                $cargo = CombatLoot::cargo($stocks[$candidate->id], $space, $ratio);
                $rank = [-LeaderboardService::materialValue($cargo), $quote['seconds'], $candidate->id];
                if ($bestRank === null || $rank < $bestRank) {
                    $bestRank = $rank;
                    $best = [$candidate, $quote];
                }
            }
        }
        return $best;
    }

    /** Les points du joueur et sa réservation concernent toutes ses colonies. */
    private function candidates(Planet $origin, array $points, int $raidPoints, \DateTimeImmutable $now): iterable
    {
        $universe = $origin->solarSystem->galaxy->universe;
        $ids = $this->repo->nativeRaidPlayerIds($origin);
        foreach (array_chunk($ids, self::SCORE_BATCH_SIZE) as $batch) {
            $scores = [];
            foreach ($this->leaderboard->scoresForMembers($universe, $batch) as $score) {
                $scores[$score['membership']->id] = $score;
            }
            foreach ($batch as $id) {
                $score = $scores[$id] ?? null;
                if ($score === null || $score['fleet_points'] > 2 * $raidPoints || !$this->eligibleScore($origin, $score, $points)) continue;
                $defender = $score['membership'];
                if ($this->commitments->nativeRaidCount($defender, $now) >= self::MAX_RECEIVED) continue;
                $colonies = $this->repo->nativeRaidColonies($origin, $defender);
                $defenses = $this->leaderboard->fixedDefensePoints($colonies);
                foreach ($colonies as $colony) yield [$colony, $defenses[$colony->id] ?? 0];
            }
        }
    }

    public function canArrive(Fleet $fleet, Planet $target): bool
    {
        $origin = $fleet->homePlanet;
        if ($fleet->mission !== 'attack' || $fleet->playerUniverse->nativeNpcOrigin?->id !== $origin->id
            || $fleet->destination?->id !== $target->id || $target->owner?->id !== ($fleet->navigation['npc_target'] ?? 0)
            || !$origin->npcPlanet || $origin->owner !== null || !$target->owner?->isPlayerControlled()
            || $origin->solarSystem->galaxy->id !== $target->solarSystem->galaxy->id
            || $target->owner->universe->id !== $origin->solarSystem->galaxy->universe->id) return false;
        $score = $this->leaderboard->scoreFor($target->owner);
        // La limite du double des points embarqués concerne le départ. Les protections restent actives au contact.
        return $score !== null && $this->eligibleScore($origin, $score);
    }

    private function eligibleScore(Planet $origin, array $score, ?array $points = null): bool
    {
        if ($score['protection']['active']) return false;
        if (($score['protection']['status'] ?? null) === 'inactive' || $score['total_points'] >= AttackStrength::UNRESTRICTED_FROM) return true;
        $points ??= $this->leaderboard->nativeNpcPoints($origin, $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $origin]), $origin->npcDevelopment['research'] ?? []);
        return AttackStrength::allows($points['total'], $score['total_points'], $points['military'], $score['fleet_points'],
                $this->catalog->rules()['new_player_protection']['attacker_score_ratio'] ?? 5);
    }

    /** Une capture en vol ne crédite jamais la flotte ni son butin au nouveau propriétaire. */
    public function dock(Fleet $fleet): void
    {
        $origin = $fleet->homePlanet;
        $home = $origin->npcPlanet && $origin->owner === null && $fleet->playerUniverse->nativeNpcOrigin?->id === $origin->id;
        foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet]) as $ship) {
            if ($home && $ship->quantity > 0) {
                $unit = $this->repo->one(PlanetNpcShip::class, ['planet' => $origin, 'slug' => $ship->slug, 'tier' => $ship->tier]);
                if ($unit === null) {
                    $unit = new PlanetNpcShip();
                    $unit->planet = $origin;
                    $unit->slug = $ship->slug;
                    $unit->tier = $ship->tier;
                    $this->manager->save($unit);
                }
                $unit->quantity += $ship->quantity;
            }
            $ship->quantity = 0;
        }
        if ($home) $this->resources->deposit($origin, $fleet->cargo);
        $fleet->status = 'completed';
        $fleet->arrivalAt = null;
        $fleet->reservedFuel = 0;
        $fleet->cargo = [];
    }

    private function coordinates(Planet $planet): array
    {
        $system = $planet->solarSystem;
        return [$system->id, $system->galaxy->id, $system->coordX, $system->coordY, $planet->position];
    }
}
