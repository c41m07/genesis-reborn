<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Fleet, GuildCommandPlan, Planet, PlayerUniverse};
use App\Manager\GameManager;
use App\Service\Fleet\{FleetDispatch, FleetNavigation};
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Lance uniquement les flottes dont le propriétaire a consenti à ce plan. */
final readonly class GuildCommandSortieDeparture
{
    public const MISSION = 'hall_command';

    public function __construct(
        private GameManager $manager,
        private EntityManagerInterface $em,
        private GuildCommandPlanning $planning,
        private GuildCommandSortieQuote $quote,
        private GuildHallStockStore $stock,
        private FleetDispatch $dispatch,
        private \App\Service\Combat\AttackQuota $quota,
        private FleetNavigation $navigation,
        private ClockInterface $clock,
    ) {
    }

    /** @param list<int> $fleetIds */
    public function launch(
        PlayerUniverse $actor, int $guildId, int $hallId, int $planId, array $fleetIds,
        float $ratio, string $key, string $confirmation,
    ): ?GuildCommandPlan {
        return $this->manager->transaction(function () use ($actor, $guildId, $hallId, $planId, $fleetIds, $ratio, $key, $confirmation): ?GuildCommandPlan {
            $selection = $this->planning->lockLaunch($actor, $guildId, $hallId, $planId, $fleetIds, $key);
            if ($selection === null) {
                return null;
            }
            ['plan' => $plan, 'hall' => $hall, 'target' => $target, 'fleets' => $fleets, 'consents' => $consents] = $selection;
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $quote = $this->quote->forLockedSelection($plan, $hall, $fleets, $target, $ratio, $now);
            if (!hash_equals($quote['confirmation'], $confirmation)) {
                throw new \DomainException('Le trajet ou les accords ont changé. Demandez un nouveau devis.');
            }

            $this->removeRecoveryProtectionLocked($fleets);
            $reservations = [];
            foreach ($quote['routes'] as $id => $route) {
                $reservations[] = ['consent' => $consents[$id], 'fuel' => $route['reserved_hall_fuel']];
            }
            $this->stock->reserveSortieFuelLocked($hall, $reservations);

            $arrival = $now->modify('+'.$quote['duration'].' seconds');
            foreach ($fleets as $fleet) {
                $route = $quote['routes'][$fleet->id];
                $dock = $this->departLocked($fleet, $target, $ratio, $route['outbound']['navigation'], $arrival, $route['reserved_hall_fuel']);
                $this->quota->reserveLocked($fleet, $target->owner, $guildId);
                $consents[$fleet->id]->recordSortie($fleet->dispatchToken, [
                    'hall_return' => $route['hall_return']['navigation'],
                    'colony_return' => $route['colony_return']['navigation'],
                    'dock' => $dock,
                ]);
            }
            $plan->launchedAt = $now;

            return $plan;
        });
    }

    /**
     * Comme pour une attaque ordinaire, l'ordre d'attaque retire la protection
     * après pertes des empires engagés. L'univers est déjà verrouillé : on ne
     * doit jamais attendre une participation qui attend elle-même cet univers.
     *
     * @param list<Fleet> $fleets
     */
    private function removeRecoveryProtectionLocked(array $fleets): void
    {
        $owners = [];
        foreach ($fleets as $fleet) {
            $owners[$fleet->playerUniverse->id] = $fleet->playerUniverse;
        }
        ksort($owners, SORT_NUMERIC);
        $connection = $this->em->getConnection();
        foreach ($owners as $owner) {
            try {
                $locked = $connection->fetchOne('SELECT id FROM player_universe WHERE id = ? FOR UPDATE NOWAIT', [$owner->id]);
            } catch (LockWaitTimeoutException) {
                throw new \DomainException('Une flotte est occupée par une autre opération. Recalculez le départ.');
            }
            if ($locked === false) {
                throw new \DomainException('Un propriétaire de flotte n’est plus disponible.');
            }
            $this->manager->lockCurrent($owner);
            $owner->recoveryProtectedUntil = null;
        }
    }

    /** La réserve de guilde occupe la soute mais n’est pas du fret récupérable. */
    private function departLocked(
        Fleet $fleet, Planet $target, float $ratio, array $navigation, \DateTimeImmutable $arrival, float $hallFuel,
    ): array {
        $dock = [
            'navigation' => $fleet->navigation,
            'travel_seconds' => $fleet->travelSeconds,
            'speed_ratio' => $fleet->speedRatio,
            'reserved_fuel' => $fleet->reservedFuel,
        ];
        $fleet->mission = self::MISSION;
        $fleet->status = 'traveling';
        $fleet->destination = $target;
        $fleet->destinationSystem = $target->solarSystem;
        $fleet->speedRatio = $ratio;
        $fleet->travelSeconds = $navigation['seconds'];
        $fleet->departureAt = $arrival->modify('-'.$fleet->travelSeconds.' seconds');
        $fleet->arrivalAt = $arrival;
        $fleet->navigation = $navigation;
        $fleet->reservedFuel += $hallFuel;
        $fleet->cargo['hydrogen'] = ($fleet->cargo['hydrogen'] ?? 0.0) + $hallFuel;
        // Le déplacement d’une flotte plus rapide ne commence pas au clic.
        $this->navigation->beginLeg($fleet, $fleet->departureAt);
        $this->dispatch->schedule($fleet);

        return $dock;
    }
}
