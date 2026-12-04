<?php
namespace App\Service\Fleet;

use App\Entity\{Fleet,FleetShip,Planet,PlayerTechnology,PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{ActionGuard,ResourceService};
use App\Service\Combat\TechnologyEffectCalculator;

final class FleetHold
{
    public function __construct(private GameRepository $repo, private GameManager $manager,
        private GameCatalog $catalog, private TechnologyEffectCalculator $effects,
        private ResourceService $resources, private ActionGuard $guard,
        private \App\Service\Colony\EconomicUnitDeployment $economicDeployment,
        private \App\Service\Combat\LocalGarrison $garrison) {}

    public function ships(Fleet $fleet, array $removed = []): array
    {
        $ships = [];
        foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet]) as $ship) {
            $quantity = $ship->quantity - ($removed[$ship->slug][$ship->tier] ?? 0);
            if ($quantity < 0) throw new \DomainException('Composition indisponible.');
            if ($quantity === 0) continue;
            $definition = $this->catalog->getTierForUniverse($fleet->playerUniverse->universe, 'ships', $ship->slug, $ship->tier);
            $definition['quantity'] = $quantity;$ships[] = $definition;
        }
        $levels = $this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $fleet->playerUniverse]);
        return $this->effects->applyToShips($ships, $levels, $fleet->playerUniverse->universe);
    }

    public function departure(?Fleet $idle, array $composition, float $fuel): array
    {
        if (!$idle) return ['stored_fuel_used' => 0.0, 'planet_fuel' => $fuel];
        $bays = 0.0;
        foreach ($this->ships($idle, $composition) as $ship) {
            $bays += $ship['cargo_capacity'] * $ship['quantity'];
        }
        $freight = array_sum($idle->cargo);
        $tolerance = max(1e-9, $freight * PHP_FLOAT_EPSILON * 64);
        if ($freight > $bays + $tolerance) {
            throw new \DomainException('Les vaisseaux restants ne peuvent pas porter le fret conservé. Déchargez-le ou modifiez la composition.');
        }

        return ['stored_fuel_used' => 0.0, 'planet_fuel' => $fuel];
    }

    public function unload(PlayerUniverse $member, int $planetId, string $kind, string $key): array
    {
        return $this->manager->transaction(function () use ($member, $planetId, $kind, $key): array {
            $planet = $this->repo->find(Planet::class, $planetId);
            if (!$planet) throw new \DomainException('Colonie inaccessible.');
            $this->guard->lock($member, $planet);
            if ($member->player->lockedAt !== null) throw new \DomainException('Compte verrouillé.');
            if ($kind !== 'cargo') throw new \DomainException('Déchargement invalide.');
            if (!$this->guard->receipt($member, $key)) return [];
            $idle = $this->repo->one(Fleet::class, ['playerUniverse' => $member, 'homePlanet' => $planet, 'status' => 'idle']);
            if (!$idle) throw new \DomainException('Aucune réserve embarquée.');
            $this->manager->lock($idle);
            $result = $this->resources->deposit($planet, $idle->cargo);
            $idle->storedFuel = 0;
            $idle->cargo = array_filter($result['overflow'], static fn($amount) => $amount > 0);
            return $result['delivered'];
        });
    }

    /** Sous les verrous de participation, planète et flotte ; indique si les silos n’ont pas pu recevoir une partie du fret. */
    public function install(Fleet $fleet, Planet $planet, bool $discardOverflow = false): bool
    {
        if($planet->owner?->id!==$fleet->playerUniverse->id || $planet->solarSystem->galaxy->universe->id!==$fleet->playerUniverse->universe->id) {
            throw new \DomainException('La nouvelle base ne vous appartient pas dans cet univers.');
        }
        $this->economicDeployment->clear($fleet);
        $result = $this->resources->deposit($planet, $fleet->freight());
        $idle = $this->repo->one(Fleet::class, ['playerUniverse' => $fleet->playerUniverse, 'homePlanet' => $planet, 'status' => 'idle']);
        if (!$idle) {
            $idle = new Fleet();$idle->playerUniverse = $fleet->playerUniverse;$idle->homePlanet = $planet;
            $this->manager->save($idle);$this->manager->flush();
        } else $this->manager->lock($idle);
        $idle->storedFuel = 0;
        $hasOverflow = false;
        foreach ($result['overflow'] as $slug => $amount) {
            if ($amount <= 0) {
                continue;
            }
            $hasOverflow = true;
            // Seul le stationnement ordinaire perd le surplus de ce trajet. Le fret déjà à quai reste intact.
            if (!$discardOverflow) {
                $idle->cargo[$slug] = ($idle->cargo[$slug] ?? 0) + $amount;
            }
        }
        foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet]) as $ship) {
            $stock = $this->repo->one(FleetShip::class, ['fleet' => $idle, 'slug' => $ship->slug, 'tier' => $ship->tier]) ?? new FleetShip();
            $stock->fleet = $idle;$stock->slug = $ship->slug;$stock->tier = $ship->tier;$stock->quantity += $ship->quantity;
            $this->manager->save($stock);$this->manager->remove($ship);
        }
        $fleet->cargo = [];$fleet->reservedFuel = 0;$fleet->storedFuel = 0;
        $fleet->status = 'completed';$fleet->arrivalAt = null;
        $fleet->dispatchToken = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        $this->manager->flush();
        $this->resources->refreshProduction($planet);
        $this->garrison->enlist($planet);

        return $hasOverflow;
    }
}
