<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{GuildCommandConsent, GuildCommandPlan, GuildHall, GuildMember, GuildRelation, Planet, PlayerDiscovery, PlayerUniverse};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;

/** Sélections bornées du Centre. Les autorisations d’écriture restent dans les services métier. */
final readonly class GuildCommandRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<GuildCommandPlan> */
    public function openPlans(GuildHall $hall, int $page = 1): array
    {
        return $this->em->getRepository(GuildCommandPlan::class)->findBy(
            $this->openCriteria($hall), ['id' => 'DESC'], 30, ($page - 1) * 30,
        );
    }

    public function openPlanPages(GuildHall $hall): int
    {
        $count = $this->em->getRepository(GuildCommandPlan::class)->count($this->openCriteria($hall));
        return max(1, (int) ceil($count / 30));
    }

    public function openPlan(GuildHall $hall, int $id): ?GuildCommandPlan
    {
        return $this->em->getRepository(GuildCommandPlan::class)->findOneBy($this->openCriteria($hall) + ['id' => $id]);
    }

    /** @param list<GuildCommandPlan> $plans @return array<int, Planet> */
    public function planTargets(array $plans, PlayerUniverse $viewer): array
    {
        if ($plans === []) {
            return [];
        }
        $targets = $this->em->createQueryBuilder()->select('target', 'world', 'galaxy')
            ->from(Planet::class, 'target')->join('target.solarSystem', 'world')->join('world.galaxy', 'galaxy')
            ->where('galaxy.universe = :universe AND target.id IN (:ids)')
            ->setParameter('universe', $viewer->universe)->setParameter('ids', array_unique(array_column($plans, 'targetColonyId')))
            ->getQuery()->getResult();
        return array_column($targets, null, 'id');
    }

    private function openCriteria(GuildHall $hall): array
    {
        return [
            'universeId' => $hall->guild->universe->id,
            'guildId' => $hall->guild->id,
            'hallId' => $hall->id,
            'closedAt' => null,
            'launchedAt' => null,
        ];
    }

    /** @return list<GuildCommandConsent> */
    public function consents(GuildCommandPlan $plan, ?PlayerUniverse $owner = null): array
    {
        $criteria = ['plan' => $plan, 'withdrawnAt' => null];
        if ($owner !== null) {
            $criteria['ownerId'] = $owner->id;
        }

        return $this->em->getRepository(GuildCommandConsent::class)->findBy($criteria, ['fleetId' => 'ASC']);
    }

    /** @return list<Planet> Un formulaire ne liste que les cibles réellement découvertes par cet officier. */
    public function knownTargets(PlayerUniverse $viewer, GuildHall $hall, string $search): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('DISTINCT target', 'world', 'galaxy', 'owner', 'player')
            ->from(Planet::class, 'target')
            ->join('target.solarSystem', 'world')->join('world.galaxy', 'galaxy')
            ->join('target.owner', 'owner')->join('owner.player', 'player')
            ->join(PlayerDiscovery::class, 'discovery', Join::WITH, 'discovery.playerUniverse = :viewer AND discovery.solarSystem = world')
            ->join(GuildMember::class, 'guildMember', Join::WITH, 'guildMember.playerUniverse = owner')
            ->join('guildMember.guild', 'enemy')
            ->join(GuildRelation::class, 'war', Join::WITH, '(war.guildA = :ownGuild AND war.guildB = enemy) OR (war.guildB = :ownGuild AND war.guildA = enemy)')
            ->where('war.status = :war AND target.npcPlanet = false')
            ->andWhere('galaxy.universe = :universe AND owner.universe = :universe AND enemy.universe = :universe')
            ->andWhere('enemy.archivedAt IS NULL')
            ->setParameter('viewer', $viewer)->setParameter('ownGuild', $hall->guild)
            ->setParameter('universe', $viewer->universe)->setParameter('war', 'enemies')
            ->orderBy('target.name', 'ASC')->addOrderBy('target.id', 'ASC')->setMaxResults(50);
        if ($search !== '') {
            // Sous-chaîne littérale : les caractères saisis ne deviennent pas des jokers SQL.
            $query->andWhere('LOCATE(:search, LOWER(target.name)) > 0 OR LOCATE(:search, LOWER(player.username)) > 0')
                ->setParameter('search', mb_strtolower($search));
        }

        return $query->getQuery()->getResult();
    }
}
