<?php
namespace App\Service\Event;

use App\Entity\{BoostEvent, PlayerBoost, PlayerUniverse, Universe};
use App\Repository\GameRepository;
use App\Service\Admin\AdminEventPlanner;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final class ChallengeQueryService
{
    public const STATUSES=['scheduled'=>'Planifié','active'=>'En cours','closed'=>'Terminé','cancelled'=>'Annulé'];
    public function __construct(private EntityManagerInterface $em,private GameRepository $repo,private ClockInterface $clock) {}

    public function view(BoostEvent $event,?PlayerUniverse $membership=null,bool $includePersonalRank=true): array
    {
        $score=$membership ? $this->repo->boostEventContributionTotal($event,$membership) : 0;
        $rank=null;
        if ($includePersonalRank && $membership && $score>0 && $event->rewardMode==='top3') {
            $rank=1+(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM (SELECT SUM(value) AS score FROM boost_event_contribution WHERE event_id=:event GROUP BY player_universe_id HAVING SUM(value)>:score) ranked',['event'=>$event->id,'score'=>$score]);
        }
        $view = $this->panelView($event, $score, $rank);
        $reward = $view['reward'];
        $view['earned'] = $membership && ($reward['kind'] ?? '') === 'cosmetics' ? $this->em->find(\App\Entity\ChallengeCosmeticAward::class,['event'=>$event,'membership'=>$membership]) : ($membership ? $this->em->getRepository(PlayerBoost::class)->findOneBy(['sourceKey'=>'event-'.$event->eventKey.'-player-'.$membership->id]) : null);
        return $view;
    }

    /** Le tiroir affiche les scores et les conditions du défi. L’attribution individuelle est lue sur sa fiche. */
    public function panelView(BoostEvent $event, float $score, ?int $rank): array
    {
        $guided=(bool)($event->configuration['guided'] ?? false);$objective=AdminEventPlanner::OBJECTIVES[$event->templateKey] ?? ['label'=>$event->templateKey,'help'=>''];
        $reward=$event->configuration['reward'] ?? ['kind'=>'boost'];
        $status=self::STATUSES[$event->status] ?? $event->status;
        if ($event->status==='scheduled' && $event->scheduledAt<=$this->clock->now()) $status='En attente de démarrage';
        if ($event->status==='active' && $event->endsAt && $event->endsAt<=$this->clock->now()) $status='Clôture en cours';
        return ['event'=>$event,'guided'=>$guided,'weekly'=>str_starts_with($event->eventKey,'weekly-'),'rank'=>$rank,'name'=>$event->configuration['name'] ?? 'Rotation hebdomadaire · '.$objective['label'],
            'description'=>$event->configuration['description'] ?? '', 'objective'=>$objective,'status_label'=>$status,
            'goal'=>$event->globalGoal,'minimum'=>(float)($event->configuration['minimum_contribution'] ?? 0),'score'=>$score,
            'reward'=>$reward,'reward_label'=>$reward['label'] ?? (($reward['kind'] ?? 'boost')==='resource_box' ? $reward['box']['label'] : 'Un boost de réduction de durée'),
            'goal_reached'=>$event->globalGoal!==null && $event->totalContribution >= $event->globalGoal,
            'progress'=>$event->globalGoal>0 ? min(100,100*$event->totalContribution/$event->globalGoal) : 0,
            'expected_end'=>$event->endsAt ?? $event->scheduledAt->modify('+'.$event->durationSeconds.' seconds')];
    }

    /**
     * Classement réservé aux participations ayant contribué à ce défi.
     * La fiche a déjà validé la visibilité de ce défi et ne reçoit aucune donnée administrative.
     *
     * @return array{rows: list<array{rank: int, contribution: float, commander: ?string, is_viewer: bool}>, page: int, pages: int,
     *     total: int, viewer_rank: int, viewer_contribution: float}|null
     */
    public function contributionRanking(BoostEvent $event, PlayerUniverse $viewer, int $page): ?array
    {
        if ($event->id === null || $viewer->id === null
            || $event->universe->id !== $viewer->universe->id || !$viewer->isPlayerControlled()) {
            return null;
        }

        // Revalider l'univers et la participation en base. Seul le pseudo public d'un joueur actuel sort ;
        // une contribution historique reste au classement sans divulguer son ancien pseudo.
        // Le rang ne départage pas les ex æquo ; l'identifiant interne ne stabilise que la pagination.
        $rows = $this->em->getConnection()->fetchAllAssociative(
            <<<'SQL'
                WITH allowed_event AS (
                    SELECT e.id, e.universe_id, viewer.id AS viewer_id
                    FROM boost_event e
                    INNER JOIN player_universe viewer
                        ON viewer.id = :viewer AND viewer.universe_id = e.universe_id
                        AND viewer.player_id IS NOT NULL AND viewer.forgotten_at IS NULL
                    WHERE e.id = :event
                ),
                scores AS (
                    SELECT c.player_universe_id, SUM(c.value) AS score
                    FROM allowed_event e
                    INNER JOIN boost_event_contribution c ON c.event_id = e.id
                    INNER JOIN player_universe m ON m.id = c.player_universe_id AND m.universe_id = e.universe_id
                    GROUP BY c.player_universe_id
                    HAVING SUM(c.value) > 0
                ),
                ranked AS (
                    SELECT player_universe_id, score,
                        RANK() OVER (ORDER BY score DESC) AS place,
                        ROW_NUMBER() OVER (ORDER BY score DESC, player_universe_id ASC) AS row_position
                    FROM scores
                ),
                pagination AS (
                    SELECT COUNT(*) AS total, GREATEST(1, CEIL(COUNT(*) / 25)) AS pages
                    FROM scores
                ),
                requested_page AS (
                    SELECT total, pages, LEAST(GREATEST(:page, 1), pages) AS current_page
                    FROM pagination
                )
                SELECT paging.total, paging.pages, paging.current_page,
                    item.place, item.score, commander.username AS commander,
                    item.player_universe_id = e.viewer_id AS is_viewer,
                    own.place AS viewer_rank, own.score AS viewer_score
                FROM allowed_event e
                CROSS JOIN requested_page paging
                INNER JOIN ranked own ON own.player_universe_id = e.viewer_id
                LEFT JOIN ranked item ON item.row_position > (paging.current_page - 1) * 25
                    AND item.row_position <= paging.current_page * 25
                LEFT JOIN player_universe current_member ON current_member.id = item.player_universe_id
                    AND current_member.universe_id = e.universe_id AND current_member.forgotten_at IS NULL
                LEFT JOIN player commander ON commander.id = current_member.player_id
                ORDER BY item.row_position
                SQL,
            ['event' => $event->id, 'viewer' => $viewer->id, 'page' => $page],
            ['event' => ParameterType::INTEGER, 'viewer' => ParameterType::INTEGER, 'page' => ParameterType::INTEGER],
        );
        if ($rows === []) {
            return null;
        }

        $summary = $rows[0];
        $entries = [];
        foreach ($rows as $row) {
            if ($row['place'] === null) {
                continue;
            }
            $entries[] = [
                'rank' => (int) $row['place'],
                'contribution' => (float) $row['score'],
                'commander' => $row['commander'],
                'is_viewer' => (bool) $row['is_viewer'],
            ];
        }

        return [
            'rows' => $entries,
            'page' => (int) $summary['current_page'],
            'pages' => (int) $summary['pages'],
            'total' => (int) $summary['total'],
            'viewer_rank' => (int) $summary['viewer_rank'],
            'viewer_contribution' => (float) $summary['viewer_score'],
        ];
    }

    public function forPlayer(PlayerUniverse $membership): array
    {
        $events = $this->repo->playerChallengeEvents($membership, ['scheduled', 'active', 'closed', 'cancelled']);
        return array_map(fn(BoostEvent $event): array => $this->view($event), $events);
    }

    public function playerPage(PlayerUniverse $membership, int $page): array
    {
        $data = $this->repo->playerChallengesPage($membership, $page);
        $data['rows'] = array_map(fn(BoostEvent $event): array => $this->view($event), $data['rows']);
        return $data;
    }

    public function search(int $universe,string $status,int $page,bool $archived=false): array
    {
        $query=$this->em->createQueryBuilder()->select('e','u')->from(BoostEvent::class,'e')->join('e.universe','u');
        $query->andWhere($archived ? 'e.configuration LIKE :archived' : '(e.configuration IS NULL OR e.configuration NOT LIKE :archived)')->setParameter('archived','%"archived_at"%');
        if ($universe>0) $query->andWhere('e.universe=:universe')->setParameter('universe',$universe);
        if ($status!=='') $query->andWhere('e.status=:status')->setParameter('status',$status);
        $total=(int)(clone $query)->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();$pages=max(1,(int)ceil($total/50));$page=min($pages,max(1,$page));
        $events=$query->orderBy('e.scheduledAt','DESC')->addOrderBy('e.id','DESC')->setFirstResult(($page-1)*50)->setMaxResults(50)->getQuery()->getResult();
        return ['rows'=>array_map(fn(BoostEvent $event):array=>$this->view($event),$events),'total'=>$total,'page'=>$page,'pages'=>$pages,'archived'=>$archived,'selected_universe'=>$universe,'selected_status'=>$status,'statuses'=>self::STATUSES];
    }

    public function contributors(BoostEvent $event,int $page): array
    {
        $connection=$this->em->getConnection();$total=(int)$connection->fetchOne('SELECT COUNT(DISTINCT player_universe_id) FROM boost_event_contribution WHERE event_id=?',[$event->id]);
        $pages=max(1,(int)ceil($total/50));$page=min($pages,max(1,$page));$offset=($page-1)*50;
        $rows=$connection->fetchAllAssociative("SELECT m.id AS membership_id,COALESCE(p.username,former.username,'Empire oublié') AS player_name,SUM(c.value) AS contribution FROM boost_event_contribution c INNER JOIN player_universe m ON m.id=c.player_universe_id LEFT JOIN player p ON p.id=m.player_id LEFT JOIN player former ON former.id=m.former_player_id WHERE c.event_id=:event GROUP BY m.id,p.username,former.username ORDER BY contribution DESC,m.id ASC LIMIT 50 OFFSET $offset",['event'=>$event->id]);
        $rewards=[];$keys=array_map(static fn(array $row):string=>'event-'.$event->eventKey.'-player-'.$row['membership_id'],$rows);
        if ($keys) foreach ($this->em->getRepository(PlayerBoost::class)->findBy(['sourceKey'=>$keys]) as $item) $rewards[$item->playerUniverse->id]=$item;
        if ($rows && ($event->configuration['reward']['kind'] ?? '') === 'cosmetics') {
            foreach ($this->em->getRepository(\App\Entity\ChallengeCosmeticAward::class)->findBy(['event'=>$event,'membership'=>array_column($rows,'membership_id')]) as $receipt) {
                $rewards[$receipt->membership->id] = $receipt;
            }
        }
        foreach ($rows as &$row) $row['reward']=$rewards[$row['membership_id']] ?? null;
        return ['rows'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages];
    }
}
