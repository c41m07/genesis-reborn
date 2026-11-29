<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Fleet, FleetShip, GuildCommandPlan, GuildHall, Planet, PlayerTechnology};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Combat\TechnologyEffectCalculator;

/** Devis interne calculé sur une flotte déjà verrouillée et autorisée par le Centre. */
final readonly class GuildCommandSortieQuote
{
    public function __construct(
        private GameRepository $repository,
        private GameCatalog $catalog,
        private TechnologyEffectCalculator $effects,
        private GuildHallFlight $flight,
    ) {
    }

    /**
     * @param list<Fleet> $fleets Flottes verrouillées et revalidées par la planification.
     * @return array{routes:array<int,array>,duration:int,reserved_hall_fuel:float,confirmation:string}
     */
    public function forLockedSelection(
        GuildCommandPlan $plan, GuildHall $hall, array $fleets, Planet $target, float $ratio, \DateTimeImmutable $now,
    ): array {
        $routes = $berths = [];
        foreach ($fleets as $fleet) {
            if ($fleet->id === null || isset($routes[$fleet->id])) {
                throw new \DomainException('Sélection de flottes invalide.');
            }
            $routes[$fleet->id] = $this->forLockedBerth($hall, $fleet, $target, $ratio, $now);
            $berths[$fleet->id] = [$fleet->playerUniverse->id, $fleet->homePlanet->id, $fleet->dispatchToken];
        }

        return GuildCommandSortieManifest::fromLockedRoutes($plan, $routes, $berths, $ratio);
    }

    /**
     * @return array{
     *     outbound:array{movement:array<string,mixed>,navigation:array<string,mixed>},
     *     hall_return:array{movement:array<string,mixed>,navigation:array<string,mixed>},
     *     colony_return:array{movement:array<string,mixed>,navigation:array<string,mixed>},
     *     reserved_hall_fuel:float,
     *     composition:list<array{slug:string,tier:string,quantity:int}>
     * }
     */
    public function forLockedBerth(GuildHall $hall, Fleet $fleet, Planet $target, float $ratio, \DateTimeImmutable $now): array
    {
        if ($fleet->status !== GuildCommandBerth::DOCKED || !is_finite($ratio) || $ratio <= 0.0 || $ratio > 1.0) {
            throw new \DomainException('Flotte à quai ou vitesse de sortie invalide.');
        }
        $owner = $fleet->playerUniverse;
        $config = $this->catalog->forUniverse($owner->universe);
        $remaining = (int) $config['limits']['max_fleet_size'];
        $ships = [];
        foreach ($this->repository->all(FleetShip::class, ['fleet' => $fleet], ['slug' => 'ASC', 'tier' => 'ASC']) as $stock) {
            if ($stock->quantity <= 0) {
                continue;
            }
            if ($stock->quantity > $remaining || !isset($config['catalog']['ships'][$stock->slug])
                || !in_array($stock->tier, GameCatalog::TIERS, true)) {
                throw new \DomainException('Composition de sortie invalide.');
            }
            $ship = $this->catalog->getTierForUniverse($owner->universe, 'ships', $stock->slug, $stock->tier);
            if (($ship['mobile'] ?? true) === false || isset($ship['economic_unit'])
                || (isset($ship['allowed_missions']) && !in_array('attack', $ship['allowed_missions'], true))) {
                throw new \DomainException('Un vaisseau stationné ne peut pas participer à cette sortie.');
            }
            $ships[] = array_replace($ship, ['slug' => $stock->slug, 'tier' => $stock->tier, 'quantity' => $stock->quantity]);
            $remaining -= $stock->quantity;
        }
        if ($ships === []) {
            throw new \DomainException('La flotte engagée ne contient plus de vaisseaux.');
        }

        $tech = $this->repository->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $owner]);
        $ships = $this->effects->applyToShips($ships, $tech, $owner->universe);
        $route = $this->flight->quoteCommandSortie(
            $hall, $fleet->homePlanet, $target, $ships, $ratio,
            $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy'], $now,
        );
        // La réserve privée reste embarquée en plus de celle que paie le Hall.
        $privateHydrogen = (float) ($fleet->cargo['hydrogen'] ?? 0.0);
        if (!is_finite($privateHydrogen) || !is_finite($fleet->reservedFuel)
            || $fleet->reservedFuel < 0.0 || $privateHydrogen < $fleet->reservedFuel - 1.0e-8
            || $privateHydrogen + $route['reserved_hall_fuel'] > $route['outbound']['movement']['capacity'] + 1.0e-8) {
            throw new \DomainException('La soute ne peut pas contenir les deux réserves de carburant.');
        }

        $route['composition'] = array_map(static fn (array $ship): array => [
            'slug' => $ship['slug'], 'tier' => $ship['tier'], 'quantity' => $ship['quantity'],
        ], $ships);

        return $route;
    }
}
