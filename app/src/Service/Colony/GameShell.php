<?php
namespace App\Service\Colony;
use App\Entity\{Player,Planet};
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
final class GameShell
{
    public function __construct(private GameRepository $repo,private ResourceService $resources,private ClockInterface $clock,private RequestStack $requests,private \App\Service\Event\EventPanelService $eventPanel,private \App\Service\Player\LeaderboardService $leaderboard,private \App\Service\Player\SocialMessageService $messages,private \App\Service\Catalog\GameCatalog $catalog,private \App\Service\Player\VacationCalendar $vacations,private \App\Service\Player\EmpireActivityService $activity,private \App\Service\Notification\JournalService $journal,private \App\Service\Fleet\FleetVisibility $visibility, private \App\Repository\AdventWindowRepository $adventWindows, private \App\Service\Player\GuildRecruitmentView $recruitment, private \App\Service\Player\Achievements $achievements) {}
    /** @param array|null $resourceSnapshot Relevé économique de la même colonie autorisée, préparé pendant cette requête. */
    public function get(?Player $player, ?Planet $selected = null, bool $rememberSelection = true, ?array $resourceSnapshot = null): array
    {
        $m=$player?->currentPlayerUniverse;
        if(!$m || !$m->isPlayerControlled() || $m->player->id!==$player->id || !$m->universe->isAccessible($this->clock->now())) return ['membership'=>null,'planet'=>null,'planets'=>[],'resources'=>[],'notifications'=>[],'events'=>[]];
        $planets=$this->repo->planets($m->universe,$m);$session=$this->requests->getCurrentRequest()?->getSession();
        // Un fragment peut afficher la planète de son onglet sans remplacer le choix fait ailleurs.
        if ($rememberSelection && $selected && $selected->owner?->id === $m->id) {
            $session?->set('selected_planet_'.$m->id, $selected->id);
        }
        if(!$selected) foreach($planets as $p) if($p->id===$session?->get('selected_planet_'.$m->id)) $selected=$p;
        $selected??=$planets[0]??null;
        $notifications=$this->repo->latestNotifications($m);
        $protection = $this->leaderboard->scoreFor($m)['protection'] ?? null;
        $config=$this->catalog->forUniverse($m->universe);
        $effect=$config['catalog']['technologies']['colonial_expansion']['effect']??null;
        $colonyLimit=(int)$config['limits']['max_planets'];
        if(is_array($effect) && ($effect['type']??null)==='planet_limit') {
            $levels=$this->repo->levelsByTier(\App\Entity\PlayerTechnology::class,['playerUniverse'=>$m])['colonial_expansion']??[];
            $colonyLimit=\App\Service\Catalog\GameCatalog::colonyLimit($levels,$effect,$colonyLimit);
        }
        $consumerLabels=array_map(static fn(array $building):string=>match($building['production_resource']??null) {
            'metal'=>'Production de métal', 'nano'=>'Production de nano',
            'hydrogen'=>'Production d’hydrogène', 'antimatter'=>'Production d’antimatière',
            default=>$building['label'],
        },$config['catalog']['buildings']);
        $guildMember=$this->repo->one(\App\Entity\GuildMember::class,['playerUniverse'=>$m]);
        $guild=$guildMember?->guild;
        $guild=$guild?->archivedAt===null?$guild:null;
        return ['achievementUnread' => $this->achievements->unread($player), 'orbitDecisions' => $this->repo->orbitDecisionsDue($m, $this->clock->now()), 'adventUntil' => $this->adventWindows->visibleUntil($m->universe), 'guild'=>$guild,'canReviewRecruitment'=>$guild !== null && $this->recruitment->canReview($m,$guildMember),'guildRecruitmentUnread'=>$this->recruitment->unread($m,$guildMember),'incomingAttacks'=>$this->visibility->incoming($m),'serverNow'=>$this->clock->now()->format(DATE_ATOM),'journal'=>['unreadCount'=>$this->journal->unreadCount($m)],'vacation'=>$this->vacations->currentPeriod($m),'colonyLimit'=>$colonyLimit,'unreadMessages'=>$this->messages->unreadPrivateCount($m)+$this->messages->unreadGuildCount($m),'protection'=>$protection,'membership'=>$m,'planet'=>$selected,'planets'=>$m->orderedColonies($planets),'resourceConsumerLabels'=>$consumerLabels,'resourceSourceLabels'=>array_map(static fn(array $definition):string=>$definition['label'],$config['catalog']['buildings']+array_filter($config['catalog']['ships'],static fn(array $ship):bool=>isset($ship['economic_unit']))),'resources'=>$selected?($resourceSnapshot ?? $this->resources->snapshot($selected,true)):[],'notifications'=>$notifications,'events'=>$this->eventPanel->forPlayer($m)];
    }
}
