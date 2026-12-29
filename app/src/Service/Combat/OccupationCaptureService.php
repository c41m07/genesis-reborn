<?php
namespace App\Service\Combat;

use App\Entity\Universe;
use App\Entity\{CombatEvent,CombatLog,FleetShip,PlanetOccupation};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Colony\ResourceService;
use App\Service\Fleet\FleetService;
use App\Service\Queue\QueueService;
use App\Service\Boost\BoostGrantService;
use App\Service\Notification\NotificationService;
use App\Service\Universe\PlanetNameGenerator;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Capture sous verrou, appelée par l'échéance différée et les reprises après combat. */
final class OccupationCaptureService
{
    public function __construct(private GameManager $manager,private GameRepository $repo,private OccupationReadiness $readiness,
        private NpcWorldDestruction $worldDestruction, private OccupationPolicy $policy,private QueueService $queues,private ResourceService $resources,private FleetService $fleets,
        private BoostGrantService $boosts,private NotificationService $notifications,private PlanetNameGenerator $planetNames,private ClockInterface $clock,
        #[Autowire('%env(bool:FORGOTTEN_EMPIRES_ENABLED)%')] private bool $enabled, private CombatEventService $combats, private OccupationScheduler $scheduler) {}

    public function capture(int $id, string $token): array
    {
        $result = $this->captureIfEnabled($id, $token);
        if ($result['status'] === 'disabled') {
            throw new \DomainException('Les occupations JcE sont désactivées.');
        }
        return $result;
    }

    /** Un message déjà transmis peut arriver après la désactivation de son univers. */
    public function captureIfEnabled(int $id, string $token): array
    {
        // Précharger les identités avant le début de la transaction pour éviter un instantané
        // antérieur à l'attente des verrous, en particulier lors de deux réveils concurrents.
        $occupation = $this->repo->find(PlanetOccupation::class, $id);
        if ($occupation === null) {
            return ['status' => 'not_found'];
        }
        $planet = $occupation->planet;
        $expectedOwner = $planet->owner;
        $member = $occupation->occupant;
        return $this->manager->transaction(function () use ($token, $occupation, $member, $planet, $expectedOwner): array {
            $members = [$member->id => $member];
            if ($expectedOwner !== null) {
                $members[$expectedOwner->id] = $expectedOwner;
            }
            ksort($members, SORT_NUMERIC);
            foreach ($members as $participant) {
                $this->manager->lockCurrent($participant);
            }
            $this->manager->lockCurrent($member->universe);
            $this->manager->lockCurrent($planet);
            $this->manager->lockCurrent($occupation);
            if (!$member->universe->featureEnabled(Universe::FORGOTTEN_EMPIRES, $this->enabled)) return ['status' => 'disabled'];
            if (!$occupation->isActive()) return ['status' => 'already_finished'];
            if (!hash_equals($occupation->dispatchToken, $token) || $token === '' || $occupation->occupant !== $member
                || $occupation->planet !== $planet || $planet->owner !== $expectedOwner) return ['status' => 'stale'];
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if (!$member->universe->isAccessible($now)) return ['status' => 'universe_closed'];
            if (!$occupation->finalEnabled) return ['status' => 'legacy'];
            $this->manager->lockCurrent($occupation->fleet);
            if ($occupation->fleet->mission !== 'conquer') {
                throw new \DomainException('La mission fondatrice de l’occupation est incohérente.');
            }
            $occupation->checkedAt = $now;
            ++$occupation->checks;
            $former = $planet->owner;
            $combat = $this->repo->one(CombatEvent::class, ['planet' => $planet, 'status' => 'pending']);
            if ($combat !== null) {
                $occupation->waitReason = $occupation->finalCombatId === $combat->id ? 'final' : 'combat';
                $occupation->nextCheckAt = $combat->resolveAt;
                return ['status' => 'combat_pending'];
            }
            // Les commandes échues restent acquises à l'ancien empire avant l'évaluation des forces.
            if ($former?->isForgotten()) $this->queues->synchronize($former);
            $facts = $this->readiness->inspect($occupation);
            $decision = $facts['decision'];
            if (!$occupation->fleet->matchesConquestTarget($planet) || $occupation->fleet->playerUniverse !== $member
                || $occupation->fleet->destroysNpcWorld() !== $occupation->destructive) {
                $decision = 'target_claimed';
            }
            if (!in_array($decision, OccupationPolicy::FAILURE_REASONS, true)) {
                if ($now < $occupation->captureAt) {
                    $occupation->waitReason = 'waiting';
                    $occupation->nextCheckAt = $occupation->captureAt;
                    $this->scheduler->scheduleLocked($occupation);
                    return ['status' => 'waiting'];
                }
                if ($facts['pending_return_ids'] !== []) {
                    $last = $facts['last_return'];
                    $occupation->waitReason = $last > $now ? 'hostile_returns' : 'late_return';
                    // Un trajet peut changer sans message d'arrivée. Vérifier au plus tard dans une minute.
                    $next = $now->modify('+60 seconds');
                    $occupation->nextCheckAt = $last > $now ? min($last, $next) : $next;
                    $this->scheduler->scheduleLocked($occupation);
                    return ['status' => 'hostile_returns'];
                }
                if ($facts['hostile_forces'] && $former?->isForgotten()) {
                    if ($occupation->finalCombatId === null) {
                        $this->combats->openFinalLocked($occupation);
                        return ['status' => 'final'];
                    }
                    $decision = 'hostiles_remain';
                }
            }
            if($decision!=='ready') {
                if(!in_array($decision,OccupationPolicy::FAILURE_REASONS,true)) return ['status'=>$decision];
                $event=$this->policy->finish($occupation,$decision);
                $event->snapshot['returned_fleet_ids']=$this->fleets->returnOccupationFleetsLocked($planet,$member,$token);
                $reason = match ($decision) {
                    'planet_limit' => 'aucune place de colonie disponible',
                    'colony_ship_destroyed' => 'vaisseau de colonisation perdu',
                    'target_claimed' => 'cible devenue indisponible',
                    'hostiles_remain' => 'forces hostiles encore présentes après le combat final',
                    default => 'contrôle de la planète perdu',
                };
                $this->notifications->enqueue($member, 'Occupation terminée, '.$reason.'.', journalKind: 'conquest');
                $this->manager->save($event);return ['status'=>'failed','reason'=>$decision];
            }
            if ($occupation->destructive) {
                $this->worldDestruction->destroyLocked($planet, $occupation->fleet);
                $details = ['former_owner_id' => $former?->id];
                $message = 'Monde PNJ détruit après occupation. La position '.$planet->coordinates().' est à nouveau colonisable.';
            } else {
                $colony=$this->repo->find(FleetShip::class,$facts['colony_ship_ids'][0]);$this->manager->lock($colony);
                if($colony->quantity<1) throw new \DomainException('Le vaisseau de colonisation n’est plus disponible.');
                $this->queues->synchronize($member);
                $cancelled=$this->queues->cancelForCaptureLocked($planet,$former);
                $this->resources->materialize($planet,$this->clock->now());
                --$colony->quantity;
                $planet->acquireBy($member,$this->clock->now());
                $planet->name=$this->planetNames->generate($member);
                $details = ['former_owner_id'=>$former?->id,'colony_ship_id'=>$colony->id,'cancelled_orders'=>$cancelled];
                $this->manager->flush();
                $this->resources->refreshProduction($planet);
                $this->boosts->awardRiskMission($member,$colony->fleet);
                $message = 'Planète conquise après occupation : '.$planet->name.'. Bâtiments et stocks conservés.';
            }
            $event=$this->policy->finish($occupation,'ready');
            $event->snapshot['capture'] = $details;
            $this->manager->save($event);
            $report=$this->repo->one(CombatLog::class,['combatEvent'=>$occupation->originCombat]);
            if($report!==null && ($report->snapshot['capture']['occupation_id']??null)===$occupation->id) {
                $report->snapshot['capture']['status']=$occupation->status;$report->snapshot['capture']['reason']=null;
                $report->snapshot['capture']['captured_at']=$this->clock->now()->format(DATE_ATOM);
            }
            $event->snapshot['returned_fleet_ids']=$this->fleets->returnOccupationFleetsLocked($planet,$member,$token);
            $this->notifications->enqueue($member,$message,journalKind:'conquest');
            return ['status'=>$occupation->status,'planet_id'=>$planet->id];
        });
    }
}
