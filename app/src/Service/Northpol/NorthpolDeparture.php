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

/** Prépare le devis et réserve un départ validé pour une vague Northpol. */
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
    public function preview(PlayerUniverse $member, Planet $origin, NorthpolWave $wave, array $composition, float $ratio, int $orbitHours = 0): array
    {
        $now = $this->clock->now();
        $this->assertPlayerWave($member, $wave, $now);
        $this->vacations->assertCanSendFleet($member);
        if ($origin->owner?->id !== $member->id || $origin->solarSystem->galaxy->universe->id !== $member->universe->id) {
            throw new \DomainException('Cette colonie ne vous appartient pas dans cet univers.');
        }
        $idle = $this->idle($member, $origin);
        $route = $this->prepareRoute($member, $origin, $wave, $idle, $composition, $ratio, $now, false, $orbitHours)['route'];
        $fuel = $this->hold->departure($idle, $composition, $route['movement']['total_fuel'])['planet_fuel'];
        $available = $this->resources->snapshot($origin, observedAt: $now)['hydrogen']['stock'];
        $route['fuelMissing'] = max(0.0, $fuel - $available);

        return $route;
    }

    /** @return list<FleetShip> */
    public function available(PlayerUniverse $member, Planet $origin): array
    {
        if ($origin->owner?->id !== $member->id || $origin->solarSystem->galaxy->universe->id !== $member->universe->id) {
            return [];
        }
        $idle = $this->repository->one(Fleet::class, ['homePlanet' => $origin, 'playerUniverse' => $member, 'status' => 'idle']);
        if (!$idle instanceof Fleet) {
            return [];
        }
        $ships = $this->catalog->forUniverse($member->universe)['catalog']['ships'];

        return array_values(array_filter(
            $this->repository->all(FleetShip::class, ['fleet' => $idle]),
            static fn (FleetShip $ship): bool => $ship->quantity > 0 && isset($ships[$ship->slug]) && self::selectable($ships[$ship->slug]),
        ));
    }

    /**
     * @param array<string,array<string,int>> $composition
     * @param array{seconds:int, fuel:float, waveToken:?string}|null $review Devis serveur présenté au joueur, absent pour une recette interne.
     */
    public function send(
        PlayerUniverse $member,
        Planet $origin,
        NorthpolWave $wave,
        array $composition,
        float $ratio,
        string $requestKey,
        ?array $review = null,
        int $orbitHours = 0,
    ): ?NorthpolFlight {
        return $this->manager->transaction(function () use ($member, $origin, $wave, $composition, $ratio, $requestKey, $review, $orbitHours): ?NorthpolFlight {
            $this->guard->lock($member, $origin, currentReads: true);
            $this->vacations->assertCanSendFleet($member);
            if ($wave->edition->universe->id !== $member->universe->id) {
                throw new \DomainException('Cette vague n’est pas accessible dans votre univers.');
            }
            if (!$this->guard->receipt($member, $requestKey)) {
                return null;
            }

            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if ($review !== null) {
                // Relire la vague sous le verrou d’univers acquis par ActionGuard.
                // Un trajet inchangé ne valide pas un devis présenté pour une ancienne date.
                $this->manager->lockCurrent($wave);
                $this->assertPlayerWave($member, $wave, $now);
                if (($review['waveToken'] ?? null) !== $wave->workToken) {
                    throw new \DomainException('Le calendrier de cette vague a changé. Vérifiez le nouveau trajet avant de confirmer.');
                }
            }
            $idle = $this->idle($member, $origin);
            $this->manager->lockCurrent($idle);
            $prepared = $this->prepareRoute($member, $origin, $wave, $idle, $composition, $ratio, $now, true, $orbitHours);
            $route = $prepared['route'];
            $orders = $prepared['orders'];
            $movement = $route['movement'];
            if ($review !== null && ($movement['seconds'] !== $review['seconds'] || abs($movement['total_fuel'] - $review['fuel']) > 0.000001)) {
                throw new \DomainException('La durée ou le carburant a changé. Vérifiez le nouveau trajet avant de confirmer.');
            }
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
            $fleet->orbitDurationSeconds = $orbitHours * 3600;
            $fleet->orbitFuel = $movement['orbit_fuel'];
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

            $flight = $this->flights->register($wave, $fleet);
            if ($review !== null) {
                // register() a relu vague et édition sous les verrous du départ.
                $confirmedAt = $this->clock->now();
                $this->assertPlayerWave($member, $wave, $confirmedAt);
                if ($confirmedAt->getTimestamp() > $route['latestDeparture']->getTimestamp()) {
                    throw new \DomainException('L’heure limite de départ vient d’être dépassée. Vérifiez une vague ultérieure.');
                }
            }

            return $flight;
        });
    }

    private function idle(PlayerUniverse $member, Planet $origin): Fleet
    {
        $idle = $this->repository->one(Fleet::class, ['homePlanet' => $origin, 'playerUniverse' => $member, 'status' => 'idle']);
        if (!$idle instanceof Fleet) {
            throw new \DomainException('Aucun vaisseau ne peut quitter cette colonie.');
        }

        return $idle;
    }

    private function assertPlayerWave(PlayerUniverse $member, NorthpolWave $wave, \DateTimeImmutable $now): void
    {
        $edition = $wave->edition;
        if (!$member->isPlayerControlled() || !$member->universe->isAccessible($now)
            || $edition->universe->id !== $member->universe->id
            || $edition->publishedAt === null || $edition->publishedAt->getTimestamp() > $now->getTimestamp()
            || $wave->workToken === null || $wave->resolvedAt !== null || $wave->startsAt->getTimestamp() <= $now->getTimestamp()) {
            throw new \DomainException('Cette vague n’est plus ouverte aux départs.');
        }
    }

    /** @param array<string,array<string,int>> $composition */
    private function prepareRoute(PlayerUniverse $member, Planet $origin, NorthpolWave $wave, Fleet $idle, array $composition, float $ratio, \DateTimeImmutable $now, bool $reserve, int $orbitHours): array
    {
        $config = $this->catalog->forUniverse($member->universe);
        [$ships, $orders] = $this->manifest($member, $idle, $composition, (int) $config['limits']['max_fleet_size'], $reserve);
        if ($ships === []) {
            throw new \DomainException('Sélectionnez au moins un vaisseau sur cette colonie.');
        }
        $tech = $this->repository->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $member]);
        $ships = $this->effects->applyToShips($ships, $tech, $member->universe);

        return [
            'orders' => $orders,
            'route' => $this->route->quote($wave, $origin, $ships, $ratio, $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy'], $now, $reserve, $orbitHours),
        ];
    }

    private static function selectable(array $definition): bool
    {
        return ($definition['mobile'] ?? true) !== false
            && (!isset($definition['allowed_missions']) || in_array('defend', $definition['allowed_missions'], true));
    }

    /**
     * @param array<string,array<string,int>> $composition
     * @return array{list<array<string,mixed>>, list<array{FleetShip,int}>}
     */
    private function manifest(PlayerUniverse $member, Fleet $idle, array $composition, int $remaining, bool $reserve): array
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
                if ($reserve) {
                    $this->manager->lockCurrent($stock);
                }
                if ($stock->quantity < $quantity) {
                    throw new \DomainException('Vaisseaux indisponibles sur cette colonie.');
                }

                $definition = $this->catalog->getTierForUniverse($member->universe, 'ships', $slug, $rank);
                if (!self::selectable($definition)) {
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
