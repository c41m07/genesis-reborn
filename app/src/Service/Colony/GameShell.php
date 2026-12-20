<?php
namespace App\Service\Colony;
use App\Entity\{Player,Planet,PlayerUniverse};
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
final class GameShell
{
    public function __construct(private GameRepository $repo,private ResourceService $resources,private ClockInterface $clock,private RequestStack $requests,private \App\Service\Event\EventPanelService $eventPanel,private \App\Service\Player\LeaderboardService $leaderboard,private \App\Service\Player\SocialMessageService $messages,private \App\Service\Catalog\GameCatalog $catalog,private \App\Service\Player\VacationCalendar $vacations,private \App\Service\Player\EmpireActivityService $activity,private \App\Service\Notification\JournalService $journal,private \App\Service\Fleet\FleetVisibility $visibility, private \App\Service\Fleet\FleetWatch $watch, private \App\Repository\AdventWindowRepository $adventWindows, private \App\Service\Player\GuildRecruitmentView $recruitment, private \App\Service\Player\Achievements $achievements) {}
    /** @param array|null $resourceSnapshot Relevé économique de la même colonie autorisée, préparé pendant cette requête. */
    public function get(?Player $player, ?Planet $selected = null, bool $rememberSelection = true, ?array $resourceSnapshot = null, bool $colonyOverview = false, ?EmpireView $view = null): array
    {
        $m=$player?->currentPlayerUniverse;
        if(!$m || !$m->isPlayerControlled() || $m->player->id!==$player->id || !$m->universe->isAccessible($this->clock->now())) return ['membership'=>null,'planet'=>null,'planets'=>[],'resources'=>[],'notifications'=>[],'events'=>[]];
        $view ??= new EmpireView($this->repo, $m);
        $view->assertViewer($m);
        $planets = $view->planets();
        $session=$this->requests->getCurrentRequest()?->getSession();
        // Un fragment peut afficher la planète de son onglet sans remplacer le choix fait ailleurs.
        if ($rememberSelection && $selected && $selected->owner?->id === $m->id) {
            $session?->set('selected_planet_'.$m->id, $selected->id);
        }
        if(!$selected) foreach($planets as $p) if($p->id===$session?->get('selected_planet_'.$m->id)) $selected=$p;
        $selected??=$planets[0]??null;
        $notifications=$this->repo->latestNotifications($m);
        $config=$this->catalog->forUniverse($m->universe);
        $effect=$config['catalog']['technologies']['colonial_expansion']['effect']??null;
        $colonyLimit=(int)$config['limits']['max_planets'];
        if(is_array($effect) && ($effect['type']??null)==='planet_limit') {
            $levels=$view->technologies()['colonial_expansion']??[];
            $colonyLimit=\App\Service\Catalog\GameCatalog::colonyLimit($levels,$effect,$colonyLimit);
        }
        $inbox = $this->messages->guildInbox($m);
        $guildMember = $inbox['member'];
        $guild = $guildMember?->guild;
        $incoming = $this->visibility->incoming($m, view: $view);
        $request = $this->requests->getCurrentRequest();
        $route = $request?->attributes->get('_route');
        $showMovements = $colonyOverview || $route === 'app_guilds'
            || ($route === 'app_guild_hall_service' && $request->attributes->get('service') === 'relay');
        $watch = $this->watch->read($m, $incoming, $showMovements ? $this->watch::MOVEMENT_LIMIT : 1, $showMovements || $route === 'app_map');
        return ['achievementUnread' => $this->achievements->unread($player), 'orbitDecisions' => $this->repo->orbitDecisionsDue($m, $this->clock->now()), 'adventUntil' => $this->adventWindows->visibleUntil($m->universe), 'guild'=>$guild,'canReviewRecruitment'=>$guild !== null && $this->recruitment->canReview($m,$guildMember),'guildRecruitmentUnread'=>$this->recruitment->unread($m,$guildMember),'fleetAlerts'=>$watch['alerts'],'relayMovements'=>$watch['movements'],'relayLimited'=>$watch['limited'],'incomingAttacks'=>$incoming,'serverNow'=>$this->clock->now()->format(DATE_ATOM),'journal'=>['unreadCount'=>$this->journal->unreadCount($m)],'colonyLimit'=>$colonyLimit,'unreadMessages'=>$this->messages->unreadPrivateCount($m)+$inbox['unread'],'membership'=>$m,'planets'=>$m->orderedColonies($planets),'notifications'=>$notifications,'events'=>$this->eventPanel->forPlayer($m)] + $this->resourceStrip($m, $selected, $resourceSnapshot ?? ($selected ? $this->resources->snapshot($selected, true) : []), $config);
    }

    /** Le catalogue relit les données de son bandeau après une commande, sans préparer les autres menus. */
    public function resourceStrip(PlayerUniverse $membership, ?Planet $planet, array $resourceSnapshot, ?array $config = null): array
    {
        $config ??= $this->catalog->forUniverse($membership->universe);
        $consumerLabels=array_map(static fn(array $building):string=>match($building['production_resource']??null) {
            'metal'=>'Production de métal', 'nano'=>'Production de nano',
            'hydrogen'=>'Production d’hydrogène', 'antimatter'=>'Production d’antimatière',
            default=>$building['label'],
        },$config['catalog']['buildings']);
        $consumerLabels['guild_hall'] = 'Partage avec le Hall';
        $protection = $this->leaderboard->scoreFor($membership)['protection'] ?? null;
        // La protection vérifie les vacances en premier. Seul le bandeau actif a besoin de la période complète.
        $vacation = $protection === null || ($protection['status'] ?? null) === 'vacation'
            ? $this->vacations->currentPeriod($membership)
            : null;

        return [
            'planet' => $planet,
            'protection' => $protection,
            'vacation' => $vacation,
            'resources' => $resourceSnapshot,
            'resourceConsumerLabels' => $consumerLabels,
            'resourceSourceLabels' => array_map(static fn(array $definition): string => $definition['label'],
                $config['catalog']['buildings'] + array_filter($config['catalog']['ships'], static fn(array $ship): bool => isset($ship['economic_unit']))),
        ];
    }
}
