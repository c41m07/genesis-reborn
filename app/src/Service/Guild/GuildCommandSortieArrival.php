<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Fleet, GuildCommandConsent, GuildHall};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Fleet\FleetFuelExpenseRecorder;
use App\Service\Player\RelationResolver;

/** Contrôle de l’arrivée du Centre, avant d’appliquer les règles du combat ordinaire. */
final readonly class GuildCommandSortieArrival
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private RelationResolver $relations,
        private FleetFuelExpenseRecorder $fuelExpenses,
    ) {
    }

    /**
     * L’appelant tient déjà les verrous participation, univers et flotte. Le même
     * traitement doit ensuite changer l’état de la flotte, même si la guerre a pris fin.
     *
     * @return array{consent:GuildCommandConsent,may_join:bool}|null
     */
    public function prepareLocked(Fleet $fleet, string $token, \DateTimeImmutable $now): ?array
    {
        if ($fleet->mission !== GuildCommandSortieDeparture::MISSION || $fleet->status !== 'traveling'
            || !hash_equals($fleet->dispatchToken, $token) || $fleet->arrivalAt === null || $fleet->arrivalAt > $now) {
            return null;
        }
        $consent = $this->repository->one(GuildCommandConsent::class, ['fleetId' => $fleet->id, 'sortieToken' => $token]);
        if (!$consent instanceof GuildCommandConsent) {
            throw new \LogicException('Reçu d’arrivée de sortie du Centre absent.');
        }
        $this->manager->lockCurrent($consent);
        $snapshot = $consent->sortieSnapshotFor($token);
        $plan = $consent->plan;
        $owner = $fleet->playerUniverse;
        if ($snapshot === null || $plan->launchedAt === null || $plan->universeId !== $owner->universe->id
            || $consent->ownerId !== $owner->id || $consent->homeColonyId !== $fleet->homePlanet->id) {
            throw new \LogicException('Reçu d’arrivée de sortie du Centre incohérent.');
        }
        $spent = (float) $fleet->navigation['one_way_fuel'];
        GuildCommandSortieFuel::burnSegment($fleet, $consent->openHallFuelReservation(), $spent, (float) $snapshot['dock']['reserved_fuel']);
        $this->fuelExpenses->recordBurnLocked($fleet, $spent, 'outbound');

        $hall = $this->repository->find(GuildHall::class, $plan->hallId);
        $target = $fleet->destination;
        if ($target !== null) {
            $this->manager->lockCurrent($target);
        }
        $ownGuild = $this->relations->guild($owner);
        $enemy = $target?->owner !== null ? $this->relations->guild($target->owner) : null;

        return [
            'consent' => $consent,
            'may_join' => $hall instanceof GuildHall && $hall->placedAt !== null && $hall->guild->archivedAt === null
                && $hall->guild->id === $plan->guildId && $owner->isPlayerControlled() && $ownGuild?->id === $plan->guildId
                && $target?->id === $plan->targetColonyId && !$target->npcPlanet && $target->owner?->id === $plan->targetOwnerId
                && $enemy?->id === $plan->enemyGuildId && $this->relations->guildStatus($ownGuild, $enemy) === 'enemies',
        ];
    }
}
