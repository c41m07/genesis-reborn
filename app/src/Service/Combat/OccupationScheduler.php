<?php
namespace App\Service\Combat;

use App\Entity\Universe;
use App\Entity\{CombatEvent,OutboxMessage,PlanetOccupation};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class OccupationScheduler
{
    public function __construct(private GameManager $manager,private GameRepository $repo,private ClockInterface $clock,
        #[Autowire('%env(bool:FORGOTTEN_EMPIRES_ENABLED)%')] private bool $enabled) {}

    public function enabledForOccupation(int $id): bool
    {
        $occupation = $this->repo->find(PlanetOccupation::class, $id);
        return $occupation !== null && $occupation->occupant->universe->featureEnabled(Universe::FORGOTTEN_EMPIRES, $this->enabled);
    }

    /** L'appelant détient le verrou d'occupation ; l'envoi reste dans sa transaction. */
    public function scheduleLocked(PlanetOccupation $occupation): string
    {
        if (!$occupation->occupant->universe->featureEnabled(Universe::FORGOTTEN_EMPIRES, $this->enabled)) return 'disabled';
        if(!$occupation->isActive()) return 'inactive';
        if(!$occupation->occupant->universe->isAccessible($this->clock->now())) return 'universe_closed';
        if (!$occupation->finalEnabled) return 'legacy';
        if($this->pending($occupation)!==null) return 'already_queued';
        $outbox=new OutboxMessage();$outbox->kind='occupation';$outbox->targetId=$occupation->id;
        $outbox->token=$occupation->dispatchToken;$outbox->dueAt=max($this->clock->now(), $occupation->captureAt, $occupation->nextCheckAt);
        $this->manager->save($outbox);return 'scheduled';
    }

    public function enqueue(int $id,string $token): string
    {
        $occupation = $this->repo->find(PlanetOccupation::class, $id);
        if ($occupation === null) return 'not_found';
        return $this->manager->transaction(function () use ($occupation, $token): string {
            $this->manager->lockCurrent($occupation);
            if(!hash_equals($occupation->dispatchToken,$token)) return 'stale';
            return $this->scheduleLocked($occupation);
        });
    }

    /** L'empreinte associe la commande à la génération et au jeton de l'occupation prévisualisée. */
    public function targeted(int $id, string $revision): string
    {
        $occupation = $this->repo->find(PlanetOccupation::class, $id);
        if (!$occupation instanceof PlanetOccupation) {
            return 'not_found';
        }
        $member = $occupation->occupant;
        $pending = $this->repo->one(CombatEvent::class, ['planet' => $occupation->planet, 'status' => 'pending']);
        return $this->manager->transaction(function () use ($member, $occupation, $revision, $pending): string {
            // Comme la résolution, verrouiller le bénéficiaire avant le combat et l'occupation.
            $this->manager->lockCurrent($member);
            $combat = $pending ? $this->repo->lockCombatEvent($pending->id) : null;
            $this->manager->lockCurrent($member->universe);
            $this->manager->lockCurrent($occupation);
            if (!$occupation->isActive() || $member !== $occupation->occupant || trim($occupation->dispatchToken) === ''
                || !hash_equals($occupation->revision(), $revision)) {
                return 'stale';
            }
            if (!$member->universe->featureEnabled(Universe::FORGOTTEN_EMPIRES, $this->enabled)
                || !$member->universe->isAccessible($this->clock->now())) {
                return 'disabled';
            }
            if ($combat && $combat->status === 'pending') {
                $context = $combat->combatSnapshot['occupation'] ?? [];
                if ($combat->planet !== $occupation->planet || ($context['id'] ?? null) !== $occupation->id
                    || ($context['occupant_id'] ?? null) !== $member->id || trim($combat->dispatchToken) === ''
                    || $combat->resolveAt > $this->clock->now()) {
                    return 'combat_pending';
                }
                $key = ['kind' => 'combat', 'targetId' => $combat->id, 'token' => $combat->dispatchToken];
                if ($this->repo->one(OutboxMessage::class, $key)) {
                    return 'already_queued';
                }
                // Relancer le round existant, sans recréer de bataille ni modifier son tirage.
                $message = new OutboxMessage();
                $message->kind = 'combat';
                $message->targetId = $combat->id;
                $message->token = $combat->dispatchToken;
                $message->dueAt = $this->clock->now();
                $this->manager->save($message);
                return 'scheduled';
            }
            $occupation->finalEnabled = true;
            $occupation->nextCheckAt = max($occupation->captureAt, $this->clock->now());
            return $this->scheduleLocked($occupation);
        });
    }

    public function resume(bool $apply=false,int $limit=100,int $afterId=0): array
    {
        if($limit<1 || $limit>500 || $afterId<0) throw new \InvalidArgumentException('Limite attendue : 1 à 500 ; curseur positif ou zéro.');
        $universes = $apply ? $this->repo->universeIdsWithFeature(Universe::FORGOTTEN_EMPIRES, $this->enabled) : null;
        if($universes === [] && !$this->enabled) throw new \DomainException('Les occupations sont désactivées ; aucune reprise appliquée.');
        $occupations=$this->repo->occupationResumeCandidates($limit,$afterId,$universes);$rows=[];
        foreach($occupations as $occupation) {
            $accessible=$occupation->occupant->universe->isAccessible($this->clock->now());
            $status=$accessible?($this->pending($occupation)!==null?'already_queued':($this->clock->now()<$occupation->captureAt?'future':'overdue')):'universe_closed';
            if (!$occupation->finalEnabled) {
                $status = 'legacy';
            } elseif ($occupation->nextCheckAt > $this->clock->now() && $occupation->waitReason !== 'waiting') {
                $status = $occupation->waitReason;
            }
            if($apply) $status=$this->enqueue($occupation->id,$occupation->dispatchToken);
            $rows[]=['id'=>$occupation->id,'universe'=>$occupation->occupant->universe->slug,'capture_at'=>$occupation->captureAt->format(DATE_ATOM),'status'=>$status, 'revision'=>$occupation->revision()];
        }
        return ['preview'=>!$apply,'occupations'=>$rows,'batch_full'=>count($occupations)===$limit,
            'last_scanned_id'=>$occupations===[]?$afterId:$occupations[array_key_last($occupations)]->id];
    }

    private function pending(PlanetOccupation $occupation): ?OutboxMessage
    {
        return $this->repo->one(OutboxMessage::class,['kind'=>'occupation','targetId'=>$occupation->id,'token'=>$occupation->dispatchToken]);
    }
}
