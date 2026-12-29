<?php
namespace App\Service\Combat;

use App\Entity\AllianceContract;
use App\Entity\CombatEvent;
use App\Entity\CombatLog;
use App\Entity\CombatParticipant;
use App\Entity\Fleet;
use App\Entity\FleetShip;
use App\Entity\GuildMember;
use App\Entity\Notification;
use App\Entity\OutboxMessage;
use App\Entity\Planet;
use App\Entity\PlanetOccupation;
use App\Entity\PlanetDefense;
use App\Entity\PlanetBuilding;
use App\Entity\PlanetNpcShip;
use App\Entity\PlayerTechnology;
use App\Service\Universe\PlanetNpcSeeder;
use App\Service\Universe\PlanetNameGenerator;
use App\Entity\PlayerDiscovery;
use App\Entity\PlayerUniverse;
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Boost\BoostGrantService;
use App\Service\Boost\BoostEventService;
use App\Service\Boost\TimedBoostEffects;
use App\Service\Colony\ResourceService;
use App\Service\Notification\NotificationService;
use App\Service\Fleet\{FleetNavigation, IntergalacticNavigation};
use App\Service\Guild\{GuildCommandSortieDeparture, GuildCommandSortieReturn};
use App\Service\Report\ReportNoticeWriter;
use App\Service\Player\RelationResolver;
use App\Service\Player\LeaderboardService;
use App\Service\Player\PlayerProtection;
use App\Service\Player\VacationCalendar;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class CombatEventService
{
    private const ORBIT_SPENT_AT_CONTACT = 'orbit_spent_at_contact';

    public function __construct(
        private GameManager $manager,
        private GameRepository $repo,
        private GameCatalog $catalog,
        private ResourceService $resources,
        private CombatSimulator $simulator,
        private CombatRoundCheckpointStore $roundCheckpoints,
        private TechnologyEffectCalculator $technologyEffects,
        private CombatUnitFactory $unitFactory,
        private RelationResolver $relations,
        private LeaderboardService $leaderboard,
        private NotificationService $notifications,
        private ReportNoticeWriter $reportNotices,
        private \App\Service\Player\Achievements $achievements,
        private ClockInterface $clock,
        private PlanetNpcSeeder $npcSeeder,
        private \App\Service\Universe\NpcRaids $npcRaids,
        private PlanetNameGenerator $planetNames,
        private BoostGrantService $boostGrants,
        private BoostEventService $boostEvents,
        private PlayerProtection $playerProtection,
        private VacationCalendar $vacations,
        private GuildCommandSortieReturn $sortieReturn,
        private OccupationService $occupations,
        private NpcWorldDestruction $worldDestruction,
        private \App\Service\Player\EmpireReconstructionScheduler $reconstruction,
        private \App\Service\Queue\QueueService $queues,
        private \App\Service\Fleet\FleetFuelExpenseRecorder $fuelExpenses,
        private TimedBoostEffects $timedBoosts,
        private FleetNavigation $navigation,
        private \App\Repository\AttackCommitmentRepository $commitments,
        #[\Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure(OccupationCaptureService::class)]
        private \Closure $captureService,
    ) {}

    public function canAttack(PlayerUniverse $attacker, Planet $target, ?\DateTimeImmutable $departedAt = null): bool
    {
        return $this->attackFilter($attacker, $departedAt)($target);
    }

    /** Le catalogue réutilise les lectures entre ses planètes. Chaque action obtient un filtre neuf.
     * @param list<Planet> $candidates Planètes découvertes pour une seule lecture du catalogue.
     * @return \Closure(Planet): bool
     */
    public function attackFilter(PlayerUniverse $attacker, ?\DateTimeImmutable $departedAt = null, array $candidates = []): \Closure
    {
        $eligibility = $this->attackEligibility($attacker, $this->occupations->catalogueOccupations($candidates));
        $decisions = [];
        $attackerScore = null;
        return function (Planet $target) use ($attacker, $departedAt, $eligibility, &$decisions, &$attackerScore): bool {
            $result = $eligibility($target);
            if (is_bool($result)) {
                return $result;
            }
            return $decisions[$result->id] ??= $this->attackAllowedByScore(
                $attacker, $result, $departedAt, $this->leaderboard->scoreFor($result), $attackerScore
            );
        };
    }

    /** @return \Closure(Planet): (bool|PlayerUniverse) Décision acquise ou défenseur dont le score reste à vérifier. */
    private function attackEligibility(PlayerUniverse $attacker, array $occupations): \Closure
    {
        $pacts = [];
        $commanderDecisions = [];
        return function (Planet $target) use ($attacker, $occupations, &$pacts, &$commanderDecisions): bool|PlayerUniverse {
            $defender = $target->owner;
            if (!$attacker->isPlayerControlled() || $target->solarSystem->galaxy->universe->id !== $attacker->universe->id) {
                return false;
            }
            if ($defender !== null && ($pacts[$defender->id] ??= $this->relations->nonAggression($attacker, $defender))) {
                return false;
            }
            // Deux colonies du même propriétaire peuvent avoir des occupants ou des flottes hostiles différents.
            $occupation = array_key_exists($target->id, $occupations)
                ? $occupations[$target->id]
                : $this->occupations->activeFor($target);
            if ($occupation !== null) {
                if (!$this->occupations->isEnabled($attacker->universe) || !$this->occupations->canOccupy($attacker) || $attacker->universe->id !== $occupation->occupant->universe->id) {
                    return false;
                }
                if ($this->relations->nonAggression($attacker, $occupation->occupant)) {
                    return false;
                }
                $friendly = $attacker->id === $occupation->occupant->id || $this->relations->allied($attacker, $occupation->occupant);
                return !$friendly || $this->occupationHasHostiles($target, $occupation->occupant);
            }
            if ($this->occupations->isEnabled($attacker->universe) && !$this->occupations->canOccupy($attacker)) {
                return false;
            }
            if ($defender === null) {
                return $target->npcPlanet && !$this->vacations->isActive($attacker);
            }
            return $commanderDecisions[$defender->id] ??= $this->commanderEligibility($attacker, $defender);
        };
    }

    private function commanderEligibility(PlayerUniverse $attacker, PlayerUniverse $defender): bool|PlayerUniverse
    {
        if ($defender->universe->id !== $attacker->universe->id || $this->relations->allied($attacker, $defender)) return false;
        if ($this->vacations->isActive($attacker) || $this->vacations->isActive($defender)) return false;
        if($defender->isForgotten()) return true;
        return $defender;
    }

    private function attackAllowedByScore(PlayerUniverse $attacker, PlayerUniverse $defender, ?\DateTimeImmutable $departedAt, ?array $row, ?array &$attackerScore): bool
    {
        $rules = $this->catalog->rules();
        $defenderScore = $row['total_points'] ?? 0;
        $protection = $rules['new_player_protection'] ?? [];
        $defenderProtection = $row['protection'] ?? $this->playerProtection->status($defender, $defenderScore);
        if ($defenderProtection['active']) return false;
        if (($defenderProtection['status'] ?? null) === 'inactive') return true;
        if ($defenderScore >= AttackStrength::UNRESTRICTED_FROM) return true;
        $attackerScore ??= $this->leaderboard->scoreFor($attacker) ?? [];
        $at = ($departedAt ?? $this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        return AttackStrength::allows($attackerScore['total_points'] ?? 0, $defenderScore,
            $attackerScore['fleet_points'] ?? 0, $row['fleet_points'] ?? 0, $protection['attacker_score_ratio'] ?? 5)
            || $this->commitments->hasRecentDeparture($defender, $attacker, $at)
            || $this->repo->hasRecentAttack($defender, $attacker, $at);
    }

    public function canConquer(PlayerUniverse $attacker, ?Planet $target): bool
    {
        return $target !== null && $this->canConquerWithOccupation($attacker, $target, $this->occupations->activeFor($target));
    }

    public function canConquerWithOccupation(PlayerUniverse $attacker, Planet $target, ?PlanetOccupation $occupation): bool
    {
        if (($target->owner !== null && $this->relations->nonAggression($attacker, $target->owner))
            || ($occupation !== null && $this->relations->nonAggression($attacker, $occupation->occupant))) {
            return false;
        }
        if ($occupation !== null) {
            return $this->occupations->isEnabled($attacker->universe)
                && $this->occupations->canOccupy($attacker) && $attacker->universe->id === $occupation->occupant->universe->id
                && $attacker->id !== $occupation->occupant->id && !$this->relations->allied($attacker, $occupation->occupant)
                && (bool) ($this->catalog->forUniverse($attacker->universe)['features']['planet_conquest'] ?? false);
        }
        if ($this->occupations->isEnabled($attacker->universe)) {
            return $this->occupations->canStartOnUnoccupied($attacker, $target)
                && (bool) ($this->catalog->forUniverse($attacker->universe)['features']['planet_conquest'] ?? false);
        }
        return $attacker->isPlayerControlled()
            && (($target->owner === null && $target->npcPlanet) || $target->owner?->isForgotten())
            && $target->solarSystem->galaxy->universe->id === $attacker->universe->id
            && !$this->vacations->isActive($attacker)
            && (bool) ($this->catalog->forUniverse($attacker->universe)['features']['planet_conquest'] ?? false);
    }

    public function canDefend(PlayerUniverse $defender, ?Planet $target): bool
    {
        if($target!==null && $this->occupations->activeFor($target)!==null) return $this->occupations->canReinforce($defender,$target);
        return $target !== null && $target->owner !== null
            && $target->owner->universe->id === $defender->universe->id
            && !$this->vacations->isActive($defender) && !$this->vacations->isActive($target->owner);
    }

    /** Place une flotte en défense pour une fenêtre, ou l'ajoute au combat déjà ouvert. */
    public function arriveDefender(Fleet $fleet): bool
    {
        $planet = $fleet->destination;
        if($planet!==null && ($occupation=$this->occupations->activeFor($planet))!==null) {
            $this->manager->lock($planet);
            if(!$this->occupations->acceptsReinforcement($fleet)) return false;
            if($fleet->status==='occupying') return true;
            $pending=$this->repo->one(CombatEvent::class,['planet'=>$planet,'status'=>'pending']);
            if(($pending!==null || $this->occupationHasHostiles($planet,$occupation->occupant)) && !$this->joinAttack($fleet)) return false;
            if(!$this->occupations->stationReinforcementLocked($fleet)) return false;
            if($pending===null) $pending=$this->repo->one(CombatEvent::class,['planet'=>$planet,'status'=>'pending']);
            if($pending!==null) { $ids=$pending->combatSnapshot['occupation']['fleet_ids']??[];$ids[]=$fleet->id;$pending->combatSnapshot['occupation']['fleet_ids']=array_values(array_unique($ids)); }
            $this->notifications->enqueue($fleet->playerUniverse,'Votre flotte renforce l’occupation de '.$planet->name.'. Son échéance reste inchangée.',journalKind:'combat');
            return true;
        }
        if($fleet->mission==='defend' && $fleet->orbitDurationSeconds>0) return false;
        if (!$planet || !$planet->owner || !$this->canDefend($fleet->playerUniverse, $planet)) {
            return false;
        }
        $this->manager->lock($planet);
        $now = $this->clock->now();
        $arrivalAt = $fleet->arrivalAt ?? $now;
        $events = $this->repo->all(CombatEvent::class, ['planet' => $planet, 'status' => 'pending'], ['id' => 'DESC']);
        $latestEvent = $this->repo->all(CombatEvent::class, ['planet' => $planet], ['id' => 'DESC'])[0] ?? null;
        if ($events === [] && $latestEvent?->status === 'resolved' && $fleet->departureAt < $latestEvent->startedAt->modify('+' . $latestEvent->currentRound * 60 . ' seconds')) {
            return false;
        }
        $event = null;
        foreach ($events as $candidate) {
            if ($candidate->resolveAt >= $arrivalAt) {
                $event = $candidate;
                break;
            }
        }
        if ($event) {
            $participant = $this->repo->one(CombatParticipant::class, ['combatEvent' => $event, 'fleet' => $fleet]);
            if (!$participant) {
                $participant = new CombatParticipant();
                $participant->combatEvent = $event;
                $participant->fleet = $fleet;
                $participant->playerUniverse = $fleet->playerUniverse;
                $participant->role = 'defender';
                $participant->arrivalAt = $arrivalAt;
                $participant->arrivalRound = $this->arrivalRound($event, $arrivalAt);
                $this->manager->save($participant);
                $this->notifyReinforcement($planet, $fleet);
            }
            $fleet->status = 'defending';
            $fleet->arrivalAt = null;
            $fleet->dispatchToken = Uuid::v4()->toRfc4122();
            return true;
        }
        if ($events !== []) {
            return false;
        }
        $window = max(1, (int) ($this->catalog->rules()['combat_window_seconds'] ?? 600));
        $fleet->status = 'defending';
        $fleet->departureAt = $now;
        $fleet->arrivalAt = $now->modify('+' . $window . ' seconds');
        $fleet->dispatchToken = Uuid::v4()->toRfc4122();
        $outbox = new OutboxMessage();
        $outbox->kind = 'fleet';
        $outbox->targetId = $fleet->id;
        $outbox->token = $fleet->dispatchToken;
        $outbox->dueAt = $fleet->arrivalAt;
        $this->manager->save($outbox);
        return true;
    }

    public function canOrbit(PlayerUniverse $sender, ?Planet $target): bool
    {
        return $target !== null && $target->owner !== null
            && $target->owner->id !== $sender->id
            && $target->owner->universe->id === $sender->universe->id
            && !$this->vacations->isActive($sender) && !$this->vacations->isActive($target->owner)
            && $this->relations->canStationDefenders($sender, $target->owner);
    }

    public function orbitAutoAccepted(PlayerUniverse $sender, ?Planet $target): bool
    {
        if (!$this->canOrbit($sender, $target)) {
            return false;
        }
        $contract = $this->relations->contract($sender, $target->owner);
        return $contract?->status === 'accepted';
    }

    public function notifyOrbitRequest(Fleet $fleet): void
    {
        $planet = $fleet->destination;
        if (!$planet?->owner) {
            return;
        }
        $host = $planet->owner;
        $discovered = (bool) $this->repo->one(PlayerDiscovery::class, [
            'playerUniverse' => $host,
            'solarSystem' => $fleet->homePlanet->solarSystem,
        ]);
        $origin = $fleet->homePlanet->coordinates();
        $message = $discovered
            ? 'Demande d’orbite sur ' . $planet->name . ' par ' . $fleet->playerUniverse->getDisplayName() . ' depuis ' . $origin . '.'
            : 'Demande d’orbite sur ' . $planet->name . ' depuis un système non découvert ; identité à confirmer.';
        $this->notifications->enqueue($host, $message,journalKind:'combat');
    }

    public function joinOpenDefense(Fleet $fleet, ?\DateTimeImmutable $arrivalAt = null): bool
    {
        $planet = $fleet->destination;
        if (!$planet) {
            return false;
        }
        $latestEvent = $this->repo->all(CombatEvent::class, ['planet' => $planet], ['id' => 'DESC'])[0] ?? null;
        if ($latestEvent?->status === 'resolved' && $fleet->departureAt < $latestEvent->startedAt->modify('+' . $latestEvent->currentRound * 60 . ' seconds')) {
            return false;
        }
        foreach ($this->repo->all(CombatEvent::class, ['planet' => $planet, 'status' => 'pending'], ['id' => 'DESC']) as $event) {
            // Seul un vol déjà autorisé peut franchir la fin de fenêtre pendant sa livraison.
            $windowClosed = $fleet->status === 'traveling' && $arrivalAt !== null
                ? $arrivalAt > $event->resolveAt
                : $this->clock->now() >= $event->resolveAt;
            if ($windowClosed || ($arrivalAt !== null
                && $event->currentRound >= max(1, (int)($this->catalog->rules()['max_combat_rounds'] ?? 10)))) {
                continue;
            }
            $existing = $this->repo->one(CombatParticipant::class, ['combatEvent' => $event, 'fleet' => $fleet]);
            if (!$existing) {
                $participant = new CombatParticipant();
                $participant->combatEvent = $event;
                $participant->fleet = $fleet;
                $participant->playerUniverse = $fleet->playerUniverse;
                $participant->role = 'defender';
                $participant->arrivalAt = $arrivalAt ?? $this->clock->now();
                $participant->arrivalRound = $this->arrivalRound($event, $participant->arrivalAt);
                if ($arrivalAt !== null) {
                    // Une arrivée traitée en retard ne rejoue aucun round déjà résolu.
                    $participant->arrivalRound = max($event->currentRound+1, $participant->arrivalRound);
                }
                $this->rememberOrbitAtContact($event, $fleet);
                $this->manager->save($participant);
                $this->notifyReinforcement($planet, $fleet);
            }
            $fleet->status = 'defending';
            $fleet->arrivalAt = null;
            $fleet->dispatchToken = Uuid::v4()->toRfc4122();
            return true;
        }
        return false;
    }

    private function canJoinAttack(Fleet $fleet, Planet $target): bool
    {
        if ($fleet->playerUniverse->nativeNpcOrigin !== null) {
            return $this->npcRaids->canArrive($fleet, $target);
        }
        return $this->canAttack($fleet->playerUniverse, $target, $fleet->departureAt);
    }

    /** L'occupation, les participations et la planète sont déjà verrouillées par le contrôle à échéance. */
    public function openFinalLocked(PlanetOccupation $occupation): void
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $planet = $occupation->planet;
        if (!$this->manager->isInTransaction() || !$occupation->isActive() || !$occupation->finalEnabled
            || $occupation->finalCombatId !== null || !$planet->owner?->isForgotten() || $now < $occupation->captureAt) {
            throw new \LogicException('Combat final hors échéance ou déjà enregistré.');
        }
        $event = $this->newEvent($planet, $now, $occupation);
        $event->combatSnapshot['occupation']['final_origin'] = $occupation->originCombat->id;
        $occupation->finalCombatId = $event->id;
        $occupation->waitReason = 'final';
        $occupation->nextCheckAt = $event->resolveAt;
        $this->reconstruction->pauseLocked($planet, $now);
        $this->scheduleFirstRound($event);
        $this->registerOccupationForces($event);
        $this->notifications->enqueue($occupation->occupant, 'Combat final de l’occupation sur '.$planet->name.'.', journalKind: 'combat');
    }

    private function newEvent(Planet $planet, \DateTimeImmutable $arrivalAt, ?PlanetOccupation $occupation): CombatEvent
    {
        $window = (int) ($this->catalog->rules()['combat_window_seconds'] ?? 600);
        if ($window < 1) {
            throw new \LogicException('Fenêtre de combat invalide.');
        }
        $event = new CombatEvent();
        $event->planet = $planet;
        $event->startedAt = $arrivalAt;
        $event->resolveAt = $arrivalAt->modify('+'.$window.' seconds');
        $event->seed = random_int(0, 0xffffffff);
        $event->dispatchToken = Uuid::v4()->toRfc4122();
        if ($occupation !== null) {
            $event->combatSnapshot['occupation'] = ['id' => $occupation->id, 'occupant_id' => $occupation->occupant->id, 'fleet_ids' => []];
        }
        $this->manager->save($event);
        $this->manager->flush();

        return $event;
    }

    private function scheduleFirstRound(CombatEvent $event): void
    {
        $outbox = new OutboxMessage();
        $outbox->kind = 'combat';
        $outbox->targetId = $event->id;
        $outbox->token = $event->dispatchToken;
        $outbox->dueAt = $event->startedAt->modify('+60 seconds');
        $this->manager->save($outbox);
    }

    /** Enregistre une arrivée d'attaque dans une fenêtre ouverte ou en crée une. */
    public function joinAttack(Fleet $fleet): bool
    {
        $planet = $fleet->destination;
        if (!$planet) {
            return false;
        }
        if ($fleet->mission === 'conquer') {
            if(!$this->occupations->isEnabled($fleet->playerUniverse->universe) && $fleet->orbitDurationSeconds===OccupationPolicy::DURATION_SECONDS) return false;
            if (!$fleet->matchesConquestTarget($planet) || !$this->canConquer($fleet->playerUniverse, $planet)) return false;
        } elseif (!$this->canJoinAttack($fleet, $planet)) {
            return false;
        }

        $this->manager->lock($planet);
        if ($fleet->mission === 'conquer') {
            if (!$fleet->matchesConquestTarget($planet) || !$this->canConquer($fleet->playerUniverse, $planet)) return false;
        } elseif(!$this->canJoinAttack($fleet, $planet)) {
            return false;
        }
        if($planet->owner===null && $planet->npcPlanet) $this->npcSeeder->seed($planet);
        $arrivalAt = $fleet->arrivalAt ?? $this->clock->now();
        $events = $this->repo->all(CombatEvent::class, ['planet' => $planet, 'status' => 'pending'], ['id' => 'DESC']);
        $latestEvent = $this->repo->all(CombatEvent::class, ['planet' => $planet], ['id' => 'DESC'])[0] ?? null;
        if ($events === [] && $latestEvent?->status === 'resolved' && $fleet->departureAt < $latestEvent->startedAt->modify('+' . $latestEvent->currentRound * 60 . ' seconds')) {
            return false;
        }
        $event = null;
        foreach ($events as $candidate) {
            if ($candidate->resolveAt >= $arrivalAt) {
                $event = $candidate;
                break;
            }
        }
        $isNew = $event === null;
        if ($isNew) {
            // Une ancienne fenêtre échue reste à résoudre par son message idempotent.
            if ($events !== []) {
                return false;
            }
            $event = $this->newEvent($planet, $arrivalAt, $this->occupations->activeFor($planet));
        } else {
            $existing = $this->repo->one(CombatParticipant::class, ['combatEvent' => $event, 'fleet' => $fleet]);
            if ($existing) {
                $fleet->status = 'attacking';
                return true;
            }
        }

        $participant = new CombatParticipant();
        $participant->combatEvent = $event;
        $participant->fleet = $fleet;
        $participant->playerUniverse = $fleet->playerUniverse;
        $context=$event->combatSnapshot['occupation']??null;
        $holder=$context!==null?$this->repo->find(PlayerUniverse::class,$context['occupant_id']):null;
        $friendly=$holder!==null && ($holder->id===$fleet->playerUniverse->id || $this->relations->allied($holder,$fleet->playerUniverse));
        $participant->role = $friendly?'defender':'attacker';
        $participant->arrivalAt = $arrivalAt;
        $participant->arrivalRound = $isNew ? 1 : $this->arrivalRound($event, $participant->arrivalAt);
        $this->manager->save($participant);
        $fleet->status = 'attacking';

        if ($isNew) {
            if($planet->owner?->isForgotten()) {
                $this->queues->synchronize($planet->owner,$event->startedAt);
                $this->reconstruction->pauseLocked($planet,$event->startedAt);
            }
            $this->scheduleFirstRound($event);
            if(isset($event->combatSnapshot['occupation'])) {
                $this->registerOccupationForces($event);
                $this->notifications->enqueue($holder,'Combat ouvert autour de votre occupation sur '.$planet->name.'.',journalKind:'combat');
            } elseif ($planet->owner) {
                $this->registerGarrison($event, $planet->owner);
                $this->notifyAttack($planet, $fleet);
            }
        } else {
            $this->notifyReinforcement($planet, $fleet);
        }

        return true;
    }

    public function resolve(int $eventId, string $token): void
    {
        $memberIds = [];
        do {
            $memberIds = $this->resolveWithRewardMembers($eventId, $token, $memberIds);
        } while ($memberIds !== []);
    }

    /**
     * @param list<int> $memberIds
     * @return list<int> Participations à verrouiller lors de la prochaine tentative.
     */
    private function resolveWithRewardMembers(int $eventId, string $token, array $memberIds): array
    {
        return $this->manager->transaction(function () use ($eventId, $token, $memberIds): array {
            $this->repo->lockRewardMembers($memberIds);
            $event = $this->repo->lockCombatEvent($eventId);
            if (!$event) {
                return [];
            }
            // Rattraper seulement les rounds dont les arrivées ont été vérifiées au même instant.
            $checkedAt = $this->clock->now();
            if ($event->status !== 'pending' || !hash_equals($event->dispatchToken, $token) || $event->startedAt->modify('+' . ($event->currentRound + 1) * 60 . ' seconds') > $checkedAt) {
                return [];
            }
            $firstArrival = $this->repo->earliestTravelingFleetArrival($event->planet);
            if ($firstArrival !== null && $firstArrival <= $checkedAt) {
                $event->dispatchToken = Uuid::v4()->toRfc4122();
                $outbox = new OutboxMessage();
                $outbox->kind = 'combat';
                $outbox->targetId = $event->id;
                $outbox->token = $event->dispatchToken;
                $outbox->dueAt = $this->clock->now()->modify('+1 second');
                $this->manager->save($outbox);
                return [];
            }
            $occupation = isset($event->combatSnapshot['occupation']);
            if (!$occupation) {
                // Un renfort peut s’être inscrit depuis le relevé. Libérer le combat
                // avant d’attendre son propriétaire, puis revérifier le jeton et les arrivées.
                $required = $this->repo->possibleCombatRewardMembers($eventId);
                if (array_diff($required, $memberIds) !== []) {
                    return $required;
                }
            } else {
                $this->registerOccupationForces($event);
                $this->manager->flush();
            }
            $participants = $this->repo->all(CombatParticipant::class, ['combatEvent' => $event], ['id' => 'ASC']);
            if ($occupation) {
                $owners = [];
                foreach ($participants as $participant) {
                    $owners[$participant->playerUniverse->id] = $participant->playerUniverse;
                }
                ksort($owners, SORT_NUMERIC);
                foreach ($owners as $owner) {
                    $this->manager->lock($owner);
                }
            }
            $this->manager->lock($event->planet);
            if ($participants === []) {
                $event->status = 'resolved';
                $this->reconstruction->afterCombatLocked($event->planet);
                return [];
            }

            $rules = $this->catalog->rules();
            $maxRounds = max(1, (int) ($rules['max_combat_rounds'] ?? 10));
            $elapsedSeconds = max(0, $checkedAt->getTimestamp() - $event->startedAt->getTimestamp());
            $targetRound = min($maxRounds, max($event->currentRound + 1, intdiv($elapsedSeconds, 60)));
            $state = $event->combatSnapshot;
            $occupationContext=$state['occupation']??null;
            $snapshot = $state['participants'] ?? [];
            $combatParticipants = $state['combat_participants'] ?? [];
            $snapshotParticipantIds = [];
            foreach ($snapshot as $entry) {
                if (($entry['participant_id'] ?? null) !== null) {
                    $snapshotParticipantIds[(int) $entry['participant_id']] = true;
                }
            }
            $attackerParticipants = array_values(array_filter($participants, static fn (CombatParticipant $p): bool => $p->role === 'attacker'));
            $campByMembership = $this->attackerCamps($attackerParticipants);
            $technologyLevels = [];
            $damageFactors = [];
            $pvp = $event->planet->owner?->isPlayerControlled() === true && !$event->planet->npcPlanet;
            foreach ($participants as $participant) {
                if (isset($snapshotParticipantIds[(int) $participant->id])) {
                    continue;
                }
                $fleet = $participant->fleet;
                $membershipId = $participant->playerUniverse->id;
                $technologyLevels[$membershipId] ??= $fleet->playerUniverse->nativeNpcOrigin !== null
                    ? $fleet->navigation['npc_research']
                    : $this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $participant->playerUniverse]);
                $composition=[];
                foreach($this->repo->all(FleetShip::class,['fleet'=>$fleet],['id'=>'ASC']) as $fleetShip) if($fleetShip->quantity>0) $composition[$fleetShip->slug][$fleetShip->tier]=$fleetShip->quantity;
                $units=$this->unitFactory->ships($participant->playerUniverse->universe,$composition,$technologyLevels[$membershipId]);
                $role = $participant->role;
                if ($pvp && $participant->playerUniverse->isPlayerControlled()) {
                    $effect = $role === 'attacker' ? TimedBoostEffects::PVP_ATTACK : TimedBoostEffects::PVP_DEFENSE;
                    $factor = $damageFactors[$membershipId][$effect] ??= $this->timedBoosts->factor($participant->playerUniverse, $effect, $event->startedAt);
                    foreach ($units as &$unit) {
                        TimedBoostEffects::applyDamage($unit, $factor);
                    }
                    unset($unit);
                }
                $camp = $role === 'attacker' ? ($campByMembership[$membershipId] ?? 'attacker-' . $membershipId) : 'defenders';
                if($occupationContext!==null) $camp=$this->occupationCamp($participant->playerUniverse,$occupationContext,$camp);
                // Une arrivée traitée en retard ne modifie jamais un round déjà validé.
                $arrivalRound = max($event->currentRound + 1, $participant->arrivalRound ?? 1);
                $participant->arrivalRound = $arrivalRound;
                $combatParticipants[] = ['id' => (string) $fleet->id, 'role' => $role, 'camp' => $camp, 'arrival_round' => $arrivalRound, 'units' => $units];
                $snapshot[] = [
                    'participant_id' => $participant->id,
                    'fleet_id' => $fleet->id,
                    'player_universe_id' => $membershipId,
                    'role' => $role,
                    'report_origin_system_id' => (int) ($fleet->navigation['origin'][0] ?? $fleet->homePlanet->solarSystem->id),
                    'report_origin_position' => $fleet->navigation !== null
                        ? ($fleet->navigation['origin'][4] ?? null)
                        : $fleet->homePlanet->position,
                    'camp' => $camp,
                    'arrival_at' => $participant->arrivalAt->format(DATE_ATOM),
                    'arrival_round' => $arrivalRound,
                    'units' => $units,
                    'technology_levels' => $technologyLevels[$membershipId],
                ];
                $snapshotParticipantIds[(int) $participant->id] = true;
            }
            $campByMembership = [];
            foreach ($snapshot as $entry) {
                if (($entry['role'] ?? null) === 'attacker' && isset($entry['player_universe_id'])) {
                    $campByMembership[(int) $entry['player_universe_id']] = $entry['camp'];
                }
            }

            $hasNpcSnapshot = (bool) array_filter($snapshot, static fn (array $entry): bool => ($entry['pve_npc'] ?? false) === true);
            if (!$hasNpcSnapshot && !($occupationContext!==null && ($state['npc_snapshot_initialized']??false))) {
                $npcUnits = [];
                foreach ($this->repo->all(PlanetNpcShip::class, ['planet' => $event->planet], ['id' => 'ASC']) as $npcShip) {
                    if ($npcShip->quantity > 0) $npcUnits[] = $this->catalog->getTierForUniverse($event->planet->solarSystem->galaxy->universe, 'ships', $npcShip->slug, $npcShip->tier) + ['quantity' => $npcShip->quantity];
                }
                if ($npcUnits !== []) {
                    $npcResearch = $event->planet->nativeResearch($this->catalog->npcPreset($event->planet->conquestLevel));
                    $npcUnits = $this->technologyEffects->applyToShips($npcUnits, $npcResearch, $event->planet->solarSystem->galaxy->universe);
                    $npcId = 'npc:' . $event->planet->id;
                    $combatParticipants[] = ['id' => $npcId, 'role' => 'defender', 'camp' => $this->occupationNpcCamp($event,$occupationContext), 'arrival_round' => 1, 'units' => $npcUnits];
                    $snapshot[] = ['participant_id' => null, 'fleet_id' => null, 'player_universe_id' => null, 'role' => 'defender', 'camp' => $this->occupationNpcCamp($event,$occupationContext), 'arrival_at' => $event->startedAt->format(DATE_ATOM), 'arrival_round' => 1, 'units' => $npcUnits, 'technology_levels' => $npcResearch, 'pve_npc' => true, 'planet_id' => $event->planet->id];
                }
            }

            $defenseSnapshots = $state['defenses'] ?? [];
            if (!array_key_exists('defenses', $state)) {
                $defenseFactor = $pvp ? $this->timedBoosts->factor($event->planet->owner, TimedBoostEffects::PVP_DEFENSE, $event->startedAt) : 1.0;
                $defender = $event->planet->owner;
                $defenderLevels = $defender ? ($technologyLevels[$defender->id] ?? null) : [];
                if ($defender === null && $event->planet->npcPlanet) {
                    $defenderLevels = $event->planet->nativeResearch($this->catalog->npcPreset($event->planet->conquestLevel));
                }
                $fortressLevels = null;
                foreach ($this->repo->all(PlanetDefense::class, ['planet' => $event->planet], ['id' => 'ASC']) as $defense) {
                    if ($defense->quantity < 1) {
                        continue;
                    }
                    $defenderLevels ??= $this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $defender]);
                    $fortressLevels ??= $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $event->planet])['fortress'] ?? [];
                    $definition = $this->unitFactory->defense(
                        $event->planet->solarSystem->galaxy->universe,
                        $defense->slug,
                        $defense->tier,
                        $defenderLevels,
                        $fortressLevels,
                    );
                    TimedBoostEffects::applyDamage($definition, $defenseFactor);
                    $defenseSnapshots[] = $definition + [
                        'id' => (string) $defense->id,
                        'camp' => $this->occupationNpcCamp($event,$occupationContext),
                        'quantity' => $defense->quantity,
                        'tier' => $defense->tier,
                    ];
                }
            }
            $modifiers = $state['modifiers'] ?? ($this->catalog->all('combat_modifiers')['modifiers'] ?? []);
            $event->combatSnapshot = ['participants' => $snapshot, 'combat_participants' => $combatParticipants, 'defenses' => $defenseSnapshots, 'modifiers' => $modifiers];
            if (isset($state[self::ORBIT_SPENT_AT_CONTACT])) {
                $event->combatSnapshot[self::ORBIT_SPENT_AT_CONTACT] = $state[self::ORBIT_SPENT_AT_CONTACT];
            }
            if($occupationContext!==null) { $event->combatSnapshot['occupation']=$occupationContext;$event->combatSnapshot['npc_snapshot_initialized']=true; }
            $checkpointMetadata = $state['round_checkpoint'] ?? null;
            $checkpoint = $this->roundCheckpoints->load($event->id, $checkpointMetadata);
            $roundHistory = $state['round_history'] ?? [];
            if ($checkpoint !== null && (($checkpoint['completed_round'] ?? null) !== $event->currentRound
                || count($roundHistory) !== $event->currentRound)) {
                throw new \LogicException('Le point de reprise ne correspond pas à l’historique du combat.');
            }

            // Le compteur de dégâts est propre au joueur, même s'il dirige plusieurs flottes.
            $scoreOwnerByFleet = [];
            foreach ($participants as $participant) {
                $scoreOwnerByFleet[$participant->fleet->id] = (string) $participant->playerUniverse->id;
            }
            $scoredParticipants = $combatParticipants;
            foreach ($scoredParticipants as &$participantProfile) {
                if (isset($scoreOwnerByFleet[$participantProfile['id']])) {
                    $participantProfile['score_owner'] = $scoreOwnerByFleet[$participantProfile['id']];
                }
            }
            unset($participantProfile);

            $result = $this->simulator->advance(
                $scoredParticipants,
                $defenseSnapshots,
                $modifiers,
                $maxRounds,
                $event->seed,
                $targetRound,
                (float) ($rules['shield_recharge_percent_per_round'] ?? 5),
                (bool) ($rules['restore_survivor_shields_after_combat'] ?? true),
                $occupationContext !== null,
                $checkpoint
            );
            // Les combats commencés avant ce format rejouent une seule fois depuis leur graine.
            // Sinon seuls les nouveaux rounds sont produits. Les deux données avancent dans la même transaction.
            $roundHistory = $checkpoint === null ? $result['rounds'] : [...$roundHistory, ...$result['rounds']];
            $event->combatSnapshot['round_history'] = $roundHistory;
            if (isset($result['checkpoint'])) {
                $event->combatSnapshot['round_checkpoint'] = $this->roundCheckpoints->save($event->id, $result['checkpoint']);
            } elseif (isset($checkpointMetadata['payload_parts'])) {
                // Le rapport final n’a plus besoin de l’état individuel des unités.
                $this->roundCheckpoints->delete($event->id);
            }

            $damageByMembership = [];
            $membershipByFleet = [];
            $memberships = [];
            foreach ($participants as $participant) {
                $membershipByFleet[$participant->fleet->id] = $participant->playerUniverse;
                $memberships[$participant->playerUniverse->id] = $participant->playerUniverse;
            }
            foreach ($result['rounds'] as $round) {
                if ($round['number'] <= $event->currentRound) {
                    continue;
                }
                // Le moteur compact additionne dans l'ordre des tirs, même si deux flottes appartiennent au même joueur.
                if (isset($round['damage_by_score_owner'])) {
                    foreach ($round['damage_by_score_owner'] as $membershipId => $damage) {
                        $this->accumulateDamage($damageByMembership, $memberships, $round['number'], (int) $membershipId, (float) $damage);
                    }
                    continue;
                }

                // Le format historique détaille et attribue chaque tir.
                if (isset($round['damage_by_owner'])) {
                    foreach ($round['damage_by_owner'] as $owner => $damage) {
                        $this->accumulateDamage($damageByMembership, $membershipByFleet, $round['number'], (int) $owner, (float) $damage);
                    }
                    continue;
                }

                foreach ($round['shots'] ?? [] as $shot) {
                    $fleetId = (int) explode(':', (string) $shot['attacker'], 2)[0];
                    $this->accumulateDamage($damageByMembership, $membershipByFleet, $round['number'], $fleetId, (float) $shot['damage']);
                }
            }
            foreach ($damageByMembership as $roundNumber => $scores) {
                foreach ($scores as $score) {
                    $this->boostEvents->recordCombatDamage($score['membership'], $event->id, (int) $roundNumber, $score['damage']);
                }
            }

            if ($result['outcome'] === 'ongoing') {
                $event->currentRound = $result['rounds_played'];
                $event->dispatchToken = Uuid::v4()->toRfc4122();
                $outbox = new OutboxMessage();
                $outbox->kind = 'combat';
                $outbox->targetId = $event->id;
                $outbox->token = $event->dispatchToken;
                $outbox->dueAt = $event->startedAt->modify('+' . ($event->currentRound + 1) * 60 . ' seconds');
                $this->manager->save($outbox);
                return [];
            }
            $event->currentRound = $result['rounds_played'];

            // Les unités civiles de la garnison produisent jusqu'à la perte effective, à la clôture.
            $this->resources->materialize($event->planet, $this->clock->now());
            $defenseRebuilt = $this->persistLosses($participants, $defenseSnapshots, $result['losses'], $event->planet);
            $recoveryProtection = $result['outcome'] === 'attacker_wins' && $event->planet->owner !== null
                ? $this->applyRecoveryProtection($snapshot, $result['losses'], $event->planet->owner)
                : [];
            // Un renfort arrivé après le dernier round ou sans vaisseau engagé ne participe pas à la victoire.
            if ($occupationContext === null && $result['outcome'] === 'defender_wins' && $event->planet->owner?->isPlayerControlled()) {
                $allies = [];
                foreach ($snapshot as $entry) {
                    $member = $memberships[$entry['player_universe_id'] ?? 0] ?? null;
                    if ($member?->isPlayerControlled() && $member->id !== $event->planet->owner->id && $entry['role'] === 'defender'
                        && $entry['arrival_round'] <= $event->currentRound && $entry['units'] !== []) {
                        $allies[$member->player->id] = $member;
                    }
                }
                // Prendre les verrous des comptes dans le même ordre dans tous les univers.
                ksort($allies, SORT_NUMERIC);
                foreach ($allies as $ally) {
                    $this->achievements->record($ally, 'defense', distinct: $event->id);
                }
            }
            $loot = $this->collectLoot($participants, $result['outcome'], $event, $technologyLevels);
            $capture = $occupationContext!==null?$this->resolveOccupationBattle($participants,$result,$event):$this->capturePlanet($participants, $result['outcome'], $event, $result['losses'], $result['winner_camp'] ?? null);
            $winningAttackerCamps = [];
            $occupationRewardCamp=$occupationContext!==null?($result['winner_camp']??null):null;
            $participantCamps=[];
            foreach($snapshot as $entry) if(isset($entry['fleet_id'])) $participantCamps[$entry['fleet_id']]=$entry['camp'];
            foreach ($result['survivors'] as $survivor) {
                if($occupationContext!==null && !isset($occupationContext['final_origin']) && $occupationRewardCamp===null && $result['outcome']==='defender_wins'
                    && $survivor['camp']==='occupant-'.$occupationContext['occupant_id']) $occupationRewardCamp=$survivor['camp'];
                if ($survivor['role'] === 'attacker') {
                    $winningAttackerCamps[$survivor['camp']] = true;
                }
            }
            foreach ($participants as $participant) {
                if($occupationContext!==null && ($occupationRewardCamp===null || ($participantCamps[$participant->fleet->id]??null)!==$occupationRewardCamp)) continue;
                if ($participant->playerUniverse->nativeNpcOrigin !== null) continue;
                if ($participant->role === 'attacker' && $participant->fleet->mission === 'attack' && $result['outcome'] === 'attacker_wins') {
                    $camp = $campByMembership[$participant->playerUniverse->id] ?? null;
                    if ($camp !== null && isset($winningAttackerCamps[$camp])) {
                        $this->boostGrants->awardRiskMission($participant->playerUniverse, $participant->fleet);
                    }
                } elseif ($participant->role === 'defender' && $participant->fleet->mission === 'defend' && $result['outcome'] === 'defender_wins') {
                    $this->boostGrants->awardRiskMission($participant->playerUniverse, $participant->fleet);
                } elseif (
                    $participant->role === 'attacker'
                    && $participant->fleet->mission === 'conquer'
                    && ($capture['status'] ?? null) === 'captured'
                    && (int) ($capture['fleet_id'] ?? 0) === $participant->fleet->id
                ) {
                    $this->boostGrants->awardRiskMission($participant->playerUniverse, $participant->fleet);
                }
            }
            $defendingMembers = $event->planet->owner === null ? [] : [$event->planet->owner->id => true];
            foreach ($participants as $participant) {
                if ($participant->role === 'defender') {
                    $defendingMembers[$participant->playerUniverse->id] = true;
                }
            }
            foreach ($participants as $participant) {
                if($participant->fleet->status!=='occupying') {
                    if(in_array($participant->fleet->id,$occupationContext['fleet_ids']??[],true)) $this->releaseOccupationFuel($participant->fleet);
                    elseif($participant->fleet->mission==='conquer' && ($this->occupations->isEnabled($participant->playerUniverse->universe) || $participant->fleet->orbitDurationSeconds===OccupationPolicy::DURATION_SECONDS)) {
                        $participant->fleet->releaseOrbitFuel();
                    } else {
                        $this->settleOrbitAfterCombat($event, $participant->fleet);
                    }
                    $this->sendFleetHome($participant);
                }
                if ($participant->playerUniverse->nativeNpcOrigin !== null) continue;
                $this->notifications->enqueue(
                    $participant->playerUniverse,
                    (isset($occupationContext['final_origin']) ? 'Combat final sur ' : 'Combat terminé sur ') . $event->planet->name . ' : ' . $this->outcomeLabel($result['outcome']) . '.',
                    journalKind: 'combat',
                    reportCategory: $participant->role === 'attacker' && !isset($defendingMembers[$participant->playerUniverse->id]) ? 'attack' : null,
                );
            }

            $log = new CombatLog();
            $log->combatEvent = $event;
            $log->outcome = $result['outcome'];
            $log->rounds = $roundHistory;
            $log->snapshot = [
                'participants' => $snapshot,
                'defenses' => $defenseSnapshots,
                'modifiers' => $modifiers,
                'max_rounds' => (int) ($rules['max_combat_rounds'] ?? 10),
                'seed' => $event->seed,
                'survivors' => $result['survivors'],
                'losses' => $result['losses'],
                'defense_rebuilt' => $defenseRebuilt,
                'recovery_protection' => $recoveryProtection,
                'loot' => $loot,
                'capture' => $capture,
            ];
            if($occupationContext!==null) $log->snapshot['occupation_result']=[
                'final'=>isset($occupationContext['final_origin']), 'winner_camp'=>$result['winner_camp']??null,
                'holding_camp'=>($result['winner_camp']??null)===null?$occupationRewardCamp:null,'outcome'=>$result['outcome'],
            ];
            $log->resolvedAt = $this->clock->now();
            $this->manager->save($log);
            $this->reportNotices->combatCreated($log, $participants);
            $event->status = 'resolved';
            $this->manager->flush();
            $this->resources->refreshProduction($event->planet);
            // Les pertes et les retours sont visibles avant la dernière vérification, dans la même transaction.
            if (isset($occupationContext['final_origin']) && ($capture['status'] ?? '') === 'occupying') {
                $claim = $this->repo->find(PlanetOccupation::class, $occupationContext['id']);
                if ($claim->finalCombatId === $event->id && $claim->originCombat->id === $occupationContext['final_origin']) {
                    ($this->captureService)()->captureIfEnabled($claim->id, $claim->dispatchToken);
                }
            }
            $this->reconstruction->afterCombatLocked($event->planet);
            return [];
        });
    }


    private function accumulateDamage(array &$byMembership, array $memberships, int $round, int $fleetId, float $damage): void
    {
        $membership = $memberships[$fleetId] ?? null;
        if ($membership === null || $membership->nativeNpcOrigin !== null) {
            return;
        }
        $byMembership[$round][$membership->id] ??= ['membership' => $membership, 'damage' => 0.0];
        $byMembership[$round][$membership->id]['damage'] += $damage;
    }



    /** Répartit le butin de façon déterministe dans les soutes encore libres des attaquants survivants. */
    private function collectLoot(array $participants, string $outcome, CombatEvent $event, array $technologyLevels): array
    {
        $rules = $this->catalog->rules();
        $ratio = max(0.0, min(1.0, (float) ($rules['combat_loot_ratio'] ?? 1.0)));
        $protectedRatio = $this->timedBoosts->protectedRatio(
            $event->planet->owner, (float) ($rules['combat_loot_protected_storage_ratio'] ?? 0.1), $event->startedAt,
        );
        $result = [
            'ratio' => $ratio,
            'protected_storage_ratio' => $protectedRatio,
            // Le propriétaire débité doit rester identifiable même si la planète change de mains ensuite.
            'source_player_universe_id' => $event->planet->owner?->id,
            'fleets' => [],
            'total' => [],
        ];
        if ($outcome !== 'attacker_wins' || ($event->planet->owner === null && !$event->planet->npcPlanet)) {
            return $result;
        }

        $fleets = [];
        foreach ($participants as $participant) {
            if ($participant->role !== 'attacker') {
                continue;
            }
            if ($participant->fleet->mission === 'conquer') continue;
            $membership = $participant->playerUniverse;
            $levels = $technologyLevels[$membership->id] ??= $membership->nativeNpcOrigin !== null
                ? ($participant->fleet->navigation['npc_research'] ?? [])
                : $this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $membership]);
            $space = $this->remainingLootSpace($participant->fleet, $levels);
            if ($space > 0) {
                $fleets[(int) $participant->fleet->id] = ['fleet' => $participant->fleet, 'space' => $space];
            }
        }
        if ($fleets === []) {
            return $result;
        }

        ksort($fleets, SORT_NUMERIC);
        $rows = $this->resources->materialize($event->planet, $this->clock->now());
        $storage = $this->resources->snapshot($event->planet);
        // Débiter le solde matérialisé sous verrou, même si la lecture suivante franchit une seconde.
        $stocks = [];
        foreach ($rows as $slug => $resource) {
            $stocks[$slug] = ['stock' => $resource->currentStock, 'capacity' => $storage[$slug]['capacity']];
        }
        $available = CombatLoot::cargo($stocks, array_sum(array_column($fleets, 'space')), $ratio, $protectedRatio);

        foreach ($available as $slug => $amount) {
            if ($amount < 1) {
                continue;
            }
            $fractionsByFleet = [];
            $remainingSpace = array_sum(array_column($fleets, 'space'));
            if ($remainingSpace < 1) {
                break;
            }
            $assigned = 0;
            foreach ($fleets as $fleetId => $entry) {
                $share = $amount * $entry['space'] / $remainingSpace;
                $share = min($entry['space'], (int) floor($share));
                if ($share > 0) {
                    $fleets[$fleetId]['space'] -= $share;
                    $entry['fleet']->cargo[$slug] = ($entry['fleet']->cargo[$slug] ?? 0) + $share;
                    $result['fleets'][$fleetId][$slug] = ($result['fleets'][$fleetId][$slug] ?? 0) + $share;
                    $assigned += $share;
                }
                $fractionsByFleet[$fleetId] = $share < $entry['space'] ? ($amount * $entry['space'] / $remainingSpace - floor($amount * $entry['space'] / $remainingSpace)) : -1;
            }
            $remainder = $amount - $assigned;
            uksort($fractionsByFleet, static fn (int $a, int $b): int => ($fractionsByFleet[$b] <=> $fractionsByFleet[$a]) ?: ($a <=> $b));
            while ($remainder > 0) {
                $progress = false;
                foreach ($fractionsByFleet as $fleetId => $_fraction) {
                    if ($remainder < 1) {
                        break;
                    }
                    if ($fleets[$fleetId]['space'] < 1) {
                        continue;
                    }
                    --$fleets[$fleetId]['space'];
                    $fleets[$fleetId]['fleet']->cargo[$slug] = ($fleets[$fleetId]['fleet']->cargo[$slug] ?? 0) + 1;
                    $result['fleets'][$fleetId][$slug] = ($result['fleets'][$fleetId][$slug] ?? 0) + 1;
                    --$remainder;
                    $progress = true;
                }
                if (!$progress) {
                    break;
                }
            }
            $taken = $amount - $remainder;
            if ($taken > 0) {
                $rows[$slug]->currentStock = max(0, $rows[$slug]->currentStock - $taken);
                $result['total'][$slug] = $taken;
            }
        }

        return $result;
    }

    private function remainingLootSpace(Fleet $fleet, array $levels): int
    {
        $composition = [];
        foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet], ['id' => 'ASC']) as $ship) {
            if ($ship->quantity > 0) {
                $composition[$ship->slug][$ship->tier] = $ship->quantity;
            }
        }

        $cargoCapacity = 0.0;
        $tankCapacity = 0.0;
        foreach ($this->unitFactory->ships($fleet->playerUniverse->universe, $composition, $levels) as $ship) {
            $cargoCapacity += ($ship['cargo_capacity'] ?? 0) * $ship['quantity'];
            $tankCapacity += \App\Service\Fleet\FleetFuel::tankCapacityAtDeparture($fleet, $ship) * $ship['quantity'];
        }

        // L’hydrogène de mission partage le manifeste avec le fret, mais utilise d’abord les réservoirs.
        // La différence borne le calcul au carburant effectivement embarqué, reliquat d’orbite inclus.
        $freight = $fleet->freight();
        $occupied = array_sum(array_map(static fn ($amount): float => max(0.0, (float) $amount), $freight));
        $onboardFuel = max(0.0, (float) ($fleet->cargo['hydrogen'] ?? 0) - (float) ($freight['hydrogen'] ?? 0));

        return max(0, (int) floor($cargoCapacity - $occupied - max(0.0, $onboardFuel - $tankCapacity)));
    }

    /** Seule une flotte survivante du camp victorieux applique son ordre de départ. */
    private function capturePlanet(array $participants, string $outcome, CombatEvent $event, array &$losses, ?string $winnerCamp): ?array
    {
        $candidates = array_values(array_filter($participants, static fn (CombatParticipant $participant): bool =>
            $participant->role === 'attacker' && $participant->fleet->mission === 'conquer'
        ));
        if ($candidates === []) return null;
        if ($outcome !== 'attacker_wins') return ['status' => 'failed', 'reason' => 'attack_lost'];

        usort($candidates, static fn (CombatParticipant $a, CombatParticipant $b): int =>
            ($a->arrivalAt <=> $b->arrivalAt) ?: ($a->fleet->id <=> $b->fleet->id)
        );
        $reason = 'colony_ship_destroyed';
        foreach ($candidates as $participant) {
            $fleet = $participant->fleet;
            if (!$fleet->matchesConquestTarget($event->planet) || !$this->occupations->canOccupy($participant->playerUniverse)) {
                $reason = 'target_claimed';
                continue;
            }
            if ($winnerCamp !== null && !array_filter($event->combatSnapshot['participants'], static fn (array $row): bool =>
                ($row['fleet_id'] ?? null) === $fleet->id && $row['camp'] === $winnerCamp)) continue;
            $survivors = $this->repo->all(FleetShip::class, ['fleet' => $fleet]);
            if (!array_filter($survivors, static fn (FleetShip $ship): bool => $ship->quantity > 0)) continue;
            $colonyShips = array_filter($survivors, static fn (FleetShip $ship): bool => $ship->slug === 'colony_ship');
            $colonyShip=null;foreach($colonyShips as $candidate)if($candidate->quantity>0){$colonyShip=$candidate;break;}
            if (!$fleet->destroysNpcWorld() && !$colonyShip) continue;
            if(!$this->occupations->isEnabled($fleet->playerUniverse->universe) && $fleet->orbitDurationSeconds===OccupationPolicy::DURATION_SECONDS) { $reason='occupation_disabled';continue; }
            if($this->occupations->isEnabled($fleet->playerUniverse->universe)) {
                $occupation=$this->occupations->beginAfterVictoryLocked($event,$fleet);
                if($occupation!==null) {
                    $this->notifications->enqueue($participant->playerUniverse,'Occupation JcE commencée sur '.$event->planet->name.'. Votre flotte doit garder le contrôle pendant 24 heures avant de pouvoir '.($occupation->destructive ? 'détruire le monde PNJ.' : 'coloniser la planète.'),journalKind:'combat');
                    return ['status'=>'occupying','reason'=>null,'fleet_id'=>$fleet->id,'captor_player_universe_id'=>$participant->playerUniverse->id,
                        'occupation_id'=>$occupation->id,'order'=>$occupation->destructive ? 'destroy' : 'colonize','capture_at'=>$occupation->captureAt->format(DATE_ATOM)];
                }
                $reason=$this->occupations->activeFor($event->planet)!==null?'target_claimed':'planet_limit';continue;
            }
            if ($fleet->destroysNpcWorld()) {
                $this->worldDestruction->destroyLocked($event->planet, $fleet);
                $this->notifications->enqueue($participant->playerUniverse, 'Monde PNJ détruit. La position '.$event->planet->coordinates().' est à nouveau colonisable.', journalKind: 'combat');
                return ['status' => 'destroyed', 'fleet_id' => $fleet->id, 'captor_player_universe_id' => $participant->playerUniverse->id];
            }
            if (count($this->repo->planets($participant->playerUniverse->universe, $participant->playerUniverse)) >= $this->planetLimit($participant->playerUniverse)) {
                $reason = 'planet_limit'; continue;
            }

            if ($event->planet->owner !== null) {
                $this->queues->cancelForCaptureLocked($event->planet, $event->planet->owner);
                $this->resources->materialize($event->planet, $this->clock->now());
            }
            --$colonyShip->quantity;
            $lossKey = $fleet->id . ':colony_ship';
            $losses[$lossKey] = ($losses[$lossKey] ?? 0) + 1;
            $event->planet->name = $this->planetNames->generate($participant->playerUniverse);
            $event->planet->acquireBy($participant->playerUniverse,$this->clock->now());
            foreach ($this->repo->all(PlanetNpcShip::class, ['planet' => $event->planet]) as $npcShip) $this->manager->remove($npcShip);
            foreach ($this->repo->all(PlanetDefense::class, ['planet' => $event->planet]) as $defense) $this->manager->remove($defense);
            if ($this->repo->all(\App\Entity\PlanetResource::class, ['planet' => $event->planet]) === []) $this->resources->initialize($event->planet, true);
            $this->notifications->enqueue($participant->playerUniverse, 'Planète PNJ conquise : ' . $event->planet->name . '. Ses bâtiments et ressources sont conservés.',journalKind:'combat');

            return ['status' => 'captured', 'reason' => null, 'fleet_id' => $fleet->id, 'captor_player_universe_id' => $participant->playerUniverse->id];
        }

        foreach ($candidates as $participant) {
            $message = match ($reason) {
                'occupation_disabled' => 'Combat gagné, mais les nouvelles occupations sont suspendues. Votre flotte rentre.',
                'planet_limit' => 'Combat gagné, mais la limite de colonies empêche la conquête.',
                'target_claimed' => 'Combat gagné, mais la planète a déjà été revendiquée.',
                default => 'Combat gagné, mais aucun vaisseau colonie n’a survécu pour prendre la planète.',
            };
            $this->notifications->enqueue($participant->playerUniverse, $message,journalKind:'combat');
        }
        return ['status' => 'failed', 'reason' => $reason];
    }

    private function planetLimit(PlayerUniverse $membership): int
    {
        $config=$this->catalog->forUniverse($membership->universe);$definition=$config['catalog']['technologies']['colonial_expansion']??null;$effect=$definition['effect']??null;
        if(!is_array($effect)||($effect['type']??null)!=='planet_limit')return (int)$config['limits']['max_planets'];
        $ranks=$this->repo->levelsByTier(PlayerTechnology::class,['playerUniverse'=>$membership])['colonial_expansion']??[];
        return max(1,min((int)$config['limits']['max_planets'],\App\Service\Catalog\GameCatalog::colonyLimit($ranks,$effect,(int)$config['limits']['max_planets'])));
    }

    private function arrivalRound(CombatEvent $event, \DateTimeImmutable $arrivalAt): int
    {
        $maxRounds = max(1, (int) ($this->catalog->rules()['max_combat_rounds'] ?? 10));
        $elapsed = max(0, $arrivalAt->getTimestamp() - $event->startedAt->getTimestamp());

        return max(1, min($maxRounds, (int) ceil($elapsed / 60)));
    }

    private function attackerCamps(array $participants): array
    {
        $memberships = [];
        foreach ($participants as $participant) {
            $memberships[$participant->playerUniverse->id] = $participant->playerUniverse;
        }
        $ids = array_keys($memberships);
        $parent = [];
        foreach ($ids as $id) {
            $parent[$id] = $id;
        }
        $find = static function (int $id) use (&$parent, &$find): int {
            if ($parent[$id] !== $id) {
                $parent[$id] = $find($parent[$id]);
            }

            return $parent[$id];
        };
        for ($i = 0; $i < count($ids); ++$i) {
            for ($j = $i + 1; $j < count($ids); ++$j) {
                if ($this->relations->allied($memberships[$ids[$i]], $memberships[$ids[$j]])) {
                    $rootA = $find($ids[$i]);
                    $rootB = $find($ids[$j]);
                    $parent[$rootB] = $rootA;
                }
            }
        }
        $camps = [];
        foreach ($ids as $id) {
            $camps[$id] = 'attacker-' . $find($id);
        }

        return $camps;
    }

    private function persistLosses(array $participants, array $defenseSnapshots, array $losses, Planet $planet): array
    {
        foreach ($participants as $participant) {
            foreach ($this->repo->all(FleetShip::class, ['fleet' => $participant->fleet]) as $ship) {
                $lost = $losses[$participant->fleet->id . ':' . $ship->slug . ($ship->tier==='basic'?'':':'.$ship->tier)] ?? 0;
                $ship->quantity = max(0, $ship->quantity - $lost);
            }
        }
        foreach ($this->repo->all(PlanetNpcShip::class, ['planet' => $planet]) as $npcShip) {
            $lost = $losses['npc:' . $planet->id . ':' . $npcShip->slug . ($npcShip->tier === 'basic' ? '' : ':'.$npcShip->tier)] ?? 0;
            $npcShip->quantity = max(0, $npcShip->quantity - $lost);
        }
        $rebuilt = [];
        $automated_defense_repair = $planet->owner ? ($this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $planet->owner])['automated_defense_repair'] ?? []) : [];
        $rebuildPercent = $this->technologyEffects->defenseRebuildPercent($automated_defense_repair);
        foreach ($defenseSnapshots as $snapshot) {
            $id = (int) $snapshot['id'];
            $defense = $this->repo->find(PlanetDefense::class, $id);
            if (!$defense) continue;
            $lost = (int) ($losses['planet:' . $id . ':' . $defense->slug . ($defense->tier === 'basic' ? '' : ':' . $defense->tier)] ?? 0);
            $restored = (int) floor($lost * $rebuildPercent / 100);
            $defense->quantity = max(0, $defense->quantity - $lost) + $restored;
            if ($restored > 0) $rebuilt[$defense->slug . ':' . $defense->tier] = ($rebuilt[$defense->slug . ':' . $defense->tier] ?? 0) + $restored;
        }
        ksort($rebuilt);
        return $rebuilt;
    }

    private function applyRecoveryProtection(array $snapshot, array $losses, PlayerUniverse $defender): array
    {
        if (!$defender->isPlayerControlled() || $this->playerProtection->suspendedForInactivity($defender)) return [];
        $engaged = 0;
        $lost = 0;
        foreach ($snapshot as $entry) {
            $fleetId = $entry['fleet_id'] ?? null;
            if ($entry['role'] !== 'defender' || $entry['player_universe_id'] !== $defender->id || $fleetId === null) continue;
            foreach ($entry['units'] ?? [] as $unit) {
                $slug = (string) ($unit['slug'] ?? '');
                $tier = (string) ($unit['tier'] ?? 'basic');
                $definition = $this->catalog->getTierForUniverse($defender->universe, 'ships', $slug, $tier);
                if ((float) ($definition['base_attack'] ?? 0) <= 0) continue;
                $engaged += (int) ($unit['quantity'] ?? 0);
                $lossKey = $fleetId.':'.$slug.($tier === 'basic' ? '' : ':'.$tier);
                $lost += (int) ($losses[$lossKey] ?? 0);
            }
        }
        $rules = $this->catalog->rules()['recovery_protection'] ?? [];
        $threshold = max(0.0, min(1.0, (float) ($rules['military_loss_ratio'] ?? 0.7)));
        $duration = max(0, (int) ($rules['duration_seconds'] ?? 86400));
        $cooldown = max(0, (int) ($rules['cooldown_seconds'] ?? 604800));
        $now = $this->clock->now();
        if ($engaged < 1 || $lost / $engaged < $threshold) return [];
        if ($defender->lastRecoveryProtectionAt !== null && $defender->lastRecoveryProtectionAt->modify('+' . $cooldown . ' seconds') > $now) return [];
        $defender->lastRecoveryProtectionAt = $now;
        $defender->recoveryProtectedUntil = $now->modify('+' . $duration . ' seconds');
        $this->notifications->enqueue($defender, 'Protection après pertes activée pour 24 heures. Attaquer un joueur y met fin.', journalKind: 'combat');
        return [$defender->id];
    }


    private function sendFleetHome(CombatParticipant $participant): void
    {
        $fleet = $participant->fleet;
        if ($fleet->mission === GuildCommandSortieDeparture::MISSION) {
            $this->sortieReturn->deferAfterCombat($fleet, $this->clock->now());

            return;
        }
        if ($participant->role === 'defender' && $fleet->homePlanet->id === $participant->combatEvent->planet->id) {
            $capturedByAnotherCommander = $fleet->homePlanet->owner?->id !== $participant->playerUniverse->id;
            $fleet->status = $capturedByAnotherCommander ? 'completed' : 'idle';
            $fleet->mission = 'idle';
            $fleet->destination = null;
            $fleet->destinationSystem = null;
            $fleet->departureAt = null;
            $fleet->arrivalAt = null;
            $survivors=array_sum(array_map(static fn($ship)=>$ship->quantity,$this->repo->all(FleetShip::class,['fleet'=>$fleet])));
            $fleet->discardDockedFuel();
            if($capturedByAnotherCommander || $survivors===0) $fleet->cargo=[];
            $fleet->dispatchToken = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();

            return;
        }
        $survivors = 0;
        foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet]) as $ship) {
            $survivors += $ship->quantity;
        }
        if ($survivors === 0) {
            $fleet->status = 'completed';
            $fleet->arrivalAt = null;
            $fleet->cargo = [];
            $fleet->reservedFuel = 0;
            $fleet->dispatchToken = Uuid::v4()->toRfc4122();

            return;
        }

        $intergalactic = IntergalacticNavigation::usesV2($fleet->navigation);
        if ($intergalactic) {
            $this->navigation->prepareNormalReturn($fleet);
        }
        $fleet->status = 'returning';
        $fleet->departureAt = $this->clock->now();
        $fleet->arrivalAt = $this->clock->now()->modify('+' . max(1, $fleet->travelSeconds) . ' seconds');
        if ($intergalactic) {
            $this->navigation->beginLeg($fleet, $fleet->departureAt);
        }
        $fleet->dispatchToken = Uuid::v4()->toRfc4122();
        $outbox = new OutboxMessage();
        $outbox->kind = 'fleet';
        $outbox->targetId = $fleet->id;
        $outbox->token = $fleet->dispatchToken;
        $outbox->dueAt = $fleet->arrivalAt;
        $this->manager->save($outbox);
    }

    private function occupationHasHostiles(Planet $planet,PlayerUniverse $holder): bool
    {
        if($this->repo->hasPlanetHostileUnits($planet)) return true;
        foreach($this->repo->fleetsPresentForOccupation($planet) as $fleet) {
            if($fleet->playerUniverse->id!==$holder->id && !$this->relations->allied($holder,$fleet->playerUniverse)) return true;
        }
        return false;
    }
    private function occupationCamp(PlayerUniverse $member,array $context,string $fallback): string
    {
        $holder=$this->repo->find(PlayerUniverse::class,$context['occupant_id']);
        if($member->id===$holder->id || $this->relations->allied($holder,$member)) return 'occupant-'.$holder->id;
        return $member->isForgotten()?'npc-owner-'.$member->id:$fallback;
    }
    private function occupationNpcCamp(CombatEvent $event,?array $context): string
    {
        return $context===null?'defenders':($event->planet->owner!==null?'npc-owner-'.$event->planet->owner->id:'npc:'.$event->planet->id);
    }
    private function registerOccupationForces(CombatEvent $event): void
    {
        $ids=$event->combatSnapshot['occupation']['fleet_ids']??[];
        foreach($this->repo->fleetsPresentForOccupation($event->planet) as $fleet) {
            if($this->repo->one(CombatParticipant::class,['combatEvent'=>$event,'fleet'=>$fleet])!==null) continue;
            $participant=new CombatParticipant();$participant->combatEvent=$event;$participant->fleet=$fleet;$participant->playerUniverse=$fleet->playerUniverse;
            $participant->role='defender';$participant->arrivalAt=$this->clock->now();$participant->arrivalRound=max(1,$event->currentRound+1);
            $this->manager->save($participant);
            if($fleet->status==='occupying') $ids[]=$fleet->id;
            else { $fleet->status='defending';$fleet->arrivalAt=null;$fleet->dispatchToken=Uuid::v4()->toRfc4122(); }
        }
        $event->combatSnapshot['occupation']['fleet_ids']=array_values(array_unique($ids));
    }
    private function resolveOccupationBattle(array $participants,array $result,CombatEvent $event): array
    {
        $context=$event->combatSnapshot['occupation'];$occupation=$this->repo->find(\App\Entity\PlanetOccupation::class,$context['id']);
        $this->manager->lockCurrent($occupation);
        $final = isset($context['final_origin']);
        if ($final && (!$occupation->isActive() || $occupation->finalCombatId !== $event->id
            || $occupation->originCombat->id !== $context['final_origin'] || $occupation->occupant->id !== $context['occupant_id'])) {
            return ['status' => 'failed', 'reason' => 'occupation_lost', 'occupation_id' => $context['id']];
        }
        $holder=$occupation->occupant;$winner=$result['winner_camp']??null;$heldColonies=0;$heldShips=0;
        foreach($this->repo->all(Fleet::class,['destination'=>$event->planet,'playerUniverse'=>$holder,'status'=>'occupying']) as $fleet) {
            foreach($this->repo->all(FleetShip::class,['fleet'=>$fleet]) as $ship) { $heldShips+=$ship->quantity;if($ship->slug==='colony_ship') $heldColonies+=$ship->quantity; }
        }
        $retained=($winner===null || $winner==='occupant-'.$holder->id) && $heldShips>0 && ($occupation->destructive || $heldColonies>0) && $this->occupations->canOccupy($holder);
        if ($final) {
            $retained = $retained && $winner === 'occupant-'.$holder->id;
        }
        if($retained) {
            if (!$final) {
                $this->occupations->retainAfterBattleLocked($occupation,$event);
            }
        } else {
            $new=null;
            if($this->occupations->isEnabled($holder->universe) && $winner!==null && $result['outcome']==='attacker_wins') foreach($participants as $participant) {
                if($participant->role!=='attacker' || $participant->fleet->mission!=='conquer') continue;
                $entry=array_filter($event->combatSnapshot['participants'],static fn(array $row): bool=>($row['fleet_id']??null)===$participant->fleet->id && $row['camp']===$winner);
                if($entry===[]) continue;
                $new=$this->occupations->beginAfterVictoryLocked($event,$participant->fleet);
                if($new!==null) break;
            }
            if ($new === null) {
                $reason = match (true) {
                    !$occupation->destructive && $heldColonies < 1 => 'colony_ship_destroyed',
                    !$final => 'abandoned',
                    $winner === null => 'final_draw',
                    default => 'final_defeat',
                };
                $this->occupations->failAfterBattleLocked($occupation, $reason);
            }
        }
        foreach($participants as $participant) {
            if(!in_array($participant->fleet->id,$context['fleet_ids'],true)) continue;
            $quantity=array_sum(array_map(static fn(FleetShip $ship): int=>$ship->quantity,$this->repo->all(FleetShip::class,['fleet'=>$participant->fleet])));
            if(!$retained || $quantity<1) $participant->fleet->status='defending';
        }
        if(!$occupation->isActive()) return ['status'=>'failed','reason'=>$occupation->endReason,'occupation_id'=>$occupation->id];
        return ['status'=>'occupying','reason'=>null,'fleet_id'=>$occupation->fleet->id,'captor_player_universe_id'=>$occupation->occupant->id,
            'occupation_id'=>$occupation->id,'order'=>$occupation->destructive ? 'destroy' : 'colonize','capture_at'=>$occupation->captureAt->format(DATE_ATOM)];
    }
    private function releaseOccupationFuel(Fleet $fleet): void
    {
        $duration=max(1,$fleet->orbitDurationSeconds);
        $elapsed=$fleet->departureAt===null?0:max(0,$this->clock->now()->getTimestamp()-$fleet->departureAt->getTimestamp());
        $spent=$fleet->orbitFuel*min(1,$elapsed/$duration);
        $this->fuelExpenses->burnLocked($fleet, $spent, 'occupation_release');
        $fleet->reservedFuel = max(0.0, $fleet->reservedFuel - $spent);
        $fleet->orbitFuel -= $spent;
        $fleet->releaseOrbitFuel();
    }
    /** Conserver le coût de l’orbite au contact avant que la défense efface son échéance. */
    private function rememberOrbitAtContact(CombatEvent $event, Fleet $fleet): void
    {
        if ($fleet->mission !== 'orbit' || $fleet->orbitDurationSeconds < 1 || $fleet->orbitFuel <= 0
            || isset($event->combatSnapshot['occupation'])) {
            return;
        }

        if (in_array($fleet->status, ['traveling', 'orbit_pending'], true)) {
            // Le vol ou la demande a abouti directement au combat, sans démarrer l’orbite.
            $event->combatSnapshot[self::ORBIT_SPENT_AT_CONTACT][$fleet->id] = 0.0;
            return;
        }
        if ($fleet->status !== 'orbiting' || $fleet->departureAt === null || $fleet->arrivalAt === null) {
            return;
        }

        $start = $fleet->departureAt->getTimestamp();
        $end = $fleet->arrivalAt->getTimestamp();
        $scheduled = $end - $start;
        $active = $fleet->navigation['active'] ?? null;
        $documented = is_array($active) && ($active['status'] ?? null) === 'orbiting'
            && is_int($active['at'] ?? null) && $active['at'] >= $start && $active['at'] <= $end;
        // Une ancienne mission dépourvue d’attestation garde l’ancien débit si ses dates sont incohérentes.
        // Une orbite documentée peut avoir une échéance modifiée, mais son tarif par seconde est inchangé.
        if ($scheduled < 1 || (!$documented && abs($scheduled - $fleet->orbitDurationSeconds) > 1)) {
            return;
        }

        // L’ouverture nominale du combat met fin à l’orbite, même si le worker est en retard.
        $elapsed = max(0, min($end, $event->startedAt->getTimestamp()) - $start);
        $event->combatSnapshot[self::ORBIT_SPENT_AT_CONTACT][$fleet->id] = $fleet->orbitFuel * min(1.0, $elapsed / $fleet->orbitDurationSeconds);
    }

    private function settleOrbitAfterCombat(CombatEvent $event, Fleet $fleet): void
    {
        $spent = $event->combatSnapshot[self::ORBIT_SPENT_AT_CONTACT][$fleet->id] ?? null;
        if ($fleet->mission !== 'orbit' || !is_numeric($spent)) {
            // Les forfaits des autres missions et les combats déjà ouverts restent inchangés.
            $this->fuelExpenses->consumeCombatOrbitLocked($fleet);
            return;
        }

        $spent = max(0.0, min($fleet->orbitFuel, (float) $spent));
        $this->fuelExpenses->burnLocked($fleet, $spent, 'combat_orbit');
        $fleet->reservedFuel = max(0.0, $fleet->reservedFuel - $spent);
        $fleet->orbitFuel = max(0.0, $fleet->orbitFuel - $spent);
        $fleet->releaseOrbitFuel();
    }

    private function registerGarrison(CombatEvent $event, PlayerUniverse $defender): void
    {
        $waitingDefenders = [
            ...$this->repo->all(Fleet::class, ['destination' => $event->planet, 'status' => 'defending', 'mission' => 'defend'], ['id' => 'ASC']),
            ...$this->repo->all(Fleet::class, ['destination' => $event->planet, 'status' => 'orbiting', 'mission' => 'orbit'], ['id' => 'ASC']),
        ];
        foreach ($waitingDefenders as $fleet) {
            if (!$fleet->arrivalAt || $fleet->arrivalAt <= $this->clock->now()) {
                continue;
            }
            if ($this->repo->one(CombatParticipant::class, ['combatEvent' => $event, 'fleet' => $fleet])) {
                continue;
            }
            $participant = new CombatParticipant();
            $participant->combatEvent = $event;
            $participant->fleet = $fleet;
            $participant->playerUniverse = $fleet->playerUniverse;
            $participant->role = 'defender';
            $participant->arrivalAt = $this->clock->now();
            $participant->arrivalRound = $this->arrivalRound($event, $participant->arrivalAt);
            $this->rememberOrbitAtContact($event, $fleet);
            $this->manager->save($participant);
            $fleet->status = 'defending';
            $fleet->arrivalAt = null;
            $fleet->dispatchToken = Uuid::v4()->toRfc4122();
            $this->notifyReinforcement($event->planet, $fleet);
        }
        foreach ($this->repo->all(Fleet::class, ['homePlanet' => $event->planet, 'playerUniverse' => $defender, 'status' => 'idle'], ['id' => 'ASC']) as $fleet) {
            $hasShips = false;
            foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet]) as $ship) {
                if ($ship->quantity > 0) {
                    $hasShips = true;
                    break;
                }
            }
            if (!$hasShips) {
                continue;
            }
            $participant = new CombatParticipant();
            $participant->combatEvent = $event;
            $participant->fleet = $fleet;
            $participant->playerUniverse = $defender;
            $participant->role = 'defender';
            $participant->arrivalAt = $event->startedAt;
            $participant->arrivalRound = 1;
            $fleet->status = 'defending';
            $fleet->mission = 'defend';
            $this->manager->save($participant);
        }
    }

    private function notifyAttack(Planet $planet, Fleet $fleet): void
    {
        $defender = $planet->owner;
        if (!$defender) {
            return;
        }
        $recipients = [$defender->id => $defender];
        $guildMembership = $this->repo->one(GuildMember::class, ['playerUniverse' => $defender]);
        if ($guildMembership) {
            foreach ($this->repo->all(GuildMember::class, ['guild' => $guildMembership->guild]) as $member) {
                $recipients[$member->playerUniverse->id] = $member->playerUniverse;
            }
        }
        foreach ([
            ...$this->repo->all(AllianceContract::class, ['playerA' => $defender, 'status' => 'accepted']),
            ...$this->repo->all(AllianceContract::class, ['playerB' => $defender, 'status' => 'accepted']),
        ] as $contract) {
            $ally = $contract->playerA->id === $defender->id ? $contract->playerB : $contract->playerA;
            $recipients[$ally->id] = $ally;
        }
        $recipients = array_filter($recipients, fn (PlayerUniverse $recipient): bool => !$this->relations->allied($recipient, $fleet->playerUniverse));
        if ($recipients === []) {
            return;
        }

        $system = $fleet->homePlanet->solarSystem;
        $origin = $fleet->homePlanet->coordinates();
        if (IntergalacticNavigation::usesV2($fleet->navigation)) {
            // Les destinataires gardent chacun leur connaissance de l'origine,
            // sans nouvelle lecture par membre ni partage d'une découverte privée.
            $knownBy = [];
            foreach ($this->repo->all(PlayerDiscovery::class, ['playerUniverse' => array_values($recipients), 'solarSystem' => $system]) as $discovery) {
                $knownBy[$discovery->playerUniverse->id] = true;
            }
            foreach ($recipients as $recipient) {
                $this->notifications->enqueue($recipient,
                    $this->intergalacticAttackNotice($planet, $fleet, isset($knownBy[$recipient->id])), journalKind: 'combat');
            }

            return;
        }

        $discovered = (bool) $this->repo->one(PlayerDiscovery::class, ['playerUniverse' => $defender, 'solarSystem' => $system]);
        $message = $discovered
            ? 'Attaque détectée sur ' . $planet->name . ' par ' . $fleet->playerUniverse->getDisplayName() . ' depuis ' . $origin . '.'
            : 'Attaque détectée sur ' . $planet->name . '. Origine repérée : ' . $origin . ' ; identité inconnue.';
        foreach ($recipients as $recipient) {
            $this->notifications->enqueue($recipient, $message, journalKind: 'combat');
        }
    }

    private function notifyReinforcement(Planet $planet, Fleet $fleet): void
    {
        $defender = $planet->owner;
        if (!$defender) {
            return;
        }
        $discovered = (bool) $this->repo->one(PlayerDiscovery::class, [
            'playerUniverse' => $defender,
            'solarSystem' => $fleet->homePlanet->solarSystem,
        ]);
        if (IntergalacticNavigation::usesV2($fleet->navigation)) {
            $this->notifications->enqueue($defender, $this->intergalacticAttackNotice($planet, $fleet, $discovered), journalKind: 'combat');
            return;
        }

        $origin = $fleet->homePlanet->coordinates();
        $message = $discovered
            ? 'Renfort détecté par ' . $fleet->playerUniverse->getDisplayName() . ' depuis ' . $origin . '.'
            : 'Renfort détecté depuis ' . $origin . ' ; identité inconnue.';
        $this->notifications->enqueue($defender, $message, journalKind: 'combat');
    }

    private function intergalacticAttackNotice(Planet $planet, Fleet $fleet, bool $discovered): string
    {
        return $discovered
            ? 'Attaque détectée sur '.$planet->name.' par '.$fleet->playerUniverse->getDisplayName().' depuis '.$fleet->homePlanet->coordinates().'.'
            : 'Attaque détectée sur '.$planet->name.'. Origine intergalactique non découverte.';
    }

    private function outcomeLabel(string $outcome): string
    {
        return match ($outcome) {
            'attacker_wins' => 'victoire des attaquants',
            'defender_wins' => 'victoire de la défense',
            default => 'égalité',
        };
    }
}
