<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Fleet, FleetShip, GuildCommandConsent, GuildHall, GuildHallConvoy, OutboxMessage, SolarSystem};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Fleet\{FleetDispatch, FleetFuelExpenseRecorder, FleetHold, FleetNavigation};
use App\Service\Notification\NotificationService;
use App\Service\Player\RelationResolver;
use Symfony\Component\Uid\Uuid;

/** Reprend la sortie sous les verrous du worker de flottes, après le combat. */
final readonly class GuildCommandSortieReturn
{
    public const RESOLVED = 'hall_resolved';

    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private GuildHallStockStore $stock,
        private RelationResolver $relations,
        private FleetDispatch $dispatch,
        private FleetNavigation $navigation,
        private FleetHold $hold,
        private FleetFuelExpenseRecorder $fuelExpenses,
        private NotificationService $notifications,
    ) {
    }

    /** Le combat ne prend pas le verrou d'univers après avoir verrouillé la planète. */
    public function deferAfterCombat(Fleet $fleet, \DateTimeImmutable $now): void
    {
        if ($fleet->status !== 'attacking') {
            throw new \LogicException('Le Centre attend une flotte engagée dans le combat.');
        }
        $fleet->status = self::RESOLVED;
        $fleet->arrivalAt = $now;
        // On conserve le jeton d’aller jusqu’au raccordement au reçu. Une
        // redélivrance de l’aller ne peut plus consommer ce trajet dans cet état.
        $message = new OutboxMessage();
        $message->kind = OutboxMessage::HALL_FLEET;
        $message->targetId = $fleet->id;
        $message->token = $fleet->dispatchToken;
        $message->dueAt = $now;
        $this->manager->save($message);
    }

    /** Le worker possède les verrous de participation, d’univers et de flotte. */
    public function departLocked(Fleet $fleet, string $outboundToken, \DateTimeImmutable $now): void
    {
        $consent = $this->receipt($fleet, 'sortieToken', $outboundToken);
        $snapshot = $consent->sortieSnapshotFor($outboundToken);
        if ($snapshot === null) {
            throw new \LogicException('Trajet aller du Centre absent.');
        }
        $reservation = $consent->openHallFuelReservation();
        $spentOutbound = (float) $fleet->navigation['one_way_fuel'];
        $hall = $this->originalHall($consent);

        if ($fleet->status === self::RESOLVED && !$this->hasSurvivors($fleet)) {
            // Le carburant encore embarqué avec les vaisseaux détruits est perdu.
            $this->settle($hall, $consent, $reservation, $now);
            $fleet->cargo = [];
            $fleet->reservedFuel = 0.0;
            $fleet->storedFuel = 0.0;
            $fleet->status = 'completed';
            $fleet->arrivalAt = null;
            $fleet->dispatchToken = Uuid::v4()->toRfc4122();

            return;
        }

        $toHall = $hall !== null && $this->canDock($fleet, $hall, $snapshot);
        $fleet->navigation = $snapshot[$toHall ? 'hall_return' : 'colony_return'];
        $fleet->travelSeconds = (int) $fleet->navigation['seconds'];
        $fleet->status = 'returning';
        $fleet->departureAt = $now;
        $fleet->arrivalAt = $now->modify('+'.$fleet->travelSeconds.' seconds');
        $this->navigation->beginLeg($fleet, $now);
        $this->dispatch->schedule($fleet);
        $consent->recordSortieReturn($outboundToken, $fleet->dispatchToken, $toHall, $spentOutbound);
    }

    /** Consomme le mouvement une seule fois, avant de rendre la flotte réutilisable. */
    public function finishLocked(Fleet $fleet, string $token, \DateTimeImmutable $now): void
    {
        $consent = $this->receipt($fleet, 'sortieReturnToken', $token);
        $snapshot = $consent->openSortieReturnFor($token);
        if ($snapshot === null) {
            throw new \LogicException('Trajet retour du Centre absent.');
        }
        $outbound = $snapshot['return']['spent_outbound'];
        $return = (float) $fleet->navigation['one_way_fuel'];
        $private = (float) $snapshot['dock']['reserved_fuel'];
        $reservation = $consent->openHallFuelReservation();
        $remaining = $reservation - $outbound;
        // Le devis réserve aller + maximum des deux retours : tolérer uniquement
        // l'écart binaire d’une soustraction, pas un dépassement réel de la réserve.
        if ($return > $remaining && $return - $remaining <= max(1.0e-9, $reservation * PHP_FLOAT_EPSILON * 64)) {
            $return = $remaining;
        }
        GuildCommandSortieFuel::burnSegment($fleet, $remaining, $return, $private);
        $this->fuelExpenses->recordBurnLocked($fleet, $return, 'return');
        GuildCommandSortieFuel::unload($fleet, $remaining - $return, $private);
        $hall = $this->originalHall($consent);
        $this->settle($hall, $consent, min($reservation, $outbound + $return), $now);

        $fleet->mission = GuildHallConvoy::MISSION;
        $fleet->destination = null;
        $fleet->returnPlanet = null;
        $fleet->arrivalAt = null;
        $fleet->dispatchToken = Uuid::v4()->toRfc4122();
        if ($snapshot['return']['to_hall']) {
            $this->reachDock($fleet, $hall, $snapshot, $now);

            return;
        }

        $home = $fleet->homePlanet;
        $this->manager->lockCurrent($home);
        // Le trajet a déjà été payé par le Hall. La réserve personnelle intacte
        // redevient du fret, au sol ou en attente sur la position effectivement atteinte.
        $fleet->reservedFuel = 0.0;
        $fleet->storedFuel = 0.0;
        $fleet->destinationSystem = $home->solarSystem;
        if ($home->owner?->id === $fleet->playerUniverse->id
            && $home->solarSystem->galaxy->universe->id === $fleet->playerUniverse->universe->id) {
            $this->hold->install($fleet, $home);
            $this->notice($fleet, 'Votre flotte du Centre est rentrée sur '.$home->name.'.');

            return;
        }

        $fleet->navigation['hall_recovery']['position_planet_id'] = $home->id;
        $fleet->status = 'hall_wait';
        $this->notice($fleet, 'Flotte du Centre en attente : la colonie de retour ne vous appartient plus.');
    }

    private function reachDock(Fleet $fleet, ?GuildHall $hall, array $snapshot, \DateTimeImmutable $now): void
    {
        $dock = $snapshot['dock'];
        $system = $this->repository->find(SolarSystem::class, $dock['navigation']['target'][0]);
        if (!$system instanceof SolarSystem || $system->galaxy->universe->id !== $fleet->playerUniverse->universe->id) {
            throw new \LogicException('Système du quai d’origine invalide.');
        }
        $fleet->destinationSystem = $system;
        $fleet->navigation = $dock['navigation'];
        $fleet->travelSeconds = (int) $dock['travel_seconds'];
        $fleet->speedRatio = (float) $dock['speed_ratio'];
        $fleet->departureAt = null;
        $fleet->status = GuildCommandBerth::DOCKED;
        if ($hall !== null && $this->canDock($fleet, $hall, $snapshot)) {
            $this->notice($fleet, 'Votre flotte est de retour au Centre de commandement.');

            return;
        }

        // Le Hall a disparu ou l’adhésion a changé pendant le vol. La flotte
        // atteint d’abord l’ancien quai, puis utilise son trajet privé d’évacuation.
        $fleet->status = 'returning';
        $fleet->departureAt = $now;
        $fleet->arrivalAt = $now->modify('+'.$fleet->travelSeconds.' seconds');
        $this->navigation->beginLeg($fleet, $now);
        $this->dispatch->schedule($fleet);
        $this->notice($fleet, 'Centre indisponible : votre flotte revient à sa colonie.');
    }

    private function canDock(Fleet $fleet, GuildHall $hall, array $snapshot): bool
    {
        return $hall->placedAt !== null
            && $hall->solarSystem?->id === ($snapshot['dock']['navigation']['target'][0] ?? null)
            && $fleet->playerUniverse->isPlayerControlled()
            && $this->relations->guild($fleet->playerUniverse)?->id === $hall->guild->id
            && GuildCommandBerth::built($this->repository, $hall);
    }

    private function originalHall(GuildCommandConsent $consent): ?GuildHall
    {
        $plan = $consent->plan;
        $hall = $this->repository->find(GuildHall::class, $plan->hallId);
        if (!$hall instanceof GuildHall) {
            return null;
        }
        $this->manager->lockCurrent($hall);

        return $hall->guild->id === $plan->guildId && $hall->guild->universe->id === $plan->universeId
            && $hall->guild->archivedAt === null ? $hall : null;
    }

    private function receipt(Fleet $fleet, string $field, string $token): GuildCommandConsent
    {
        $consent = $this->repository->one(GuildCommandConsent::class, ['fleetId' => $fleet->id, $field => $token]);
        if (!$consent instanceof GuildCommandConsent || $consent->ownerId !== $fleet->playerUniverse->id
            || $consent->homeColonyId !== $fleet->homePlanet->id
            || $consent->plan->universeId !== $fleet->playerUniverse->universe->id) {
            throw new \LogicException('Reçu de retour du Centre incohérent.');
        }
        $this->manager->lockCurrent($consent);

        return $consent;
    }

    private function settle(?GuildHall $hall, GuildCommandConsent $consent, float $spent, \DateTimeImmutable $now): void
    {
        if ($hall === null) {
            $consent->settleHallFuel($spent, $now);

            return;
        }
        $this->stock->settleSortieFuelLocked($hall, $consent, $spent, $now);
    }

    private function hasSurvivors(Fleet $fleet): bool
    {
        foreach ($this->repository->all(FleetShip::class, ['fleet' => $fleet]) as $ship) {
            if ($ship->quantity > 0) {
                return true;
            }
        }

        return false;
    }

    private function notice(Fleet $fleet, string $message): void
    {
        $this->notifications->enqueue($fleet->playerUniverse, $message, journalKind: 'arrival');
    }
}
