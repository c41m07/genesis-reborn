<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{Fleet, FleetShip, NorthpolFlight, NorthpolWave, Planet, PlayerTechnology, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{ActionGuard, ResourceService};
use App\Service\Combat\TechnologyEffectCalculator;
use App\Service\Fleet\{FleetDispatch, FleetHold};
use App\Service\Player\VacationCalendar;
use Psr\Clock\ClockInterface;

/** Départ interne de recette ; aucun formulaire ne l’expose avant le raccordement des retours. */
final readonly class NorthpolDeparture
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private ActionGuard $guard,
        private GameCatalog $catalog,
        private TechnologyEffectCalculator $effects,
        private ResourceService $resources,
        private FleetHold $hold,
        private FleetDispatch $dispatch,
        private NorthpolFlights $flights,
        private NorthpolRoute $route,
        private VacationCalendar $vacations,
        private ClockInterface $clock,
    ) {}

    /** @param array<string,array<string,int>> $composition */
    public function send(
        PlayerUniverse $member,
        Planet $origin,
        NorthpolWave $wave,
        array $composition,
        float $ratio,
        string $requestKey,
    ): ?NorthpolFlight {
        return $this->manager->transaction(function () use ($member, $origin, $wave, $composition, $ratio, $requestKey): ?NorthpolFlight {
            $this->guard->lock($member, $origin, currentReads: true);
            $this->vacations->assertCanSendFleet($member);
            if ($wave->edition->universe->id !== $member->universe->id) {
                throw new \DomainException('Cette vague n’est pas accessible dans votre univers.');
            }
            if (!$this->guard->receipt($member, $requestKey)) {
                return null;
            }

            $idle = $this->repository->one(Fleet::class, ['homePlanet' => $origin, 'playerUniverse' => $member, 'status' => 'idle']);
            if (!$idle instanceof Fleet) {
                throw new \DomainException('Aucun vaisseau ne peut quitter cette colonie.');
            }
            $this->manager->lockCurrent($idle);
            $config = $this->catalog->forUniverse($member->universe);
            [$ships, $orders] = $this->manifest($member, $idle, $composition, (int) $config['limits']['max_fleet_size']);
            $tech = $this->repository->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $member]);
            $ships = $this->effects->applyToShips($ships, $tech, $member->universe);
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $route = $this->route->quote($wave, $origin, $ships, $ratio, $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy'], $now);
            $movement = $route['movement'];
            $fuel = $this->hold->departure($idle, $composition, $movement['total_fuel']);

            $this->resources->consume($origin, ['hydrogen' => $fuel['planet_fuel']], lockStocks: true);
            $idle->storedFuel = 0;
            $fleet = new Fleet();
            $fleet->playerUniverse = $member;
            $fleet->homePlanet = $origin;
            $fleet->destinationSystem = $wave->edition->destinationSystem;
            $fleet->mission = NorthpolFlights::MISSION;
            $fleet->status = 'traveling';
            $fleet->speedRatio = $ratio;
            $fleet->reservedFuel = $movement['total_fuel'];
            $fleet->cargo = ['hydrogen' => $fleet->reservedFuel];
            $fleet->departureAt = $now->setTimestamp($now->getTimestamp());
            $fleet->arrivalAt = $route['arrival'];
            $fleet->travelSeconds = $movement['seconds'];
            $fleet->navigation = $route['navigation'];
            $this->manager->save($fleet);

            foreach ($orders as [$stock, $quantity]) {
                $stock->quantity -= $quantity;
                $ship = new FleetShip();
                $ship->fleet = $fleet;
                $ship->slug = $stock->slug;
                $ship->tier = $stock->tier;
                $ship->quantity = $quantity;
                $this->manager->save($ship);
            }

            $this->manager->flush();
            $this->dispatch->schedule($fleet);
            // register() relit la flotte sous verrou : figer le nouveau jeton
            // avant cette lecture, sans rendre le message visible hors transaction.
            $this->manager->flush();

            return $this->flights->register($wave, $fleet);
        });
    }

    /**
     * @param array<string,array<string,int>> $composition
     * @return array{list<array<string,mixed>>, list<array{FleetShip,int}>}
     */
    private function manifest(PlayerUniverse $member, Fleet $idle, array $composition, int $remaining): array
    {
        $ships = $orders = [];
        foreach ($composition as $slug => $ranks) {
            if (!is_string($slug) || !is_array($ranks)) {
                throw new \DomainException('Composition de défense invalide.');
            }
            foreach ($ranks as $rank => $quantity) {
                if (!is_int($quantity) || $quantity < 0 || $quantity > $remaining || !in_array($rank, GameCatalog::TIERS, true)) {
                    throw new \DomainException('Composition de défense invalide.');
                }
                if ($quantity === 0) {
                    continue;
                }

                $stock = $this->repository->one(FleetShip::class, ['fleet' => $idle, 'slug' => $slug, 'tier' => $rank]);
                if (!$stock instanceof FleetShip) {
                    throw new \DomainException('Vaisseaux indisponibles sur cette colonie.');
                }
                $this->manager->lockCurrent($stock);
                if ($stock->quantity < $quantity) {
                    throw new \DomainException('Vaisseaux indisponibles sur cette colonie.');
                }

                $definition = $this->catalog->getTierForUniverse($member->universe, 'ships', $slug, $rank);
                if (($definition['mobile'] ?? true) === false
                    || (isset($definition['allowed_missions']) && !in_array('defend', $definition['allowed_missions'], true))) {
                    throw new \DomainException('Ce vaisseau ne peut pas participer à une mission de défense.');
                }

                $ships[] = array_replace($definition, ['slug' => $slug, 'tier' => $rank, 'quantity' => $quantity]);
                $orders[] = [$stock, $quantity];
                $remaining -= $quantity;
            }
        }

        return [$ships, $orders];
    }
}
