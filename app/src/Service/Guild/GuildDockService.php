<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Fleet, FleetShip, GuildDockOrder, GuildHall, GuildHallBuilding, Planet, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;

/** Point d’entrée métier du Dock pour le devis et la confirmation de modernisation. */
final readonly class GuildDockService
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private GuildHallAccess $hallAccess,
        private GuildDockReservation $reservation,
        private GuildDockQuote $quotes,
        private \App\Service\Colony\ActionGuard $guard,
    ) {
    }

    /** @param array{duration:int,costs:array<string,int>} $accepted */
    public function reserve(
        PlayerUniverse $membership,
        int $guildId,
        int $hallId,
        int $originPlanetId,
        string $requestKey,
        string $ship,
        string $sourceTier,
        int $quantity,
        array $accepted,
    ): GuildDockOrder {
        return $this->manager->transaction(function () use (
            $membership, $guildId, $hallId, $originPlanetId, $requestKey, $ship, $sourceTier, $quantity, $accepted,
        ): GuildDockOrder {
            [$hall, $origin] = $this->lockScope($membership, $guildId, $hallId, $originPlanetId);

            $quote = ['ship' => $ship, 'source_tier' => $sourceTier, 'quantity' => $quantity] + $accepted;
            return $this->reservation->reserveLotsLocked($membership, $hall, $origin, [$requestKey => $quote])[0];
        });
    }

    /**
     * Valide le même Hall et la même colonie que le lancement, sans réserver ni débiter.
     *
     * @return array{ship:string,source_tier:string,target_tier:string,quantity:int,costs:array<string,int>,duration:int,source_duration:int,target_duration:int,source_costs:array<string,int>,target_costs:array<string,int>}
     */
    public function preview(
        PlayerUniverse $membership,
        int $guildId,
        int $hallId,
        int $originPlanetId,
        string $ship,
        string $sourceTier,
        int $quantity,
    ): array {
        return $this->previewFleet($membership, $guildId, $hallId, $originPlanetId, [$ship => [$sourceTier => $quantity]], null)[0];
    }

    /** @param array<string,array<string,int>> $composition */
    public function previewFleet(PlayerUniverse $membership, int $guildId, int $hallId, int $originId, array $composition, ?string $target): array
    {
        return $this->manager->transaction(function () use ($membership, $guildId, $hallId, $originId, $composition, $target): array {
            [, $origin] = $this->lockScope($membership, $guildId, $hallId, $originId);
            $idle = $this->repository->one(Fleet::class, ['playerUniverse' => $membership, 'homePlanet' => $origin, 'status' => 'idle']);
            $available = [];
            if ($idle) {
                foreach ($this->repository->all(FleetShip::class, ['fleet' => $idle]) as $stock) {
                    $available[$stock->slug][$stock->tier] = $stock->quantity;
                }
            }
            if (!$composition) {
                throw new \DomainException('Sélectionnez au moins un vaisseau à moderniser.');
            }
            foreach ($composition as $ship => $tiers) {
                foreach ($tiers as $tier => $count) {
                    if ($count < 1 || $count > ($available[$ship][$tier] ?? 0)) {
                        throw new \DomainException('Quantité de vaisseaux insuffisante sur cette colonie.');
                    }
                }
            }
            return $this->quotes->forFleet($membership, $origin, $composition, $target);
        });
    }

    /** Les lots démarrent ensemble. Un refus annule tous les débits et messages de la sélection. */
    public function reserveFleet(PlayerUniverse $membership, int $guildId, int $hallId, int $originId, string $key, array $quotes): void
    {
        $this->manager->transaction(function () use ($membership, $guildId, $hallId, $originId, $key, $quotes): void {
            [$hall, $origin] = $this->lockScope($membership, $guildId, $hallId, $originId);
            if (!$this->guard->receipt($membership, $key)) {
                return;
            }
            $requests = [];
            foreach ($quotes as $quote) {
                $ship = $quote['ship'];
                $tier = $quote['source_tier'];
                $receipt = substr(hash('sha256', $key.'-'.$ship.'-'.$tier), 0, 32);
                $requests[$receipt] = $quote;
            }
            $this->reservation->reserveLotsLocked($membership, $hall, $origin, $requests);
        });
    }

    public function totalCosts(array $quotes): array
    {
        $total = [];
        foreach ($quotes as $quote) {
            foreach ($quote['costs'] as $material => $amount) {
                $total[$material] = ($total[$material] ?? 0) + $amount;
            }
        }
        return $total;
    }

    /** @return array{GuildHall,Planet} */
    private function lockScope(PlayerUniverse $membership, int $guildId, int $hallId, int $originPlanetId): array
    {
        $hall = $this->hallAccess->lockPlaced($membership, $guildId, $hallId);

        $building = $this->repository->one(GuildHallBuilding::class, ['hall' => $hall, 'slug' => GuildHallBuilding::DOCK]);
        if (!$building instanceof GuildHallBuilding) {
            throw new \DomainException('Le Dock de modernisation doit être construit avant de l’utiliser.');
        }
        $this->manager->lockCurrent($building);
        if ($building->level < 1) {
            throw new \DomainException('Le Dock de modernisation doit être construit avant de l’utiliser.');
        }

        // L’accès a déjà pris les verrous participation → univers → guilde → Hall.
        // Ne pas prendre de verrou sur une colonie tierce avant même le contrôle de portée.
        $origin = $this->repository->find(Planet::class, $originPlanetId);
        if (!$origin instanceof Planet || $origin->owner?->id !== $membership->id
            || $origin->solarSystem->galaxy->universe->id !== $membership->universe->id) {
            throw new \DomainException('Sélectionnez une colonie de votre empire.');
        }
        $this->manager->lockCurrent($origin);
        if ($origin->owner?->id !== $membership->id) {
            throw new \DomainException('Cette colonie ne vous appartient plus.');
        }

        return [$hall, $origin];
    }
}
