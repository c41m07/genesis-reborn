<?php
namespace App\Service\Player;

use App\Entity\Universe;
use App\Entity\{CombatEvent,EmpireReconstruction,PlanetBuilding,PlayerTechnology};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{EconomicUnitCapacity, ResourceService};
use App\Service\Universe\NpcOrderPlanner;
use App\Service\Queue\{OperationCalculator,QueueService};
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class EmpireReconstructionService
{
    /** Une longue liste de pertes laisse régulièrement financer les prérequis locaux. */
    private const MAX_CONSECUTIVE_REPLACEMENTS = 4;

    public function __construct(private GameManager $manager,private GameRepository $repo,private EmpireReconstructionScheduler $scheduler,
        private QueueService $queues,private ResourceService $resources,private GameCatalog $catalog,private OperationCalculator $calculator,
        private NpcOrderPlanner $planner, private EconomicUnitCapacity $civilCapacity, private ClockInterface $clock,#[Autowire('%env(bool:FORGOTTEN_EMPIRES_ENABLED)%')] private bool $enabled) {}

    public function rebuild(int $id,string $token): string
    {
        $state = $this->repo->find(EmpireReconstruction::class, $id);
        if ($state === null) return 'not_found';
        return $this->manager->transaction(function()use($state,$token): string {
            $membership=$state->membership;$planet=$state->planet;
            $this->manager->lockCurrent($membership);$this->manager->lockCurrent($membership->universe);
            if (!$membership->universe->featureEnabled(Universe::FORGOTTEN_EMPIRES, $this->enabled)) return 'disabled';
            $this->manager->lockCurrent($planet);$this->manager->lockCurrent($state);
            if(!hash_equals($state->dispatchToken,$token) || $state->nextAt===null) return 'stale';
            if(!$membership->isForgotten() || $planet->owner?->id!==$membership->id || $planet->solarSystem->galaxy->universe->id !== $membership->universe->id) return 'owner_changed';
            if(!$membership->universe->isAccessible($this->clock->now())) return 'universe_closed';
            if($this->repo->one(CombatEvent::class,['planet'=>$planet,'status'=>'pending'])!==null) return 'combat_pending';
            if($state->nextAt>$this->clock->now()) {
                $this->scheduler->scheduleLocked($state,$state->nextAt);
                return 'early';
            }
            $state->nextAt=null;
            $this->queues->synchronize($membership);
            $state->nextAt=null;
            if($state->queueItem!==null) {
                $this->queues->resumeReconstructionLocked($state->queueItem);
                return 'resumed';
            }
            $queue=$this->repo->queue($planet,'shipyard');
            if($queue!==[]) {
                $this->scheduler->scheduleLocked($state,max($this->clock->now()->modify('+60 seconds'),$queue[0]->finishAt()??$this->clock->now()));
                return 'shipyard_busy';
            }
            $inventory=$this->scheduler->inventory($planet,$membership);
            $buildings=$this->repo->levelsByTier(PlanetBuilding::class,['planet'=>$planet]);
            $technologies=$this->repo->levelsByTier(PlayerTechnology::class,['playerUniverse'=>$membership]);
            $config=$this->catalog->forUniverse($membership->universe);$candidates=[];
            $replacements = [];
            foreach($state->reference as $group=>$models) foreach($models as $slug=>$tiers) foreach($tiers as $tier=>$quantity) {
                $missing=max(0,$quantity-($inventory[$group][$slug][$tier]??0));
                if($missing<1) continue;
                $base = $config['catalog'][$group][$slug] ?? null;
                if ($base === null || !$this->catalog->isAvailable($base) || !in_array($tier, GameCatalog::availableTiers($base), true)) continue;
                $definition = $this->catalog->withTier($base, $tier);
                $replacements[] = [$group, $slug, $tier];
                if (!$this->planner->unlocked($planet, $group, $definition, $buildings, $technologies, $config['catalog'])
                    || $this->civilCapacity->constructionLimit($planet, $definition, $buildings) < 1) continue;
                $plan=$this->calculator->calculate($definition,$group,1,1,$buildings,$config,$technologies);
                if ($plan['duration'] > 2147483647) continue;
                $value = LeaderboardService::materialValue($plan['costs']);
                $candidates[]=['group'=>$group,'slug'=>$slug,'tier'=>$tier,'definition'=>$definition,'value'=>$value,'duration'=>$plan['duration']];
            }
            usort($candidates,static fn(array $a,array $b): int=>($a['value']<=>$b['value'])?:($a['duration']<=>$b['duration'])?:strcmp($a['slug'],$b['slug'])?:strcmp($a['tier'],$b['tier'])?:strcmp($a['group'],$b['group']));
            $stocks=$this->resources->snapshot($planet);
            $replacement = null;
            foreach ($candidates as $candidate) {
                if ($this->calculator->maximum($candidate['definition'], $candidate['group'], $stocks, $buildings, $config, $technologies, 1) > 0) {
                    $replacement = $candidate;
                    break;
                }
            }
            $consecutive = $planet->npcDevelopment['consecutive_replacements'] ?? 0;
            if ($replacement !== null && $consecutive < self::MAX_CONSECUTIVE_REPLACEMENTS) {
                return $this->replace($state, $replacement, $consecutive);
            }
            // Une perte non finançable peut demander une mine ou un dépôt. Tant qu’un
            // remplacement manque, les nouveaux investissements restent civils.
            $busy = $replacements === [] ? [] : ['ships', 'defenses'];
            if ($this->repo->queue($planet, 'building') !== []) $busy[] = 'buildings';
            if ($this->repo->researchQueue($membership) !== []) $busy[] = 'technologies';
            $order = $this->planner->choose($planet, $buildings, $technologies, $stocks, $busy, $replacements, $inventory);
            if ($order === null && $replacement !== null) return $this->replace($state, $replacement, $consecutive);
            if ($order !== null && $order['funded']) {
                $state->queueItem = $this->queues->addReconstructionLocked($membership, $planet, $order['group'], $order['slug'], $order['tier'], $order['level']);
                $planet->npcDevelopment['next_group'] = $order['next_group'];
                $planet->npcDevelopment['consecutive_replacements'] = 0;
                return 'developing';
            }
            if($candidates!==[]) {
                $this->scheduler->scheduleLocked($state,$this->clock->now()->modify('+60 seconds'));
                return 'resources_missing';
            }
            $this->scheduler->scheduleLocked($state, $this->clock->now()->modify('+5 minutes'));
            return 'waiting';
        });
    }

    private function replace(EmpireReconstruction $state, array $candidate, int $consecutive): string
    {
        $state->queueItem = $this->queues->addReconstructionLocked($state->membership, $state->planet,
            $candidate['group'], $candidate['slug'], $candidate['tier']);
        $state->planet->npcDevelopment['consecutive_replacements'] = min(self::MAX_CONSECUTIVE_REPLACEMENTS, $consecutive + 1);
        return 'started';
    }
}
