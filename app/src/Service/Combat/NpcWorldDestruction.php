<?php
namespace App\Service\Combat;

use App\Entity\{Fleet, FleetShip, Planet, PlanetBuilding, PlanetDefense, PlanetNpcShip, PlanetResource, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Queue\QueueService;
use Symfony\Component\Uid\Uuid;

final class NpcWorldDestruction
{
    public function __construct(private GameRepository $repo, private GameManager $manager, private QueueService $queues) {}

    /** Le combat ou l’occupation détient le verrou de la planète. Conserver la position et les références des rapports. */
    public function destroyLocked(Planet $planet, Fleet $winner): void
    {
        if (!$winner->destroysNpcWorld() || !$winner->matchesConquestTarget($planet)
            || !$winner->playerUniverse->isPlayerControlled() || $winner->playerUniverse->universe->id !== $planet->solarSystem->galaxy->universe->id) {
            throw new \DomainException('Cette position ne peut plus être détruite.');
        }
        $this->queues->cancelForCaptureLocked($planet, $planet->owner);
        foreach ([PlanetBuilding::class, PlanetDefense::class, PlanetNpcShip::class, PlanetResource::class] as $class) {
            foreach ($this->repo->all($class, ['planet' => $planet]) as $asset) $this->manager->remove($asset);
        }
        $pilot = $planet->owner ?? $this->repo->one(PlayerUniverse::class, ['nativeNpcOrigin' => $planet]);
        if ($pilot !== null) {
            foreach ($this->repo->remainingNpcFleets($planet, $pilot) as $fleet) {
                $this->manager->lockCurrent($fleet);
                if ($fleet->homePlanet->id !== $planet->id || $fleet->playerUniverse->id !== $pilot->id) continue;
                foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet]) as $ship) $ship->quantity = 0;
                $fleet->status = 'completed';
                $fleet->cargo = [];
                $fleet->reservedFuel = $fleet->orbitFuel = $fleet->storedFuel = 0;
                $fleet->arrivalAt = null;
                $fleet->dispatchToken = Uuid::v4()->toRfc4122();
            }
        }
        $planet->owner = null;
        $planet->acquiredAt = null;
        $planet->npcPlanet = false;
        $planet->npcWorldDestroyed = true;
        $planet->npcGarrisonInitialized = false;
        $planet->conquestLevel = 1;
        $planet->npcDevelopment = null;
        $planet->npcNextActionAt = null;
        $planet->voraclysDamage = null;
        $planet->buildingQueueStartedAt = $planet->researchQueueStartedAt = $planet->shipyardQueueStartedAt = null;
        $planet->name = $planet->solarSystem->name.' · '.$planet->position;
    }
}
