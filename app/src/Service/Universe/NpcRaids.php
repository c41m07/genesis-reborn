<?php
namespace App\Service\Universe;

use App\Entity\{Fleet, FleetShip, Planet, PlanetBuilding, PlanetNpcShip, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\{AttackCommitmentRepository, GameRepository};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ResourceService;
use App\Service\Combat\{AttackStrength, CombatUnitFactory};
use App\Service\Fleet\{FleetDispatch, FleetNavigation, MovementCalculator};
use App\Service\Player\LeaderboardService;

final class NpcRaids
{
    public const MINIMUM_LEVEL = 5;
    public const MAX_RECEIVED = 3;

    public function __construct(private GameManager $manager, private GameRepository $repo, private GameCatalog $catalog,
        private ResourceService $resources, private LeaderboardService $leaderboard, private CombatUnitFactory $units,
        private AttackCommitmentRepository $commitments, private MovementCalculator $movement, private FleetNavigation $navigation,
        private FleetDispatch $dispatch) {}

    /** L’origine et son univers sont verrouillés par le worker avant la recherche de cible. */
    public function depart(Planet $origin, array $points, \DateTimeImmutable $now): void
    {
        if ($origin->owner !== null || !$origin->npcPlanet || $origin->conquestLevel < self::MINIMUM_LEVEL) return;
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $universe = $origin->solarSystem->galaxy->universe;
        $garrison = $this->repo->all(PlanetNpcShip::class, ['planet' => $origin]);
        $config = $this->catalog->forUniverse($universe);
        $remaining = $config['limits']['max_fleet_size'];
        $composition = [];
        foreach ($garrison as $unit) {
            if ($unit->quantity < 1) continue;
            $model = $this->catalog->getTierForUniverse($universe, 'ships', $unit->slug, $unit->tier);
            if (($model['mobile'] ?? true) && ($model['base_attack'] ?? 0) > 0 && in_array('attack', $model['allowed_missions'] ?? ['attack'], true)) {
                $count = min($unit->quantity, $remaining);
                if ($count <= 0) break;
                $remaining -= $count;
                $composition[$unit->slug][$unit->tier] = $count;
            }
        }
        if ($composition === []) return;
        $targets = $this->repo->nativeRaidTargets($origin, $origin->npcDevelopment['last_target'] ?? 0);
        if ($targets === []) {
            $origin->npcDevelopment['last_target'] = 0;
            return;
        }
        $research = $origin->npcDevelopment['research'];
        $ships = $this->units->ships($universe, $composition, $research);
        $rules = $this->catalog->rules();
        $from = $this->coordinates($origin);
        foreach ($targets as $target) {
            $origin->npcDevelopment['last_target'] = $target->id;
            $defender = $target->owner;
            if ($this->commitments->nativeRaidCount($defender, $now) >= self::MAX_RECEIVED || !$this->eligible($origin, $target, $points)) continue;
            $to = $this->coordinates($target);
            $window = (int) $rules['combat_window_seconds'];
            $quote = $this->movement->quote($from, $to, $ships, 1, $config['multipliers']['travel_time'], $rules['fuel_ratio_policy'], $window / 3600);
            $fuel = $quote['total_fuel'];
            if ($fuel > $quote['capacity'] || $fuel > ($this->resources->materialize($origin)['hydrogen']->currentStock ?? 0)) continue;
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
            $fleet->navigation = $this->navigation->freeze($from, $to, $ships, 1, $rules['fuel_ratio_policy'], $quote, $now);
            $fleet->navigation['npc_target'] = $defender->id;
            $fleet->navigation['npc_research'] = $research;
            $this->manager->save($fleet);
            foreach ($garrison as $unit) {
                if (!isset($composition[$unit->slug][$unit->tier])) continue;
                $ship = new FleetShip();
                $ship->fleet = $fleet;
                $ship->slug = $unit->slug;
                $ship->tier = $unit->tier;
                $ship->quantity = $composition[$unit->slug][$unit->tier];
                $unit->quantity -= $ship->quantity;
                $this->manager->save($ship);
            }
            $this->manager->flush();
            $this->commitments->reserve($fleet, $defender, null, true);
            $this->dispatch->schedule($fleet);
            return;
        }
    }

    public function canArrive(Fleet $fleet, Planet $target): bool
    {
        return $fleet->mission === 'attack' && $fleet->playerUniverse->nativeNpcOrigin?->id === $fleet->homePlanet->id
            && $target->owner?->id === ($fleet->navigation['npc_target'] ?? 0)
            && $this->eligible($fleet->homePlanet, $target);
    }

    private function eligible(Planet $origin, Planet $target, ?array $points = null): bool
    {
        if (!$origin->npcPlanet || $origin->owner !== null || !$target->owner?->isPlayerControlled()
            || $origin->solarSystem->galaxy->id !== $target->solarSystem->galaxy->id
            || $target->owner->universe->id !== $origin->solarSystem->galaxy->universe->id) return false;
        $score = $this->leaderboard->scoreFor($target->owner);
        if ($score === null || $score['protection']['active']) return false;
        if (($score['protection']['status'] ?? null) === 'inactive' || $score['total_points'] >= AttackStrength::UNRESTRICTED_FROM) return true;
        // Pendant le trajet, les deux empires peuvent construire des unités ou subir des pertes.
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
