<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Fleet, FleetShip, GuildHall, Planet, PlayerTechnology};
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
     * @return array{
     *     outbound:array{movement:array<string,mixed>,navigation:array<string,mixed>},
     *     hall_return:array{movement:array<string,mixed>,navigation:array<string,mixed>},
     *     colony_return:array{movement:array<string,mixed>,navigation:array<string,mixed>},
     *     reserved_hall_fuel:float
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

        return $route;
    }
}
