<?php

namespace App\Repository;

use App\Entity\{Player, PlayerUniverse, Universe, Galaxy, SolarSystem, Planet, PlanetResource, PlanetBuilding, PlayerTechnology, Fleet, FleetShip, PlayerDiscovery, QueueItem, OutboxMessage, PirateAttackCampaign, PirateReconnaissance, CombatLog, CombatEvent, CombatParticipant, PlayerBoost, BoostEvent, BoostEventContribution, GameEvent, Guild, GuildProject, GuildProjectDefinition, GuildProjectContribution};
use App\Service\Northpol\NorthpolArrival;
use Doctrine\DBAL\{ArrayParameterType, LockMode, Query\QueryBuilder};
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\ResultSetMappingBuilder;

final class GameRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<int> Travail d’amorçage borné, y compris pour les univers déjà peuplés. */
    public function unstartedNativeNpcs(\DateTimeImmutable $now): array
    {
        $rows = $this->em->createQueryBuilder()->select('p.id')->from(Planet::class, 'p')
            ->join('p.solarSystem', 's')->join('s.galaxy', 'g')->join('g.universe', 'u')
            ->where('p.npcPlanet = true AND p.owner IS NULL AND p.npcNextActionAt IS NULL')
            ->andWhere("u.status = 'active' AND (u.startsAt IS NULL OR u.startsAt <= :now) AND (u.endsAt IS NULL OR u.endsAt > :now)")
            ->orderBy('p.id')->setParameter('now', $now)->setMaxResults(4)->getQuery()->getSingleColumnResult();
        return array_map('intval', $rows);
    }

    /** Mondes oubliés sans réveil, y compris ceux convertis avant les références de garnison. */
    public function dormantForgottenColonies(\DateTimeImmutable $now, bool $enabled): array
    {
        $universes = $this->universeIdsWithFeature(Universe::FORGOTTEN_EMPIRES, $enabled);
        if ($universes === []) return [];
        return $this->em->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT p.id, m.id AS membership
            FROM player_universe m JOIN planet p ON p.owner_id = m.id
            JOIN solar_system s ON s.id = p.solar_system_id JOIN galaxy g ON g.id = s.galaxy_id
            JOIN universe u ON u.id = m.universe_id AND u.id = g.universe_id
            LEFT JOIN empire_reconstruction r ON r.planet_id = p.id AND r.membership_id = m.id
            WHERE m.forgotten_at IS NOT NULL AND u.id IN (?) AND u.status = 'active'
              AND (u.starts_at IS NULL OR u.starts_at <= ?) AND (u.ends_at IS NULL OR u.ends_at > ?)
              AND r.next_at IS NULL AND r.queue_item_id IS NULL
              AND NOT EXISTS (SELECT 1 FROM combat_event c WHERE c.planet_id = p.id AND c.status = 'pending')
            ORDER BY p.id LIMIT 4
            SQL, [$universes, $now, $now], [ArrayParameterType::INTEGER, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE]);
    }

    /** Une seule entrée par joueur, quel que soit le nombre de colonies dans la galaxie. */
    public function nativeRaidPlayerIds(Planet $origin): array
    {
        return $this->em->createQueryBuilder()->select('DISTINCT pilot.id')->from(Planet::class, 'p')
            ->join('p.solarSystem', 's')->join('p.owner', 'pilot')
            ->where('s.galaxy = :galaxy AND pilot.universe = :universe AND pilot.player IS NOT NULL AND pilot.forgottenAt IS NULL')
            ->setParameter('galaxy', $origin->solarSystem->galaxy)->setParameter('universe', $origin->solarSystem->galaxy->universe)
            ->getQuery()->getSingleColumnResult();
    }

    /** @return list<Planet> */
    public function nativeRaidColonies(Planet $origin, PlayerUniverse $player): array
    {
        return $this->em->createQueryBuilder()->select('p', 's')->from(Planet::class, 'p')->join('p.solarSystem', 's')
            ->join('p.owner', 'pilot')->where('pilot = :player AND s.galaxy = :galaxy AND pilot.universe = :universe')
            ->andWhere('pilot.player IS NOT NULL AND pilot.forgottenAt IS NULL')
            ->setParameter('player', $player)->setParameter('galaxy', $origin->solarSystem->galaxy)
            ->setParameter('universe', $origin->solarSystem->galaxy->universe)->getQuery()->getResult();
    }

    /** @return list<Fleet> Flottes de cet empire encore rattachées au monde à détruire. */
    public function remainingNpcFleets(Planet $planet, PlayerUniverse $pilot): array
    {
        return $this->em->createQueryBuilder()->select('f')->from(Fleet::class, 'f')
            ->where("f.homePlanet = :planet AND f.playerUniverse = :pilot AND f.status NOT IN ('completed', 'failed')")
            ->setParameter('planet', $planet)->setParameter('pilot', $pilot)->orderBy('f.id')
            ->getQuery()->getResult();
    }

    /** @return list<array{slug:string,tier:string,quantity:int|string}> */
    public function nativeShipsInFlight(Planet $planet): array
    {
        return $this->em->createQueryBuilder()->select('ship.slug, ship.tier, SUM(ship.quantity) AS quantity')
            ->from(FleetShip::class, 'ship')->join('ship.fleet', 'fleet')->join('fleet.playerUniverse', 'pilot')
            ->where("pilot.nativeNpcOrigin = :origin AND fleet.homePlanet = :origin AND fleet.status != 'completed' AND ship.quantity > 0")
            ->setParameter('origin', $planet)->groupBy('ship.slug, ship.tier')->getQuery()->getArrayResult();
    }

    /** Stocks réellement présents ou déployés depuis la colonie, hors flottes terminées. */
    public function shipsFromColony(Planet $planet, PlayerUniverse $owner): array
    {
        return $this->em->createQueryBuilder()->select('ship.slug, ship.tier, SUM(CASE WHEN ship.quantity > 0 THEN ship.quantity ELSE 0 END) AS quantity')
            ->from(FleetShip::class, 'ship')->join('ship.fleet', 'fleet')
            ->where("fleet.homePlanet = :planet AND fleet.playerUniverse = :owner AND fleet.status != 'completed'")
            ->setParameter('planet', $planet)->setParameter('owner', $owner)
            ->groupBy('ship.slug, ship.tier')->getQuery()->getArrayResult();
    }

    /** @return list<Planet> Colonies de joueurs servant de référence au démarrage des PNJ du système. */
    public function playerColoniesInSystem(SolarSystem $system): array
    {
        return $this->em->createQueryBuilder()
            ->select('planet', 'owner')->from(Planet::class, 'planet')->join('planet.owner', 'owner')
            ->where('planet.solarSystem = :system')->andWhere('owner.universe = :universe')
            ->andWhere('owner.player IS NOT NULL')->andWhere('owner.forgottenAt IS NULL')
            ->setParameter('system', $system)->setParameter('universe', $system->galaxy->universe)
            ->getQuery()->getResult();
    }

    /**
     * @param array<Fleet|int> $fleets
     * @return array<int,list<FleetShip>>
     */
    public function shipsByFleet(array $fleets): array
    {
        $ships = [];
        foreach (array_chunk($fleets, 250) as $batch) {
            foreach ($this->all(FleetShip::class, ['fleet' => $batch]) as $ship) {
                $ships[$ship->fleet->id][] = $ship;
            }
        }
        return $ships;
    }

    /** @return array{action: string, proposal: ?string, actorId: int, actorGuildId: int}|null */
    public function latestGuildTreatyEvent(int $universeId, int $guildAId, int $guildBId): ?array
    {
        // Le verrou de l’univers est déjà détenu : lire l’événement fraîchement validé,
        // même si une lecture précédant ce verrou a ouvert un instantané MariaDB.
        $event = $this->em->getConnection()->fetchAssociative(
            'SELECT action, proposal, actor_id, actor_guild_id FROM guild_treaty_event
             WHERE universe_id = ? AND guild_a_id = ? AND guild_b_id = ?
             ORDER BY id DESC LIMIT 1 LOCK IN SHARE MODE',
            [$universeId, $guildAId, $guildBId],
        );
        return $event ? [
            'action' => $event['action'], 'proposal' => $event['proposal'],
            'actorId' => (int) $event['actor_id'], 'actorGuildId' => (int) $event['actor_guild_id'],
        ] : null;
    }

    /** @return list<GuildProject> Une ligne supplémentaire permet de proposer la page suivante. */
    public function guildProjectsPage(Guild $guild, bool $history, int $beforeId, int $limit = 26): array
    {
        $query = $this->em->createQueryBuilder()->select('project')->from(GuildProject::class, 'project')
            ->where('project.guildId = :guild')->andWhere('project.universe = :universe')
            ->andWhere($history ? 'project.status != :active' : 'project.status = :active')
            ->setParameter('guild', $guild->id)->setParameter('universe', $guild->universe)->setParameter('active', 'active');
        if ($beforeId > 0) $query->andWhere('project.id < :before')->setParameter('before', $beforeId);
        return $query->orderBy('project.id', 'DESC')->setMaxResults(max(1, min(26, $limit)))->getQuery()->getResult();
    }

    /** @return list<GuildProjectDefinition> Les modèles déjà lancés restent exclus, quel que soit leur état. */
    public function availableGuildProjectDefinitions(Guild $guild, int $beforeId): array
    {
        $query = $this->em->createQueryBuilder()->select('definition')->from(GuildProjectDefinition::class, 'definition')
            ->where('definition.universe = :universe')->andWhere('definition.enabled = true')
            ->andWhere('NOT EXISTS (SELECT launched.id FROM '.GuildProject::class.' launched WHERE launched.definition = definition AND launched.guildId = :guild AND launched.universe = :universe)')
            ->setParameter('universe', $guild->universe)->setParameter('guild', $guild->id);
        if ($beforeId > 0) $query->andWhere('definition.id < :before')->setParameter('before', $beforeId);
        return $query->orderBy('definition.id', 'DESC')->setMaxResults(26)->getQuery()->getResult();
    }

    /** @param list<int> $projectIds @return array<int, array<string, int>> Dons personnels des seuls projets affichés. */
    public function ownGuildProjectContributions(PlayerUniverse $actor, array $projectIds): array
    {
        if ($projectIds === []) return [];
        $rows = $this->em->createQueryBuilder()->select('contribution')->from(GuildProjectContribution::class, 'contribution')
            ->join('contribution.project', 'project')->where('project.id IN (:projects)')
            ->andWhere('project.universe = :universe')->andWhere('contribution.playerUniverseId = :actor')
            ->setParameter('projects', $projectIds)->setParameter('universe', $actor->universe)->setParameter('actor', $actor->id)
            ->getQuery()->getResult();
        $result = [];
        foreach ($rows as $row) $result[$row->project->id] = $row->resources;
        return $result;
    }

    /** @return list<GuildProjectContribution> Le projet est autorisé par le contrôleur avant cette lecture. */
    public function guildProjectContributionsPage(GuildProject $project, int $beforeId): array
    {
        $query = $this->em->createQueryBuilder()->select('contribution')->from(GuildProjectContribution::class, 'contribution')
            ->where('contribution.project = :project')->setParameter('project', $project);
        if ($beforeId > 0) $query->andWhere('contribution.id < :before')->setParameter('before', $beforeId);
        return $query->orderBy('contribution.id', 'DESC')->setMaxResults(26)->getQuery()->getResult();
    }

    /** @param list<string> $keys @return list<string> Inclut les récompenses utilisées ou liées à un ancien empire. */
    public function existingBoostSourceKeys(array $keys): array
    {
        if ($keys === []) return [];
        return array_column($this->em->createQueryBuilder()->select('boost.sourceKey AS sourceKey')->from(PlayerBoost::class, 'boost')
            ->where('boost.sourceKey IN (:keys)')->setParameter('keys', $keys)->getQuery()->getScalarResult(), 'sourceKey');
    }

    public function find(string $class, int $id): ?object
    {
        return $this->em->find($class, $id);
    }

    /** À utiliser dans une transaction : une expiration concurrente peut avoir supprimé la ligne. */
    public function combatSimulationJobForUpdate(int $id): ?\App\Entity\PlayerCombatSimulationJob
    {
        $query = $this->em->createQueryBuilder()
            ->select('job')
            ->from(\App\Entity\PlayerCombatSimulationJob::class, 'job')
            ->where('job.id = :id')
            ->setParameter('id', $id)
            ->getQuery();
        $query->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true);
        $query->setLockMode(\Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);

        return $query->getOneOrNullResult();
    }

    public function one(string $class, array $criteria): ?object
    {
        return $this->em->getRepository($class)->findOneBy($criteria);
    }

    /** @return list<FleetShip> Stocks civils locaux et flottes de stationnement entrantes uniquement. */
    public function economicUnitStocks(PlayerUniverse $owner, array $planets, array $slugs): array
    {
        if (!$planets || !$slugs) return [];
        return $this->em->createQueryBuilder()->select('ship', 'fleet')->from(FleetShip::class, 'ship')
            ->join('ship.fleet', 'fleet')->where('ship.slug IN (:slugs)')->andWhere('ship.quantity > 0')
            ->andWhere('fleet.playerUniverse = :owner')
            ->andWhere('((fleet.homePlanet IN (:planets) AND fleet.status IN (:local)) OR '
                .'(fleet.mission = :station AND ((fleet.status = :outbound AND fleet.destination IN (:planets)) OR '
                .'(fleet.status = :returning AND (fleet.returnPlanet IN (:planets) OR '
                .'(fleet.returnPlanet IS NULL AND fleet.homePlanet IN (:planets)))))))')
            ->setParameter('slugs', $slugs)->setParameter('owner', $owner)->setParameter('planets', $planets)
            ->setParameter('local', ['idle', 'defending'])->setParameter('station', 'station')
            ->setParameter('outbound', 'traveling')->setParameter('returning', 'returning')
            ->orderBy('fleet.id', 'ASC')->getQuery()->getResult();
    }

    /** @return array{membershipId: int, planetId: int}|null */
    public function queueContext(int $id): ?array
    {
        // Prélecture des identités pour les verrous ; elle ne remplace pas le contrôle de la commande sous verrou.
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT player_universe_id, planet_id FROM queue_item WHERE id = ?',
            [$id],
        );
        return $row === false ? null : [
            'membershipId' => (int) $row['player_universe_id'],
            'planetId' => (int) $row['planet_id'],
        ];
    }

    /** @return list<\App\Entity\PlanetOccupation> */
    public function missionOccupations(PlayerUniverse $member, array $targets): array
    {
        if (!$targets) {
            return [];
        }

        return $this->em->createQueryBuilder()
            ->select('o', 'holder')
            ->from(\App\Entity\PlanetOccupation::class, 'o')
            ->join('o.occupant', 'holder')
            ->where('o.status = :active AND o.planet IN (:targets) AND holder.universe = :universe')
            ->setParameter('active', 'active')
            ->setParameter('targets', array_values($targets))
            ->setParameter('universe', $member->universe)
            ->getQuery()->getResult();
    }

    public function occupationReservations(PlayerUniverse $membership): int
    {
        return $this->em->getRepository(\App\Entity\PlanetOccupation::class)->count(['occupant' => $membership, 'status' => 'active', 'destructive' => false]);
    }

    /** @return list<\App\Entity\PlanetOccupation> */
    public function occupationResumeCandidates(int $limit, int $afterId, ?array $universeIds = null): array
    {
        $query = $this->em->createQueryBuilder()->select('o')->from(\App\Entity\PlanetOccupation::class, 'o')->where('o.status = :status')->andWhere('o.id > :after')->setParameter('status', 'active')->setParameter('after', $afterId)->orderBy('o.id', 'ASC')->setMaxResults($limit);
        if ($universeIds !== null) {
            $query->join('o.occupant', 'occupant')->andWhere('IDENTITY(occupant.universe) IN (:universes)')->setParameter('universes', $universeIds);
        }
        return $query->getQuery()->getResult();
    }

    /** @return list<Fleet> */
    public function fleetsPresentForOccupation(Planet $planet): array
    {
        return $this->em->createQueryBuilder()->select('DISTINCT f')->from(Fleet::class, 'f')->join(FleetShip::class, 's', 'WITH', 's.fleet = f')->where('s.quantity > 0')->andWhere('(f.homePlanet = :planet AND f.status = :idle) OR (f.destination = :planet AND f.status IN (:stationed))')->setParameter('planet', $planet)->setParameter('idle', 'idle')->setParameter('stationed', [
            'attacking',
            'defending',
            'orbiting',
            'orbit_pending',
            'occupying',
        ])->orderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    /** @return list<Fleet> */
    public function fleetsAwayFromOccupation(Planet $planet): array
    {
        return $this->em->createQueryBuilder()->select('DISTINCT f')->from(Fleet::class, 'f')->join(FleetShip::class, 's', 'WITH', 's.fleet = f')->where('f.homePlanet = :planet')->andWhere('s.quantity > 0')->andWhere('f.status IN (:away)')->setParameter('planet', $planet)->setParameter('away', [
            'traveling',
            'returning',
            'attacking',
            'defending',
            'orbiting',
            'orbit_pending',
        ])->orderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    public function hasPlanetHostileUnits(Planet $planet): bool
    {
        foreach ([\App\Entity\PlanetDefense::class, \App\Entity\PlanetNpcShip::class] as $class) {
            if ($this->em->createQueryBuilder()->select('u.id')->from($class, 'u')->where('u.planet = :planet')->andWhere('u.quantity > 0')->setParameter('planet', $planet)->setMaxResults(1)->getQuery()->getOneOrNullResult() !== null) {
                return true;
            }
        }
        return false;
    }

    /** @return array{fleets:list<Fleet>,count:int,page:int,pages:int} Missions personnelles, bornées avant enrichissement. */
    public function fleetMissionPage(PlayerUniverse $owner, ?Planet $colony, int $page, int $limit = 30, int $focusId = 0, bool $allColonies = false): array
    {
        // Une colonie manquante n’élargit jamais le résumé local à l’empire.
        if (!$allColonies && !$colony) {
            return ['fleets' => [], 'count' => 0, 'page' => 1, 'pages' => 1];
        }
        $limit = max(1, min(30, $limit));
        $query = $this->em->createQueryBuilder()->select('fleet')->from(Fleet::class, 'fleet')
            ->where('fleet.playerUniverse = :owner')
            ->andWhere('fleet.status IN (:states)')->setParameter('owner', $owner)
            ->setParameter('states', ['traveling', 'returning', 'attacking', 'defending', 'orbiting', 'orbit_pending', 'occupying', NorthpolArrival::WAITING]);
        if (!$allColonies) {
            $query->andWhere('fleet.homePlanet = :colony')->setParameter('colony', $colony);
        }
        $count = (int) (clone $query)->select('COUNT(fleet.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($count / $limit));
        if ($focusId > 0) {
            $focused = (clone $query)->andWhere('fleet.id = :focus')->setParameter('focus', $focusId)->getQuery()->getOneOrNullResult();
            if ($focused) {
                // Reconstituer la page d’un lien direct avant de borner les lectures détaillées.
                $before = (clone $query)->select('COUNT(fleet.id)')->setParameter('focus', $focusId);
                if ($focused->arrivalAt === null) {
                    $before->andWhere('fleet.arrivalAt IS NULL AND fleet.id < :focus');
                } else {
                    $before->andWhere('(fleet.arrivalAt IS NULL OR fleet.arrivalAt < :arrival OR (fleet.arrivalAt = :arrival AND fleet.id < :focus))')
                        ->setParameter('arrival', $focused->arrivalAt);
                }
                $page = intdiv((int) $before->getQuery()->getSingleScalarResult(), $limit) + 1;
            }
        }
        $page = max(1, min($pages, $page));
        $fleets = $query->orderBy('fleet.arrivalAt', 'ASC')->addOrderBy('fleet.id', 'ASC')
            ->setFirstResult(($page - 1) * $limit)->setMaxResults($limit)->getQuery()->getResult();
        return ['fleets' => $fleets, 'count' => $count, 'page' => $page, 'pages' => $pages];
    }

    public function guildTreatyHistory(\App\Entity\Guild $a, \App\Entity\Guild $b): array
    {
        if ($a->universe->id !== $b->universe->id) {
            return [];
        }
        if ($a->id > $b->id) {
            [$a, $b] = [$b, $a];
        }
        return $this->em->getRepository(\App\Entity\GuildTreatyEvent::class)->findBy(['universeId' => $a->universe->id, 'guildAId' => $a->id, 'guildBId' => $b->id], ['id' => 'DESC'], 10);
    }

    public function all(string $class, array $criteria = [], array $order = ['id' => 'ASC']): array
    {
        return $this->em->getRepository($class)->findBy($criteria, $order);
    }

    /** @return list<Galaxy> */
    public function galaxiesForExpansion(Universe $universe, bool $underLock): array
    {
        $query = $this->em->createQuery('SELECT g FROM '.Galaxy::class.' g WHERE g.universe = :universe ORDER BY g.id ASC')
            ->setParameter('universe', $universe);
        if ($underLock) {
            // Une lecture ordinaire après le verrou pourrait encore voir l’ancien instantané MariaDB.
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }

        return $query->getResult();
    }

    public function lockUniverse(int $id): ?Universe
    {
        return $this->em->createQuery('SELECT u FROM '.Universe::class.' u WHERE u.id = :id')
            ->setParameter('id', $id)->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** Les cinq notifications affichées dans le bandeau privé de cette participation. */
    public function latestNotifications(PlayerUniverse $recipient): array
    {
        return $this->em->getRepository(\App\Entity\Notification::class)->findBy(['recipient' => $recipient], ['id' => 'DESC'], 5);
    }

    public function count(string $class, array $criteria = []): int
    {
        return $this->em->getRepository($class)->count($criteria);
    }

    /** @param list<PlayerUniverse> $members @return list<\App\Entity\VacationPeriod> */
    public function vacationsForActivity(array $members, \DateTimeImmutable $at): array
    {
        if (!$members) return [];
        return $this->em->createQueryBuilder()
            ->select('v')->from(\App\Entity\VacationPeriod::class, 'v')->join('v.membership', 'm')
            ->where('m IN (:members)')
            ->andWhere('v.scheduledEndAt > :at OR v.scheduledEndAt > m.lastActivityAt')
            ->orderBy('v.startedAt', 'ASC')->addOrderBy('v.id', 'ASC')
            ->setParameter('members', $members)->setParameter('at', $at)
            ->getQuery()->getResult();
    }

    /** @return list<\App\Entity\VacationPeriod> */
    public function vacationPeriodsAt(PlayerUniverse $member, \DateTimeImmutable $at): array
    {
        $at = $at->setTimezone(new \DateTimeZone('UTC'));
        $class = \App\Entity\VacationPeriod::class;
        $work = $this->em->getUnitOfWork();
        $query = $this->em->createQueryBuilder()->select('v')->from($class, 'v')
            ->where('v.membership = :member AND v.startedAt <= :at AND v.scheduledEndAt > :at')
            ->andWhere('v.endedAt IS NULL OR v.endedAt > :at')
            ->setParameter('member', $member)->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->orderBy('v.startedAt', 'ASC')->addOrderBy('v.id', 'ASC');
        // Une suppression détache déjà l'objet. Ne pas le réhydrater avant sa suppression SQL.
        $removed = [];
        foreach ($work->getScheduledEntityDeletions() as $period) {
            if ($period instanceof \App\Entity\VacationPeriod && $period->membership->id === $member->id) {
                $removed[] = $period->id;
            }
        }
        if ($removed) {
            $query->andWhere('v.id NOT IN (:removed)')->setParameter('removed', $removed);
        }

        // Une période peut être déplacée, écourtée ou créée dans la transaction avant son flush.
        // Réconcilier les candidats SQL avec ces seules modifications locales, y compris les chevauchements historiques.
        $candidates = [];
        foreach ($query->getQuery()->getResult() as $period) {
            $candidates[spl_object_id($period)] = $period;
        }
        foreach ($work->getIdentityMap()[$class] ?? [] as $period) {
            if (isset($candidates[spl_object_id($period)]) || $work->isUninitializedObject($period) || $period->membership->id !== $member->id) {
                continue;
            }
            $original = $work->getOriginalEntityData($period);
            if ($original && ($original['startedAt'] !== $period->startedAt || $original['scheduledEndAt'] !== $period->scheduledEndAt
                || $original['endedAt'] !== $period->endedAt || $original['membership'] !== $period->membership)) {
                $candidates[spl_object_id($period)] = $period;
            }
        }
        foreach ($work->getScheduledEntityInsertions() as $period) {
            if ($period instanceof \App\Entity\VacationPeriod && $period->membership->id === $member->id) {
                $candidates[spl_object_id($period)] = $period;
            }
        }
        $active = array_filter($candidates, static fn ($period): bool =>
            $period->membership->id === $member->id && !$work->isScheduledForDelete($period) && $period->isActiveAt($at));
        usort($active, static fn ($a, $b): int => ($a->startedAt <=> $b->startedAt) ?: (($a->id ?? PHP_INT_MAX) <=> ($b->id ?? PHP_INT_MAX)));
        return $active;
    }

    /** @return array<int,string> Pseudos actuels pour les égalités des anciens relevés et l’API. */
    public function leaderboardNames(Universe $universe): array
    {
        return $this->em->getConnection()->fetchAllKeyValue(
            'SELECT m.id, p.username FROM player_universe m JOIN player p ON p.id = m.player_id
             WHERE m.universe_id = ? AND m.forgotten_at IS NULL', [$universe->id],
        );
    }

    /** Identités complètes, y compris les anciens membres, limitées à l’univers demandé. */
    public function membershipIdentities(Universe $universe, ?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $query = $this->em->createQueryBuilder()->select('membership', 'player', 'former')->from(PlayerUniverse::class, 'membership')->leftJoin('membership.player', 'player')->leftJoin('membership.formerPlayer', 'former')->where('membership.universe = :universe')->setParameter('universe', $universe)->orderBy('membership.id', 'ASC');
        if ($ids !== null) {
            $query->andWhere('membership.id IN (:ids)')->setParameter('ids', $ids);
        }
        return $query->getQuery()->getResult();
    }

    public function personalContracts(PlayerUniverse $viewer, ?array $peers = null, bool $canonicalPairsOnly = false): array
    {
        if ($peers === []) {
            return [];
        }
        $query = $this->em->createQueryBuilder()->select('contract', 'a', 'b', 'playerA', 'playerB')->from(\App\Entity\AllianceContract::class, 'contract')->join('contract.playerA', 'a')->join('contract.playerB', 'b')->leftJoin('a.player', 'playerA')->leftJoin('b.player', 'playerB')->where('a = :viewer OR b = :viewer')->andWhere('a.universe = :universe AND b.universe = :universe')->setParameter('viewer', $viewer)->setParameter('universe', $viewer->universe)->orderBy('contract.id', 'ASC');
        if ($canonicalPairsOnly) {
            $query->andWhere('a.id < b.id');
        }
        if ($peers !== null) {
            $query->andWhere('(a = :viewer AND b IN (:peers)) OR (b = :viewer AND a IN (:peers))')->setParameter('peers', $peers);
        }
        return $query->getQuery()->getResult();
    }

    /** @return array<int,\App\Entity\GuildRelation> */
    public function guildRelations(\App\Entity\Guild $guild, ?array $peers = null, bool $canonicalPairsOnly = false): array
    {
        if ($peers === []) {
            return [];
        }
        $query = $this->em->createQueryBuilder()->select('relation', 'a', 'b')->from(\App\Entity\GuildRelation::class, 'relation')->join('relation.guildA', 'a')->join('relation.guildB', 'b')->where('a = :guild OR b = :guild')->andWhere('a.universe = :universe AND b.universe = :universe')->setParameter('guild', $guild)->setParameter('universe', $guild->universe);
        if ($canonicalPairsOnly) {
            $query->andWhere('a.id < b.id');
        }
        if ($peers !== null) {
            $query->andWhere('(a = :guild AND b IN (:peers)) OR (b = :guild AND a IN (:peers))')->setParameter('peers', $peers);
        }
        $relations = $query->getQuery()->getResult();
        $byPeer = [];
        foreach ($relations as $relation) {
            $byPeer[$relation->guildA->id === $guild->id ? $relation->guildB->id : $relation->guildA->id] = $relation;
        }
        return $byPeer;
    }

    /** @return array<string, int> Compteurs de la vue générale sans équipages ni historiques. */
    public function guildRelationCounts(\App\Entity\Guild $guild): array
    {
        $rows = $this->em->createQueryBuilder()->select('relation.status AS status', 'COUNT(relation.id) AS total')
            ->from(\App\Entity\GuildRelation::class, 'relation')->join('relation.guildA', 'a')->join('relation.guildB', 'b')
            ->where('a = :guild OR b = :guild')->andWhere('a.universe = :universe AND b.universe = :universe')
            ->andWhere('a.archivedAt IS NULL AND b.archivedAt IS NULL')->setParameter('guild', $guild)
            ->setParameter('universe', $guild->universe)->groupBy('relation.status')->getQuery()->getArrayResult();
        return array_map('intval', array_column($rows, 'total', 'status'));
    }

    /** @return list<array{id: int, name: string, tag: ?string, description: ?string, members: int}> */
    public function recruitingGuildDirectory(PlayerUniverse $viewer): array
    {
        // Uniquement les informations déjà visibles sur la fiche de ces guildes : l’effectif
        // est un agrégat, ni les membres ni leurs identités ne sont hydratés.
        $memberCount = $this->em->createQueryBuilder()->select('COUNT(guildMember.id)')
            ->from(\App\Entity\GuildMember::class, 'guildMember')->where('guildMember.guild = guild');
        return $this->em->createQueryBuilder()->select('guild.id AS id', 'guild.name AS name', 'guild.tag AS tag', 'profile.description AS description')
            ->addSelect('('.$memberCount->getDQL().') AS members')
            ->from(Guild::class, 'guild')
            ->leftJoin(\App\Entity\GuildProfile::class, 'profile', 'WITH', 'profile.guild = guild')
            ->where('guild.universe = :universe')->andWhere('guild.archivedAt IS NULL')
            ->setParameter('universe', $viewer->universe)->orderBy('guild.id', 'ASC')
            ->setMaxResults(6)->getQuery()->getArrayResult();
    }

    /** @return list<\App\Entity\Guild> Recherche bornée avant chargement des équipages. */
    public function searchGuilds(PlayerUniverse $viewer, string $search, ?\App\Entity\Guild $own): array
    {
        if (mb_strlen($search) < 2) {
            return [];
        }
        // LOCATE conserve la recherche littérale historique, y compris pour % et _.
        $query = $this->em->createQueryBuilder()->select('guild', 'leader', 'player')->from(\App\Entity\Guild::class, 'guild')
            ->join('guild.leader', 'leader')->leftJoin('leader.player', 'player')
            ->where('guild.universe = :universe')->andWhere('guild.archivedAt IS NULL')
            ->andWhere('LOCATE(:search, LOWER(guild.name)) > 0')->setParameter('search', mb_strtolower($search))
            ->setParameter('universe', $viewer->universe)->orderBy('guild.id', 'ASC')->setMaxResults(20);
        if ($own) {
            $query->andWhere('guild != :own')->setParameter('own', $own);
        }
        return $query->getQuery()->getResult();
    }

    /**
     * @param list<\App\Entity\AllianceContract> $contracts
     * @param list<int> $guildIds Guildes déjà validées dans l’univers du lecteur.
     * @return list<PlayerUniverse> Au plus 51 identités, dont une pour détecter la page suivante.
     */
    public function personalDiplomacyPlayers(PlayerUniverse $viewer, array $contracts, array $guildIds, int $afterId): array
    {
        $peerIds = [];
        foreach ($contracts as $contract) {
            $peerIds[] = $contract->playerA->id === $viewer->id ? $contract->playerB->id : $contract->playerA->id;
        }
        if ($peerIds === [] && $guildIds === []) {
            return [];
        }
        $query = $this->em->createQueryBuilder()->select('DISTINCT membership', 'player')->from(PlayerUniverse::class, 'membership')
            ->leftJoin('membership.player', 'player')->leftJoin(\App\Entity\GuildMember::class, 'peerMember', 'WITH', 'peerMember.playerUniverse = membership')
            ->where('membership.universe = :universe')->andWhere('membership.id != :viewer')->andWhere('membership.id > :after')
            ->andWhere('membership.forgottenAt IS NULL')->andWhere('player.id IS NOT NULL')
            ->andWhere('membership.id IN (:peers) OR peerMember.guild IN (:guilds)')
            ->setParameter('universe', $viewer->universe)->setParameter('viewer', $viewer->id)->setParameter('after', max(0, $afterId))
            ->setParameter('peers', $peerIds ?: [0])->setParameter('guilds', $guildIds ?: [0])
            ->orderBy('membership.id', 'ASC')->setMaxResults(51);
        return $query->getQuery()->getResult();
    }

    public function guildMemberships(array $memberships, Universe $universe): array
    {
        if ($memberships === []) {
            return [];
        }
        return $this->em->createQueryBuilder()->select('gm', 'guild')->from(\App\Entity\GuildMember::class, 'gm')->join('gm.guild', 'guild')->join('gm.playerUniverse', 'membership')->where('membership IN (:memberships)')->andWhere('membership.universe = :universe AND guild.universe = :universe')->andWhere('guild.archivedAt IS NULL')->setParameter('memberships', $memberships)->setParameter('universe', $universe)->getQuery()->getResult();
    }

    /** @return list<PlayerUniverse> */
    public function forgottenEmpirePreviewCandidates(
        \DateTimeImmutable $now,
        int $conversionSeconds,
        int $limit,
        int $afterId,
        \DateTimeImmutable $cutoff,
        ?array $universeIds = null,
    ): array
    {
        // Déduire les vacances avant LIMIT, comme pour les avertissements J14/J27.
        $sql = <<<'SQL'
        SELECT candidate.id FROM (
            SELECT m.id, TIMESTAMPDIFF(SECOND, m.last_activity_at, :cutoff) - COALESCE((
                SELECT SUM(GREATEST(0, TIMESTAMPDIFF(SECOND,
                    GREATEST(v.started_at, m.last_activity_at),
                    LEAST(COALESCE(v.ended_at, v.scheduled_end_at), v.scheduled_end_at, :cutoff)
                ))) FROM vacation_period v
                WHERE v.membership_id = m.id AND v.started_at < :cutoff AND v.scheduled_end_at > m.last_activity_at
            ), 0) AS inactive_seconds
            FROM player_universe m JOIN universe u ON u.id = m.universe_id
            WHERE m.id > :afterId AND m.player_id IS NOT NULL AND m.forgotten_at IS NULL AND m.last_activity_at <= :inactiveBefore
                AND (:allUniverses = 1 OR u.id IN (:universeIds))
                AND u.status = 'active' AND (u.starts_at IS NULL OR u.starts_at <= :now)
                AND (u.ends_at IS NULL OR u.ends_at > :now)
                AND NOT EXISTS (SELECT 1 FROM vacation_period active_v
                    WHERE active_v.membership_id = m.id AND active_v.started_at <= :now
                        AND LEAST(COALESCE(active_v.ended_at, active_v.scheduled_end_at), active_v.scheduled_end_at) > :now)
        ) candidate WHERE candidate.inactive_seconds >= :conversionSeconds
        ORDER BY candidate.id ASC LIMIT :limit
        SQL;
        $ids = array_map('intval', $this->em->getConnection()->executeQuery($sql, [
            'allUniverses' => (int) ($universeIds === null),
            'universeIds' => $universeIds ?: [0],
            'now' => $now,
            'cutoff' => $cutoff,
            'inactiveBefore' => $cutoff->modify('-' . $conversionSeconds . ' seconds'),
            'conversionSeconds' => $conversionSeconds,
            'limit' => $limit,
            'afterId' => $afterId,
        ], [
            'allUniverses' => \Doctrine\DBAL\ParameterType::INTEGER,
            'universeIds' => \Doctrine\DBAL\ArrayParameterType::INTEGER,
            'now' => \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE,
            'cutoff' => \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE,
            'inactiveBefore' => \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE,
            'limit' => \Doctrine\DBAL\ParameterType::INTEGER,
            'afterId' => \Doctrine\DBAL\ParameterType::INTEGER,
        ])->fetchFirstColumn());
        if ($ids === []) {
            return [];
        }
        return $this->em->createQueryBuilder()->select('m', 'p', 'u')->from(PlayerUniverse::class, 'm')->join('m.player', 'p')->join('m.universe', 'u')->where('m.id IN (:ids)')->setParameter('ids', $ids)->orderBy('m.id', 'ASC')->getQuery()->getResult();
    }

    /** @return array<string,int> */
    public function forgottenEmpirePreviewInventory(PlayerUniverse $membership): array
    {
        $sql = <<<'SQL'
        SELECT
            (SELECT COUNT(*) FROM planet WHERE owner_id = :membership) AS colonies,
            (SELECT COUNT(*) FROM fleet WHERE player_universe_id = :membership AND status IN ('traveling','returning','attacking','defending','orbiting','orbit_pending','occupying','station_waiting')) AS deployed_fleets,
            (SELECT COUNT(*) FROM fleet f JOIN planet p ON p.id = f.destination_id
                WHERE p.owner_id = :membership AND f.player_universe_id <> :membership AND f.status IN ('traveling','attacking','defending','orbiting','orbit_pending','occupying')) AS incoming_or_stationed_fleets,
            (SELECT COUNT(*) FROM queue_item WHERE player_universe_id = :membership) AS queued_orders,
            (SELECT COUNT(*) FROM player_technology WHERE player_universe_id = :membership) AS technologies,
            (SELECT COUNT(*) FROM combat_event e JOIN planet p ON p.id = e.planet_id WHERE e.status = 'pending'
                AND (p.owner_id = :membership OR EXISTS (SELECT 1 FROM combat_participant cp WHERE cp.combat_event_id = e.id AND cp.player_universe_id = :membership))) AS open_combats,
            (SELECT COUNT(*) FROM alliance_contract WHERE (player_a_id = :membership OR player_b_id = :membership) AND status IN ('pending','accepted','enemies','peace_pending')) AS alliances,
            (SELECT COUNT(*) FROM guild_member WHERE player_universe_id = :membership) AS guild_memberships,
            (SELECT COUNT(*) FROM guild WHERE leader_id = :membership) AS led_guilds
        SQL;
        return array_map('intval', $this->em->getConnection()->fetchAssociative($sql, ['membership' => $membership->id], ['membership' => \Doctrine\DBAL\ParameterType::INTEGER]));
    }

    public function latestVacationPeriod(PlayerUniverse $membership): ?\App\Entity\VacationPeriod
    {
        return $this->em->getRepository(\App\Entity\VacationPeriod::class)->findOneBy(
            ['membership' => $membership], ['startedAt' => 'DESC', 'id' => 'DESC'],
        );
    }

    public function hasVacationFleetBlocker(PlayerUniverse $membership): bool
    {
        $fleet = $this->em->createQueryBuilder()->select('f.id')->from(Fleet::class, 'f')->leftJoin('f.destination', 'p')->where('(f.playerUniverse = :membership AND f.status IN (:active)) OR (p.owner = :membership AND f.mission IN (:hostile) AND f.status IN (:incoming))')->setParameter('membership', $membership)->setParameter('active', [
            'traveling',
            'returning',
            'attacking',
            'defending',
            'orbiting',
            'orbit_pending',
            'occupying',
            'station_waiting',
        ])->setParameter('hostile', ['attack', 'conquer'])->setParameter('incoming', ['traveling', 'attacking'])->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ($fleet !== null) {
            return true;
        }
        return $this->em->createQueryBuilder()->select('e.id')->from(\App\Entity\CombatEvent::class, 'e')->join('e.planet', 'p')->where('p.owner = :membership')->andWhere('e.status = :pending')->setParameter('membership', $membership)->setParameter('pending', 'pending')->setMaxResults(1)->getQuery()->getOneOrNullResult() !== null;
    }

    /** @return list<Fleet> */
    public function fleetsForEmpireConversion(PlayerUniverse $membership): array
    {
        return $this->em->createQueryBuilder()->select('f')->from(Fleet::class, 'f')->leftJoin('f.destination', 'p')->where('(f.playerUniverse = :membership AND f.status IN (:ownStatuses)) OR (p.owner = :membership AND f.playerUniverse != :membership AND f.status IN (:guestStatuses))')->setParameter('membership', $membership)->setParameter('ownStatuses', [
            'traveling',
            'attacking',
            'defending',
            'orbiting',
            'orbit_pending',
            'occupying',
        ])->setParameter('guestStatuses', ['defending', 'orbiting', 'orbit_pending'])->orderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    /** @return list<Fleet> */
    public function pendingOrbitsFor(PlayerUniverse $host): array
    {
        return $this->em->createQueryBuilder()->select('f')->from(Fleet::class, 'f')->join('f.destination', 'p')->where('p.owner = :host')->andWhere('f.status = :pending')->setParameter('host', $host)->setParameter('pending', 'orbit_pending')->orderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    /** @return list<PlayerUniverse> */
    public function inactivityWarningCandidates(
        \DateTimeImmutable $now,
        int $inactiveSeconds,
        int $reminderSeconds,
        int $conversionSeconds,
        int $limit,
        ?array $universeIds = null,
    ): array
    {
        // Filtrer avant LIMIT évite qu'un lot soit rempli d'empires dont le compteur est suspendu.
        // Les périodes sont non chevauchantes grâce au démarrage sous verrou de participation.
        $sql = <<<'SQL'
        SELECT candidate.id FROM (
            SELECT m.id, m.last_activity_at,
                TIMESTAMPDIFF(SECOND, m.last_activity_at, :now) - COALESCE((
                    SELECT SUM(GREATEST(0, TIMESTAMPDIFF(SECOND,
                        GREATEST(v.started_at, m.last_activity_at),
                        LEAST(COALESCE(v.ended_at, v.scheduled_end_at), v.scheduled_end_at, :now)
                    ))) FROM vacation_period v
                    WHERE v.membership_id = m.id AND v.started_at < :now
                        AND v.scheduled_end_at > m.last_activity_at
                ), 0) AS inactive_seconds
            FROM player_universe m JOIN player p ON p.id = m.player_id JOIN universe u ON u.id = m.universe_id
            WHERE m.forgotten_at IS NULL AND m.last_activity_at <= :inactiveBefore AND p.email_verified_at IS NOT NULL AND p.locked_at IS NULL
                AND (:allUniverses = 1 OR u.id IN (:universeIds))
                AND u.status = 'active' AND (u.starts_at IS NULL OR u.starts_at <= :now)
                AND (u.ends_at IS NULL OR u.ends_at > :now)
                AND NOT EXISTS (SELECT 1 FROM vacation_period active_v
                    WHERE active_v.membership_id = m.id AND active_v.started_at <= :now
                        AND LEAST(COALESCE(active_v.ended_at, active_v.scheduled_end_at), active_v.scheduled_end_at) > :now)
        ) candidate
        WHERE candidate.inactive_seconds >= :inactiveSeconds AND candidate.inactive_seconds < :conversionSeconds
            AND NOT EXISTS (SELECT 1 FROM empire_inactivity_warning w
                WHERE w.membership_id = candidate.id AND w.activity_at = candidate.last_activity_at AND w.sent_at IS NOT NULL
                    AND w.threshold_days = CASE WHEN candidate.inactive_seconds >= :reminderSeconds THEN 27 ELSE 14 END)
        ORDER BY candidate.last_activity_at ASC, candidate.id ASC LIMIT :limit
        SQL;
        $ids = array_map('intval', $this->em->getConnection()->executeQuery($sql, [
            'allUniverses' => (int) ($universeIds === null),
            'universeIds' => $universeIds ?: [0],
            'now' => $now,
            'inactiveBefore' => $now->modify('-' . $inactiveSeconds . ' seconds'),
            'inactiveSeconds' => $inactiveSeconds,
            'reminderSeconds' => $reminderSeconds,
            'conversionSeconds' => $conversionSeconds,
            'limit' => $limit,
        ], [
            'allUniverses' => \Doctrine\DBAL\ParameterType::INTEGER,
            'universeIds' => \Doctrine\DBAL\ArrayParameterType::INTEGER,
            'now' => \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE, 'inactiveBefore' => \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE, 'limit' => \Doctrine\DBAL\ParameterType::INTEGER])->fetchFirstColumn());
        if ($ids === []) {
            return [];
        }
        $memberships = $this->em->createQueryBuilder()->select('m', 'p', 'u')->from(PlayerUniverse::class, 'm')->join('m.player', 'p')->join('m.universe', 'u')->where('m.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
        $byId = [];
        foreach ($memberships as $membership) {
            $byId[$membership->id] = $membership;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }
        return $ordered;
    }

    public function passwordResetTokenForUpdate(string $hash): ?\App\Entity\PasswordResetToken
    {
        return $this->em->getRepository(\App\Entity\PasswordResetToken::class)->createQueryBuilder('t')->where('t.tokenHash = :hash')->setParameter('hash', $hash)->getQuery()->setLockMode(\Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE)->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)->getOneOrNullResult();
    }

    /** @return list<GameEvent> Le panneau commun conserve tous les événements applicables. */
    public function visibleGameEvents(PlayerUniverse $membership, \DateTimeImmutable $now): array
    {
        $query = $this->visibleGameEventsQuery($membership, $now)->orderBy('e.ends_at', 'ASC');
        return $this->nativeEntities($this->skipReplacedVoraclysSieges($query), GameEvent::class);
    }

    /** Les deux workers partagent le verrou univers. Une arrivée à l’échéance passe avant le round ou la morsure. */
    public function hasPendingVoraclysArrival(GameEvent $event, \DateTimeImmutable $deadline): bool
    {
        return (bool) $this->em->getConnection()->fetchOne(
            "SELECT f.id FROM fleet f JOIN player_universe m ON m.id = f.player_universe_id
             WHERE m.universe_id = ? AND f.status = 'traveling' AND f.mission IN ('voraclys_assault', 'voraclys_defend', 'voraclys_intercept')
             AND f.arrival_at <= ? AND JSON_EXTRACT(f.navigation, '$.voraclys_event') = ? LIMIT 1",
            [$event->universe->id, $deadline, $event->id],
            [\Doctrine\DBAL\ParameterType::INTEGER, Types::DATETIME_IMMUTABLE, \Doctrine\DBAL\ParameterType::INTEGER],
        );
    }

    /** Le verrou d’univers précède cette lecture courante pour sérialiser deux publications concurrentes. */
    public function voraclysOverlapsUnderLock(Universe $universe, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        return $this->voraclysOverlaps($universe, $start, $end, locked: true);
    }

    /** L’aperçu lit sans verrou ; la confirmation relit après le verrou d’univers. */
    public function voraclysOverlaps(Universe $universe, \DateTimeImmutable $start, \DateTimeImmutable $end, int $exceptId = 0, bool $locked = false): bool
    {
        return (bool) $this->em->getConnection()->fetchOne(
            "SELECT id FROM game_event WHERE universe_id = ? AND id <> ? AND type = 'special'
                AND status IN ('planned', 'active') AND starts_at < ? AND ends_at > ?
                AND JSON_EXTRACT(parameters, '$.voraclys') IS NOT NULL LIMIT 1".($locked ? ' FOR UPDATE' : ''),
            [$universe->id, $exceptId, $end, $start],
            [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE],
        );
    }

    public function playerGameEventsPage(PlayerUniverse $membership, \DateTimeImmutable $now, bool $upcoming, int $page): array
    {
        $query = $this->visibleGameEventsQuery($membership, $now)
            ->andWhere('NOT '.$this->nonEmptyJsonValue("JSON_EXTRACT(e.parameters, '$.challenge_id')"))
            ->andWhere($upcoming ? 'e.starts_at > :now' : 'e.starts_at <= :now')
            ->orderBy('e.ends_at', 'ASC')->addOrderBy('e.id', 'ASC');
        $this->skipReplacedVoraclysSieges($query);
        if ($upcoming || !$membership->isPlayerControlled() || !$membership->universe->isAccessible($now)) {
            return $this->eventPage($query, GameEvent::class, $page);
        }

        // Les renforts sont ouverts dès la publication de Northpol, avant la première vague.
        // Réunir les deux calendriers avant le tri et la pagination évite un doublon en page suivante.
        $events = (clone $query)->resetOrderBy()->select("e.id, 'game' AS source, e.starts_at, e.ends_at");
        $calendar = '('.$events->getSQL()." UNION ALL
            SELECT n.id, 'northpol' AS source, n.starts_at, n.delivery_at AS ends_at
            FROM northpol_edition n WHERE n.universe_id = :universe AND n.published_at <= :now AND n.delivery_at > :now) calendar";
        $connection = $this->em->getConnection();
        $params = $events->getParameters();
        $types = $events->getParameterTypes();
        $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$calendar, $params, $types);
        $pages = max(1, (int) ceil($total / 25));
        $page = min($pages, max(1, $page));
        $ordered = $connection->fetchAllAssociative('SELECT * FROM '.$calendar.' ORDER BY ends_at, source, id LIMIT 25 OFFSET '.(($page - 1) * 25), $params, $types);
        $ids = array_column(array_filter($ordered, static fn (array $row): bool => $row['source'] === 'game'), 'id');
        $games = [];
        if ($ids) {
            $query->andWhere('e.id IN (:pageIds)')->setParameter('pageIds', $ids, ArrayParameterType::INTEGER);
            $games = array_column($this->nativeEntities($query, GameEvent::class), null, 'id');
        }
        $rows = [];
        $utc = new \DateTimeZone('UTC');
        foreach ($ordered as $row) {
            if ($row['source'] === 'northpol') {
                $rows[] = ['id' => (int) $row['id'], 'type' => 'northpol', 'name' => 'Défense de Northpol',
                    'description' => 'Les balises de Northpol appellent les flottes alliées. Rejoignez les défenseurs de la planète de glace face aux vagues pirates.',
                    'universe' => $membership->universe, 'startsAt' => new \DateTimeImmutable($row['starts_at'], $utc),
                    'endsAt' => new \DateTimeImmutable($row['ends_at'], $utc)];
            } elseif (isset($games[$row['id']])) {
                $rows[] = $games[$row['id']];
            }
        }
        return compact('rows', 'total', 'page', 'pages');
    }

    public function playerGameEvent(PlayerUniverse $member, \DateTimeImmutable $now, int $id): ?GameEvent
    {
        $query = $this->visibleGameEventsQuery($member, $now)->andWhere('e.id = :id')->setParameter('id', $id)
            ->andWhere('NOT '.$this->nonEmptyJsonValue("JSON_EXTRACT(e.parameters, '$.challenge_id')"));
        return $this->nativeEntities($query, GameEvent::class)[0] ?? null;
    }

    /** Signaux en cours seulement, avec les mêmes droits que le tableau Événements. */
    public function activeVoraclys(PlayerUniverse $member, \DateTimeImmutable $now, bool $pursuingMember = false): array
    {
        $query = $this->visibleGameEventsQuery($member, $now)
            ->andWhere("e.universe_id = :universe AND e.starts_at <= :now AND e.type = 'special'")
            ->andWhere("JSON_EXTRACT(e.parameters, '$.guided_key') IS NOT NULL AND JSON_TYPE(JSON_EXTRACT(e.parameters, '$.voraclys')) = 'OBJECT'")
            ->andWhere('NOT '.$this->nonEmptyJsonValue("JSON_EXTRACT(e.parameters, '$.challenge_id')"))
            ->orderBy('e.ends_at', 'ASC')->addOrderBy('e.id', 'ASC');
        $this->skipReplacedVoraclysSieges($query);
        if ($pursuingMember) {
            $query->andWhere("JSON_UNQUOTE(JSON_EXTRACT(e.parameters, '$.voraclys.phase')) = 'pursuit'")
                ->andWhere("JSON_EXTRACT(e.parameters, '$.voraclys.initiator') = :pursued")
                ->setParameter('pursued', $member->id, \Doctrine\DBAL\ParameterType::INTEGER);
        }
        return $this->nativeEntities($query, GameEvent::class);
    }

    /** La fiche d'un siège reste accessible, mais seule la patrouille ou le cocon figure dans les listes. */
    private function skipReplacedVoraclysSieges(QueryBuilder $query): QueryBuilder
    {
        return $query->andWhere("(JSON_EXTRACT(e.parameters, '$.voraclys.next_patrol') IS NULL
            OR JSON_UNQUOTE(JSON_EXTRACT(e.parameters, '$.voraclys.phase')) = 'cocoon')");
    }

    private function visibleGameEventsQuery(PlayerUniverse $membership, \DateTimeImmutable $now): QueryBuilder
    {
        return $this->em->getConnection()->createQueryBuilder()->from('game_event', 'e')
            ->where('e.status IN (:statuses)')->andWhere('e.visible_to_players = 1')
            ->andWhere("(e.ends_at > :now OR (e.universe_id = :universe AND e.type = 'special'
                AND JSON_EXTRACT(e.parameters, '$.guided_key') IS NOT NULL
                AND JSON_UNQUOTE(JSON_EXTRACT(e.parameters, '$.voraclys.phase')) IN (:huntPhases)))")
            ->setParameter('huntPhases', \App\Service\Voraclys\VoraclysSorties::ACTIVE_PHASES, ArrayParameterType::STRING)
            ->andWhere('(e.universe_id IS NULL OR e.universe_id = :universe)')
            ->setParameter('statuses', ['active', 'planned'], ArrayParameterType::STRING)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)->setParameter('universe', $membership->universe->id);
    }

    public function playerChallengesPage(PlayerUniverse $membership, int $page): array
    {
        $query = $this->playerChallengesQuery($membership, ['scheduled', 'active', 'closed', 'cancelled'])
            ->orderBy('e.scheduled_at', 'DESC')->addOrderBy('e.id', 'DESC');
        return $this->eventPage($query, BoostEvent::class, $page);
    }

    /** @param list<string> $statuses @return list<BoostEvent> Le panneau garde son périmètre actuel, les listes sont bornées. */
    public function playerChallengeEvents(PlayerUniverse $membership, array $statuses, ?int $limit = 50, bool $newestFirst = true): array
    {
        $direction = $newestFirst ? 'DESC' : 'ASC';
        $query = $this->playerChallengesQuery($membership, $statuses)->orderBy('e.scheduled_at', $direction)->addOrderBy('e.id', $direction);
        if ($limit !== null) $query->setMaxResults(max(1, min(50, $limit)));
        return $this->nativeEntities($query, BoostEvent::class);
    }

    private function playerChallengesQuery(PlayerUniverse $membership, array $statuses): QueryBuilder
    {
        return $this->em->getConnection()->createQueryBuilder()->from('boost_event', 'e')
            ->where('e.universe_id = :universe')->andWhere('e.status IN (:statuses)')
            ->andWhere('(e.configuration IS NULL OR e.configuration NOT LIKE :archived)')
            ->andWhere('('.$this->nonEmptyJsonValue("JSON_EXTRACT(e.configuration, '$.guided')").' OR BINARY e.event_key LIKE :weekly)')
            ->setParameter('universe', $membership->universe->id)->setParameter('statuses', $statuses, ArrayParameterType::STRING)
            ->setParameter('archived', '%"archived_at"%')->setParameter('weekly', 'weekly-%');
    }

    /**
     * Reproduit !empty() sur une valeur JSON avant de compter ou paginer les résultats.
     * Les expressions proviennent exclusivement de colonnes et chemins constants, jamais de saisies.
     */
    private function nonEmptyJsonValue(string $value): string
    {
        return "($value IS NOT NULL AND NOT (JSON_TYPE($value) = 'NULL'"
            ." OR (JSON_TYPE($value) IN ('INTEGER', 'DOUBLE') AND $value + 0 = 0)"
            ." OR (JSON_TYPE($value) = 'BOOLEAN' AND $value = 'false')"
            ." OR (JSON_TYPE($value) = 'STRING' AND BINARY JSON_UNQUOTE($value) IN ('', '0'))"
            ." OR (JSON_TYPE($value) IN ('ARRAY', 'OBJECT') AND JSON_LENGTH($value) = 0)))";
    }

    /** @param class-string $class */
    private function eventPage(QueryBuilder $query, string $class, int $page): array
    {
        $total = (int) (clone $query)->select('COUNT(*)')->resetOrderBy()->executeQuery()->fetchOne();
        $pages = max(1, (int) ceil($total / 25));
        $page = min($pages, max(1, $page));
        return ['rows' => $this->nativeEntities($query->setFirstResult(($page - 1) * 25)->setMaxResults(25), $class),
            'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    private function nativeEntities(QueryBuilder $query, string $class): array
    {
        // Le mapping Doctrine conserve les types JSON, dates et associations sans seconde lecture non filtrée.
        $mapping = new ResultSetMappingBuilder($this->em);
        $mapping->addRootEntityFromClassMetadata($class, 'e');
        $native = $this->em->createNativeQuery($query->select('e.*')->getSQL(), $mapping);
        foreach ($query->getParameters() as $name => $value) $native->setParameter($name, $value, $query->getParameterTypes()[$name] ?? null);
        return $native->getResult();
    }

    public function transportReportsFor(?PlayerUniverse $membership, int $page = 1): array
    {
        $query = $this->em->createQueryBuilder()->select('r', 's', 'p')->from(\App\Entity\TransportReport::class, 'r')->join('r.sender', 's')->join('r.recipient', 'p');
        if ($membership) {
            $query->where('r.sender = :member OR r.recipient = :member')->setParameter('member', $membership);
        }
        return $query->orderBy('r.createdAt', 'DESC')->addOrderBy('r.id', 'DESC')->setFirstResult((max(1, $page) - 1) * 50)->setMaxResults(50)->getQuery()->getResult();
    }

    /**
     * @param list<int> $fleetIds
     * @return array<int, array{id: int, removed: bool}> État personnel du rapport par flotte entrante.
     */
    public function incomingTransportReportStates(PlayerUniverse $recipient, array $fleetIds): array
    {
        if ($fleetIds === []) {
            return [];
        }

        // Le propriétaire actuel de la colonie peut voir l'arrivée sans être le
        // destinataire enregistré du fret. Ne charger ni le contenu ni les autres rapports.
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(report.fleet) AS fleetId', 'report.id AS reportId', 'personalArchive.id AS removalId')
            ->from(\App\Entity\TransportReport::class, 'report')
            ->join('report.sender', 'sender')
            ->leftJoin(
                \App\Entity\ReportArchive::class,
                'personalArchive',
                'WITH',
                "personalArchive.playerUniverse = :recipient AND personalArchive.kind = 'economy'
                 AND personalArchive.reportId = report.id AND personalArchive.removedAt IS NOT NULL",
            )
            ->where('IDENTITY(report.fleet) IN (:fleets)')
            ->andWhere('report.recipient = :recipient')
            ->andWhere('sender.universe = :universe')
            ->setParameter('fleets', $fleetIds)
            ->setParameter('recipient', $recipient)
            ->setParameter('universe', $recipient->universe)
            ->getQuery()->getArrayResult();

        $states = [];
        foreach ($rows as $row) {
            $states[(int) $row['fleetId']] = ['id' => (int) $row['reportId'], 'removed' => $row['removalId'] !== null];
        }
        return $states;
    }

    /**
     * @param list<int> $fleetIds
     * @return array<int, array{ships:array, freight:array}> Seules les quantités au départ.
     */
    public function incomingFleetDepartureDetails(PlayerUniverse $recipient, array $fleetIds): array
    {
        if ($fleetIds === []) {
            return [];
        }

        // Relire l’hôte actuel et l’identité au départ dans la même requête. La
        // trace complète (carburant, coordonnées, etc.) ne quitte pas la base.
        $rows = $this->em->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT f.id, JSON_EXTRACT(trace.snapshot, '$.ships') AS ships,
                       JSON_EXTRACT(trace.snapshot, '$.freight') AS freight
                FROM fleet_mission_trace trace
                JOIN fleet f ON f.id = trace.fleet_id AND f.player_universe_id = trace.sender_id
                JOIN planet target ON target.id = f.destination_id AND target.owner_id = trace.recipient_id
                WHERE f.id IN (:fleets)
                  AND trace.universe_id = :universe AND trace.recipient_id = :recipient
                  AND trace.target_was_player = 1 AND trace.mission = f.mission
                  AND f.status = 'traveling' AND f.mission IN ('transport', 'defend', 'orbit')
                  AND (f.mission <> 'transport' OR EXISTS (
                      SELECT 1 FROM transport_report r
                      WHERE r.fleet_id = f.id AND r.sender_id = f.player_universe_id
                        AND r.recipient_id = trace.recipient_id AND r.status = 'traveling'
                  ))
                SQL,
            ['fleets' => $fleetIds, 'universe' => $recipient->universe->id, 'recipient' => $recipient->id],
            ['fleets' => ArrayParameterType::INTEGER],
        );

        $details = [];
        foreach ($rows as $row) {
            $ships = json_decode((string) $row['ships'], true);
            $freight = json_decode((string) $row['freight'], true);
            if (is_array($ships) && array_is_list($ships) && is_array($freight)) {
                $details[(int) $row['id']] = ['ships' => $ships, 'freight' => $freight];
            }
        }
        return $details;
    }

    public function isReportRemoved(PlayerUniverse $membership, string $kind, int $id): bool
    {
        return (bool) $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM report_archive
             WHERE player_universe_id = :member AND kind = :kind AND report_id = :report AND removed_at IS NOT NULL',
            ['member' => $membership->id, 'kind' => $kind, 'report' => $id],
        );
    }

    public function espionageReportsFor(PlayerUniverse $membership, int $limit = 50): array
    {
        return $this->em->createQueryBuilder()
            ->select('r')->from(\App\Entity\EspionageReport::class, 'r')
            ->where("(r.sender = :membership OR (r.detectedBy = :membership AND r.result = 'detected'))")
            ->join('r.sender', 'sender')->andWhere('sender.universe = :universe')->setParameter('universe', $membership->universe)
            ->andWhere(ReportArchiveRepository::notRemovedDql('r.id', 'espionage', ':membership'))
            ->setParameter('membership', $membership)
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults(max(1, min(100, $limit)))
            ->getQuery()->getResult();
    }

    /** Même périmètre pour la détection locale, la présence et la composition exacte. */
    private function espionageShipsOn(Planet $planet): \Doctrine\ORM\QueryBuilder
    {
        $ships = $this->em->createQueryBuilder();
        if ($planet->npcPlanet && $planet->owner === null) {
            $ships->from(\App\Entity\PlanetNpcShip::class, 's')->where('s.planet = :planet');
        } else {
            $ships->from(FleetShip::class, 's')->join('s.fleet', 'f')
                ->where("(f.homePlanet = :planet AND f.status = 'idle') OR (f.destination = :planet AND f.status IN ('orbiting', 'defending'))");
        }
        return $ships->andWhere('s.quantity > 0')->setParameter('planet', $planet);
    }

    public function espionageLocalProbeCount(Planet $planet): int
    {
        return (int) $this->espionageShipsOn($planet)->select('SUM(s.quantity)')
            ->andWhere("s.slug = 'probe'")->getQuery()->getSingleScalarResult();
    }

    /** @return list<array{slug:string,tier:string,quantity:int|string}> */
    public function espionageShipComposition(Planet $planet): array
    {
        return $this->espionageShipsOn($planet)->select('s.slug, s.tier, SUM(s.quantity) AS quantity')
            ->groupBy('s.slug, s.tier')->orderBy('s.slug')->addOrderBy('s.tier')->getQuery()->getArrayResult();
    }

    /** L'instantané minimal constate la présence sans charger la composition. */
    public function espionageForcePresence(Planet $planet): array
    {
        $ships = $this->espionageShipsOn($planet)->select('1')->setMaxResults(1);
        $defenses = $this->em->createQueryBuilder()->select('1')->from(\App\Entity\PlanetDefense::class, 'd')
            ->where('d.planet = :planet AND d.quantity > 0')->setParameter('planet', $planet)->setMaxResults(1);

        return [
            'fleets' => $ships->getQuery()->getOneOrNullResult() !== null,
            'defenses' => $defenses->getQuery()->getOneOrNullResult() !== null,
        ];
    }

    /** @return list<array{id: int, createdAt: \DateTimeImmutable, targetName: string}> */
    public function recentEspionageReportOptions(PlayerUniverse $membership): array
    {
        // Seul le nom affiché dans Rapports est lu, sans charger les données de la sonde.
        return $this->em->createQueryBuilder()
            ->select('r.id', 'r.createdAt', 'target.name AS targetName')
            ->from(\App\Entity\EspionageReport::class, 'r')
            ->join('r.target', 'target')
            ->where('r.sender = :membership')
            ->andWhere(ReportArchiveRepository::notRemovedDql('r.id', 'espionage', ':membership'))
            ->setParameter('membership', $membership)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(20)
            ->getQuery()->getArrayResult();
    }

    public function combatReportVisible(PlayerUniverse $membership, int $id): bool
    {
        return $this->em->getConnection()->fetchOne(
            'SELECT 1 '.CombatReportAccess::SOURCE.' WHERE r.id = :id AND '.CombatReportAccess::VISIBLE,
            ['id' => $id, 'member' => $membership->id, 'universe' => $membership->universe->id],
        ) !== false;
    }

    public function combatLogsFor(PlayerUniverse $membership, int $limit = 50): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT r.id '.CombatReportAccess::SOURCE.' WHERE '.CombatReportAccess::VISIBLE."
            AND NOT EXISTS (SELECT 1 FROM report_archive a WHERE a.report_id = r.id AND a.kind = 'combat'
                            AND a.player_universe_id = :member AND a.removed_at IS NOT NULL)
            ORDER BY r.resolved_at DESC, r.id DESC LIMIT " .max(1, min(100, $limit)),
            ['member' => $membership->id, 'universe' => $membership->universe->id],
        );

        return $ids === [] ? [] : $this->em->getRepository(CombatLog::class)
            ->findBy(['id' => $ids], ['resolvedAt' => 'DESC', 'id' => 'DESC']);
    }

    /** @return list<PlanetResource> */
    public function workingProductionStocks(Planet $planet): array
    {
        // La lecture courante sérialise aussi deux règlements dans des transactions ayant
        // déjà lu l’ancien stock. Préserver une dépense locale encore en attente du flush.
        $rows = $this->em->createQueryBuilder()
            ->select('r, r.currentStock AS stock, r.lastUpdatedAt AS anchor')->from(PlanetResource::class, 'r')
            ->where('r.planet = :planet')->setParameter('planet', $planet)->orderBy('r.id', 'ASC')
            ->getQuery()->setLockMode(\Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE)->getResult();
        $stocks = [];
        foreach ($rows as $row) {
            $resource = $row[0];
            $unit = $this->em->getUnitOfWork();
            $original = $unit->getOriginalEntityData($resource);
            if ($resource->currentStock == $original['currentStock'] && $resource->lastUpdatedAt == $original['lastUpdatedAt']) {
                $resource->currentStock = $row['stock'];
                $resource->lastUpdatedAt = $row['anchor'];
                // Le dépôt du fret et celui du carburant peuvent se suivre sans flush.
                // Seules ces deux valeurs propres ont été relues sous verrou : elles
                // deviennent la référence du prochain contrôle et du calcul des changements.
                $unit->setOriginalEntityProperty(spl_object_id($resource), 'currentStock', $resource->currentStock);
                $unit->setOriginalEntityProperty(spl_object_id($resource), 'lastUpdatedAt', $resource->lastUpdatedAt);
            } elseif ($row['stock'] != $original['currentStock'] || $row['anchor'] != $original['lastUpdatedAt']) {
                throw new \DomainException('Les stocks de la colonie ont changé. Rechargez avant de réessayer.');
            }
            $stocks[] = $resource;
        }
        return $stocks;
    }

    /** @return list<PlanetResource> Lecture courante pour un dépôt sous verrou de planète. */
    public function lockedPlanetResources(Planet $planet): array
    {
        return $this->em->createQueryBuilder()->select('resource')->from(PlanetResource::class, 'resource')
            ->where('resource.planet = :planet')->setParameter('planet', $planet)->orderBy('resource.id', 'ASC')
            ->getQuery()->setLockMode(\Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE)
            ->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)->getResult();
    }

    /** La trace fige la cible au départ, même après un rappel ou un changement de propriétaire. */
    public function hasRecentAttack(PlayerUniverse $sender, PlayerUniverse $recipient, \DateTimeImmutable $at): bool
    {
        return (bool) $this->em->createQueryBuilder()
            ->select('t.id')->from(\App\Entity\FleetMissionTrace::class, 't')
            ->where('t.universe = :universe AND t.sender = :sender AND t.recipient = :recipient')
            ->andWhere('t.mission = :mission AND t.targetWasPlayer = true')
            ->andWhere('t.departedAt > :start AND t.departedAt <= :end')
            ->setParameter('universe', $recipient->universe)->setParameter('sender', $sender)
            ->setParameter('recipient', $recipient)->setParameter('mission', 'attack')
            ->setParameter('start', $at->modify('-86400 seconds'))->setParameter('end', $at)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    public function planets(Universe $u, ?PlayerUniverse $owner = null, bool $freeOnly = false, ?array $owners = null, bool $refresh = false): array
    {
        $q = $this->em->createQueryBuilder()->select('p', 's', 'g')->from(Planet::class, 'p')->join('p.solarSystem', 's')->join('s.galaxy', 'g')->where('g.universe = :u')->setParameter('u', $u)->orderBy('p.id', 'ASC');
        if ($owner) {
            $q->andWhere('p.owner = :owner')->setParameter('owner', $owner)->orderBy('p.acquiredAt', 'ASC')->addOrderBy('p.id', 'ASC');
        }
        if ($owners !== null) {
            $q->andWhere('p.owner IN (:owners)')->setParameter('owners', $owners);
        }
        if ($freeOnly) {
            $q->andWhere('p.owner IS NULL');
        }
        $query = $q->getQuery();
        if ($refresh) {
            $query->setHint(Query::HINT_REFRESH, true);
        }
        return $query->getResult();
    }

    /** @return list<Planet> */
    public function colonyChoices(PlayerUniverse $owner): array
    {
        return $owner->orderedColonies($this->planets($owner->universe, $owner));
    }

    /** Identifiants publics d’une seule galaxie, dans l’ordre des coordonnées affichées. */
    public function systemIdsForRoaming(Universe $universe, int $galaxy): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT s.id FROM solar_system s JOIN galaxy g ON g.id = s.galaxy_id
             WHERE g.universe_id = ? AND g.id = ? ORDER BY s.coord_y, s.coord_x, s.id',
            [$universe->id, $galaxy],
        ));
    }

    public function systems(Universe $u): array
    {
        return $this->em->createQueryBuilder()->select('s', 'g')->from(SolarSystem::class, 's')->join('s.galaxy', 'g')->where('g.universe = :u')->setParameter('u', $u)->orderBy('s.id', 'ASC')->getQuery()->getResult();
    }

    /** @return list<Planet> Page de l’Observatoire, dans le même périmètre que son compteur. */
    public function observedColonies(Universe $universe, int $offset, int $limit): array
    {
        return $this->em->createQueryBuilder()
            ->select('p', 'owner', 's', 'g')->from(Planet::class, 'p')
            ->join('p.owner', 'owner')->join('p.solarSystem', 's')->join('s.galaxy', 'g')
            ->where('owner.universe = :universe')->setParameter('universe', $universe)
            ->orderBy('p.id', 'ASC')->setFirstResult($offset)->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /** @return list<int> */
    public function discoveredSystemIds(PlayerUniverse $viewer): array
    {
        return array_map('intval', $this->em->createQueryBuilder()
            ->select('s.id')->from(PlayerDiscovery::class, 'd')
            ->join('d.solarSystem', 's')->join('s.galaxy', 'g')
            ->where('d.playerUniverse = :viewer AND g.universe = :universe')
            ->setParameter('viewer', $viewer)->setParameter('universe', $viewer->universe)
            ->getQuery()->getSingleColumnResult());
    }

    /** Identités des seuls commandants dont au moins une colonie est découverte dans cet univers. */
    public function discoveredCommanders(PlayerUniverse $viewer): array
    {
        return $this->em->createQueryBuilder()
            ->select('DISTINCT owner.id AS id', 'player.username AS username')
            ->from(Planet::class, 'p')->join('p.owner', 'owner')->join('owner.player', 'player')
            ->join('p.solarSystem', 's')->join('s.galaxy', 'g')
            ->join(PlayerDiscovery::class, 'd', 'WITH', 'd.solarSystem = s AND d.playerUniverse = :viewer')
            ->where('g.universe = :universe')->andWhere('owner.universe = :universe')
            ->setParameter('universe', $viewer->universe)->setParameter('viewer', $viewer)
            ->getQuery()->getArrayResult();
    }

    /**
     * @param list<int>|null $systemIds
     * @param list<int>|null $ownerIds
     * @return list<Planet>
     */
    public function discoveredPlanets(PlayerUniverse $membership, ?array $systemIds = null, ?array $ownerIds = null, bool $occupiedOnly = false): array
    {
        if ($systemIds === [] || $ownerIds === []) {
            return [];
        }
        // La découverte et l’univers sont filtrés en base, avant toute sérialisation.
        $query = $this->em->createQueryBuilder()->select('p', 's', 'g', 'owner', 'player', 'former')->from(Planet::class, 'p')->join('p.solarSystem', 's')->join('s.galaxy', 'g')->leftJoin('p.owner', 'owner')->leftJoin('owner.player', 'player')->leftJoin('owner.formerPlayer', 'former')->join(PlayerDiscovery::class, 'd', 'WITH', 'd.solarSystem = s AND d.playerUniverse = :membership')->where('g.universe = :universe')->setParameter('membership', $membership)->setParameter('universe', $membership->universe);
        if ($occupiedOnly) {
            $query->andWhere('p.npcPlanet = true OR p.owner IS NOT NULL');
        }
        if ($ownerIds !== null) {
            $query->andWhere('owner.id IN (:owners)')->andWhere('owner.universe = :universe')->setParameter('owners', $ownerIds);
        }
        if ($systemIds !== null) {
            $query->andWhere('s.id IN (:systems)')->setParameter('systems', $systemIds);
        }
        return $query->orderBy('p.id', 'ASC')->getQuery()->getResult();
    }

    /**
     * @param list<string> $missions
     * @return list<Fleet>
     */
    public function incomingFleets(PlayerUniverse $viewer, array $missions): array
    {
        // Limiter la lecture aux arrivées étrangères vers les colonies actuellement
        // possédées, dans l’univers de la session. Les retours restent dans les vols du propriétaire.
        return $this->em->createQueryBuilder()
            ->select('f', 'sender', 'senderPlayer', 'target', 'targetSystem', 'targetGalaxy', 'home', 'homeSystem', 'homeGalaxy')
            ->from(Fleet::class, 'f')->join('f.destination', 'target')
            ->join('f.playerUniverse', 'sender')->leftJoin('sender.player', 'senderPlayer')
            ->join('target.solarSystem', 'targetSystem')->join('targetSystem.galaxy', 'targetGalaxy')
            ->join('f.homePlanet', 'home')->join('home.solarSystem', 'homeSystem')->join('homeSystem.galaxy', 'homeGalaxy')
            ->where('target.owner = :viewer')->andWhere('sender.universe = :universe')
            ->andWhere('f.playerUniverse <> :viewer')->andWhere('f.mission IN (:missions)')
            ->andWhere('(f.status = :traveling OR (f.mission = :orbit AND f.status = :pending))')
            ->setParameter('viewer', $viewer)->setParameter('universe', $viewer->universe)
            ->setParameter('missions', $missions)->setParameter('traveling', 'traveling')
            ->setParameter('orbit', 'orbit')->setParameter('pending', 'orbit_pending')
            ->orderBy('f.arrivalAt', 'ASC')->addOrderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    public function lockCombatEvent(int $id): ?CombatEvent
    {
        return $this->em->createQueryBuilder()->select('e')->from(CombatEvent::class, 'e')
            ->where('e.id = :id')->setParameter('id', $id)->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** @return list<int> Participations susceptibles de recevoir une récompense dans un combat ordinaire. */
    public function possibleCombatRewardMembers(int $eventId): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT p.player_universe_id FROM combat_participant p JOIN fleet f ON f.id = p.fleet_id
             WHERE p.combat_event_id = ? AND ((p.role = 'attacker' AND f.mission IN ('attack', 'conquer'))
                OR (p.role = 'defender' AND f.mission = 'defend')) ORDER BY p.player_universe_id",
            [$eventId],
        ));
    }

    public function earliestTravelingFleetArrival(Planet $planet): ?\DateTimeImmutable
    {
        $arrival = $this->em->getConnection()->fetchOne(
            "SELECT MIN(arrival_at) FROM fleet WHERE destination_id = ? AND status = 'traveling'",
            [$planet->id],
        );

        return $arrival === null ? null : new \DateTimeImmutable($arrival, new \DateTimeZone('UTC'));
    }

    /** @return list<Fleet> */
    public function planetHasActiveFleet(Planet $planet): bool
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(f.id)')->from(Fleet::class, 'f')->where('(f.homePlanet = :planet OR f.destination = :planet OR f.returnPlanet = :planet)')->andWhere('f.status NOT IN (:finished)')->setParameter('planet', $planet)->setParameter('finished', ['idle', 'completed', 'failed'])->getQuery()->getSingleScalarResult() > 0;
    }

    /** @return list<Fleet> */
    public function orbitRequestsFor(PlayerUniverse $viewer, ?Planet $colony = null): array
    {
        $query = $this->em->createQueryBuilder()->select('f', 'sender', 'target')->from(Fleet::class, 'f')
            ->join('f.playerUniverse', 'sender')->join('f.destination', 'target')
            ->where('sender.universe = :universe')->andWhere('f.mission = :mission')
            ->andWhere('f.status IN (:statuses)')->andWhere('(sender = :viewer OR target.owner = :viewer)')
            ->setParameter('universe', $viewer->universe)->setParameter('viewer', $viewer)
            ->setParameter('mission', 'orbit')->setParameter('statuses', ['traveling', 'orbit_pending']);
        if ($colony) {
            // Une orbite personnelle est classée côté départ, même si sa destination appartient au même empire.
            $query->andWhere('((sender = :viewer AND f.homePlanet = :colony) OR (sender <> :viewer AND target = :colony AND target.owner = :viewer))')
                ->setParameter('colony', $colony);
        }
        return $query->orderBy('f.arrivalAt', 'ASC')->addOrderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    /** @return array{count:int, colony:?int} Demandes reçues et première colonie à ouvrir depuis le menu. */
    public function orbitDecisionsDue(PlayerUniverse $viewer, \DateTimeImmutable $now): array
    {
        if (!$viewer->isPlayerControlled() || $viewer->player->lockedAt !== null) {
            return ['count' => 0, 'colony' => null];
        }
        // Compter dans l’univers du destinataire sans charger les flottes ni les découvertes.
        // Les anciennes demandes à l’arrivée restent recevables sans date limite.
        $row = $this->em->getConnection()->fetchAssociative(<<<'SQL'
            SELECT COUNT(*) OVER () AS total, f.destination_id AS colony
            FROM fleet f
            JOIN planet target ON target.id = f.destination_id
            JOIN solar_system ts ON ts.id = target.solar_system_id
            JOIN galaxy tg ON tg.id = ts.galaxy_id
            JOIN planet home ON home.id = f.home_planet_id
            JOIN solar_system hs ON hs.id = home.solar_system_id
            JOIN galaxy hg ON hg.id = hs.galaxy_id
            JOIN player_universe sender ON sender.id = f.player_universe_id
            WHERE target.owner_id = :viewer AND sender.id <> :viewer
              AND tg.universe_id = :universe AND hg.universe_id = :universe AND sender.universe_id = :universe
              AND f.mission = 'orbit' AND (
                (f.status = 'orbit_pending' AND JSON_EXTRACT(f.navigation, '$.orbit_request.version') IS NULL)
                OR (f.status = 'traveling' AND f.arrival_at > :now
                    AND JSON_EXTRACT(f.navigation, '$.orbit_request.version') = 1
                    AND JSON_VALUE(f.navigation, '$.orbit_request.status') = 'pending'
                    AND JSON_EXTRACT(f.navigation, '$.orbit_request.recipient_id') = :viewer
                    AND JSON_EXTRACT(f.navigation, '$.orbit_request.planet_id') = target.id)
              )
            ORDER BY f.arrival_at IS NULL, f.arrival_at, f.id LIMIT 1
            SQL, ['viewer' => $viewer->id, 'universe' => $viewer->universe->id,
                'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);

        return $row ? ['count' => (int) $row['total'], 'colony' => (int) $row['colony']] : ['count' => 0, 'colony' => null];
    }

    public function activeFleetsInUniverse(Universe $universe, ?Galaxy $galaxy = null): array
    {
        $query = $this->em->createQueryBuilder()->select(
            'f',
            'pu',
            'fleetOwner',
            'home',
            'homeSystem',
            'homeGalaxy',
            'destination',
            'destinationSystem',
            'destinationGalaxy',
            'directSystem',
            'directGalaxy'
        )->from(Fleet::class, 'f')->join('f.playerUniverse', 'pu')->leftJoin('pu.player', 'fleetOwner')->join('f.homePlanet', 'home')->join('home.solarSystem', 'homeSystem')->join('homeSystem.galaxy', 'homeGalaxy')->leftJoin('f.destination', 'destination')->leftJoin('destination.solarSystem', 'destinationSystem')->leftJoin('destinationSystem.galaxy', 'destinationGalaxy')->leftJoin('f.destinationSystem', 'directSystem')->leftJoin('directSystem.galaxy', 'directGalaxy')->where('pu.universe = :universe')->andWhere('f.status IN (:statuses)')->setParameter('universe', $universe)->setParameter('statuses', [
            'traveling',
            'returning',
            'attacking',
            'defending',
            'orbiting',
            'orbit_pending',
            'occupying',
            'station_waiting',
        ]);
        if ($galaxy !== null) {
            // Les stationnements et les sorties du Centre peuvent partir d’un système enregistré dans la navigation.
            // FleetVisibility résout leurs véritables extrémités, y compris les anciens formats.
            $query->andWhere('(homeGalaxy = :galaxy OR destinationGalaxy = :galaxy OR directGalaxy = :galaxy OR f.mission IN (:specialMissions))')
                ->setParameter('galaxy', $galaxy)
                ->setParameter('specialMissions', ['station', \App\Service\Guild\GuildCommandSortieDeparture::MISSION]);
        }
        return $query->orderBy('f.arrivalAt', 'ASC')->addOrderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    /** @return array<int,\App\Entity\CombatEvent> */
    public function fleetCombatEvents(PlayerUniverse $membership, array $fleets): array
    {
        if ($fleets === []) {
            return [];
        }
        // Conserver le premier participant historique utilisé par la vue existante.
        $participants = $this->em->createQueryBuilder()->select('participant', 'event')->from(\App\Entity\CombatParticipant::class, 'participant')->join('participant.combatEvent', 'event')->join('participant.fleet', 'fleet')->join('event.planet', 'planet')->join('planet.solarSystem', 'system')->join('system.galaxy', 'galaxy')->where('fleet IN (:fleets)')->andWhere('fleet.playerUniverse = :membership')->andWhere('galaxy.universe = :universe')->andWhere('event.status = :pending')->andWhere('participant.id = (SELECT MIN(firstParticipant.id) FROM App\Entity\CombatParticipant firstParticipant WHERE firstParticipant.fleet = fleet)')->setParameter('fleets', $fleets)->setParameter('membership', $membership)->setParameter('universe', $membership->universe)->setParameter('pending', 'pending')->getQuery()->getResult();
        $events = [];
        foreach ($participants as $participant) {
            $events[$participant->fleet->id] = $participant->combatEvent;
        }
        return $events;
    }

    /** Sous verrou de participation. Éviter de charger des ordres qui pourraient devenir périmés avant la reprise. */
    public function queueNeedsSettlement(PlayerUniverse $membership, \DateTimeImmutable $now): bool
    {
        $row = $this->em->getConnection()->fetchAssociative(<<<'SQL'
            SELECT MIN(TIMESTAMPADD(SECOND, duration_seconds, started_at)) AS next_finish,
                   COUNT(CASE WHEN queue_type = 'research' THEN 1 END) AS research_count,
                   COUNT(CASE WHEN queue_type = 'research' THEN started_at END) AS running_research
            FROM queue_item WHERE player_universe_id = ?
            SQL, [$membership->id]);

        // Plusieurs recherches historiques peuvent encore être actives. Une attente seule exige un démarrage.
        return ((int) $row['research_count'] > 0 && (int) $row['running_research'] === 0)
            || ($row['next_finish'] !== null && new \DateTimeImmutable($row['next_finish'], new \DateTimeZone('UTC')) <= $now);
    }

    public function queue(Planet $p, ?string $type = null): array
    {
        return $this->all(QueueItem::class, $type ? ['planet' => $p, 'queueType' => $type] : ['planet' => $p]);
    }

    /** @return array<int,int> */
    public function queueCounts(PlayerUniverse $membership, array $planets): array
    {
        // Des identifiants fournis ne suffisent pas : borner aussi aux colonies possédées dans cet univers.
        if ($planets === []) {
            return [];
        }
        $rows = $this->em->createQueryBuilder()->select('IDENTITY(q.planet) AS planetId', 'COUNT(q.id) AS total')->from(QueueItem::class, 'q')->join('q.planet', 'p')->join('p.solarSystem', 's')->join('s.galaxy', 'g')->where('p IN (:planets)')->andWhere('p.owner = :membership')->andWhere('g.universe = :universe')->setParameter('planets', $planets)->setParameter('membership', $membership)->setParameter('universe', $membership->universe)->groupBy('q.planet')->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['planetId']] = (int) $row['total'];
        }
        return $counts;
    }

    /**
     * Colonnes d’affichage seulement, dans les limites des files validées à l’ajout.
     * @param list<Planet> $planets
     * @return list<array{id: int, originId: int, ownerId: ?int, kind: string, slug: string, tier: string, level: ?int, quantity: int, duration: int, started: ?\DateTimeImmutable}>
     */
    public function comparisonQueueRows(PlayerUniverse $membership, array $planets): array
    {
        if ($planets === []) {
            return [];
        }

        // Les queues locales d’une colonie perdue ne sont pas accessibles.
        // Une recherche commune reste propre à l’empire, mais sa provenance n’est plus affichable.
        return $this->em->createQueryBuilder()
            ->select('q.id AS id', 'IDENTITY(q.planet) AS originId', 'IDENTITY(p.owner) AS ownerId')
            ->addSelect('q.queueType AS kind', 'q.itemSlug AS slug', 'q.tier AS tier', 'q.itemLevel AS level')
            ->addSelect('q.quantity AS quantity', 'q.durationSeconds AS duration', 'q.startedAt AS started')
            ->from(QueueItem::class, 'q')
            ->join('q.planet', 'p')
            ->join('p.solarSystem', 's')
            ->join('s.galaxy', 'g')
            ->where('q.playerUniverse = :membership')
            ->andWhere('g.universe = :universe')
            ->andWhere('(q.queueType = :research OR (q.queueType IN (:local) AND p.owner = :membership AND p IN (:planets)))')
            ->setParameter('membership', $membership)
            ->setParameter('universe', $membership->universe)
            ->setParameter('research', 'research')
            ->setParameter('local', ['building', 'shipyard'])
            ->setParameter('planets', $planets)
            ->orderBy('q.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /** @return list<QueueItem> */
    public function researchQueue(PlayerUniverse $membership): array
    {
        // L’ordre est commun aux colonies de la participation, indépendamment de la planète affichée.
        return $this->all(QueueItem::class, ['playerUniverse' => $membership, 'queueType' => 'research'], ['id' => 'ASC']);
    }

    public function levels(string $class, array $criteria): array
    {
        $levels = [];
        foreach ($this->all($class, $criteria) as $row) {
            $levels[$row->slug] = $row->level;
        }
        return $levels;
    }

    /** @return array<string,array<string,int>> */
    /** Niveau acquis issu d’une lecture scalaire, jamais d’une entité déjà chargée avant le verrou. */
    public function technologyLevel(PlayerUniverse $member, string $slug, string $tier): int
    {
        $level = $this->em->createQueryBuilder()
            ->select('t.level')
            ->from(\App\Entity\PlayerTechnology::class, 't')
            ->where('t.playerUniverse = :member AND t.slug = :slug AND t.tier = :tier')
            ->setParameter('member', $member)
            ->setParameter('slug', $slug)
            ->setParameter('tier', $tier)
            ->getQuery()
            ->getOneOrNullResult(\Doctrine\ORM\AbstractQuery::HYDRATE_SINGLE_SCALAR);

        return (int) $level;
    }

    /**
     * @param list<Planet> $planets Colonies déjà sélectionnées dans le périmètre autorisé.
     * @return array<int, array<string, array<string, int>>>
     */
    public function buildingLevelsByPlanet(array $planets): array
    {
        if ($planets === []) {
            return [];
        }

        // Ne pas inscrire chaque bâtiment au suivi des modifications des transactions suivantes.
        $rows = $this->em->getConnection()->executeQuery(
            'SELECT id, planet_id, slug, tier, level FROM planet_building WHERE planet_id IN (?) ORDER BY id',
            [array_column($planets, 'id')],
            [ArrayParameterType::INTEGER],
        );
        $work = $this->em->getUnitOfWork();
        $levels = [];
        foreach ($rows->iterateAssociative() as $row) {
            // Une livraison peut déjà avoir modifié le niveau en mémoire avant le prochain flush.
            $managed = $work->tryGetById($row['id'], PlanetBuilding::class);
            $level = $managed && !$this->em->isUninitializedObject($managed) ? $managed->level : (int) $row['level'];
            $levels[(int) $row['planet_id']][$row['slug']][$row['tier']] = $level;
        }
        return $levels;
    }

    public function levelsByTier(string $class, array $criteria): array
    {
        if ($class === PlanetBuilding::class && count($criteria) === 1 && ($criteria['planet'] ?? null) instanceof Planet) {
            $planet = $criteria['planet'];
            return $this->buildingLevelsByPlanet([$planet])[$planet->id] ?? [];
        }
        $levels = [];
        foreach ($this->all($class, $criteria) as $row) {
            $levels[$row->slug][$row->tier] = $row->level;
        }
        return $levels;
    }

    public function messageContacts(PlayerUniverse $viewer): array
    {
        // Réunir les deux sens des échanges privés ; les canaux guilde et Global ne sont pas des contacts privés.
        $rows = $this->em->createQueryBuilder()->select('IDENTITY(m.sender) AS senderId, IDENTITY(m.recipient) AS recipientId, MAX(m.id) AS latest, SUM(CASE WHEN m.recipient = :viewer AND m.readAt IS NULL THEN 1 ELSE 0 END) AS unread')->from(\App\Entity\SocialMessage::class, 'm')->where('m.guild IS NULL')->andWhere('m.recipient IS NOT NULL')->andWhere('(m.sender = :viewer OR m.recipient = :viewer)')->setParameter('viewer', $viewer)->groupBy('m.sender, m.recipient')->getQuery()->getArrayResult();
        $contacts = [];
        $peerIds = [];
        foreach ($rows as $row) {
            $peerIds[] = (int) $row['senderId'] === $viewer->id ? (int) $row['recipientId'] : (int) $row['senderId'];
        }
        $memberships = [];
        if ($peerIds !== []) {
            $peers = $this->em->createQueryBuilder()->select('m', 'p', 'former')->from(PlayerUniverse::class, 'm')->leftJoin('m.player', 'p')->leftJoin('m.formerPlayer', 'former')->where('m.universe = :universe')->andWhere('m.id IN (:ids)')->setParameter('universe', $viewer->universe)->setParameter('ids', array_unique($peerIds))->getQuery()->getResult();
            foreach ($peers as $peer) {
                $memberships[$peer->id] = $peer;
            }
        }
        foreach ($rows as $row) {
            $id = (int) $row['senderId'] === $viewer->id ? (int) $row['recipientId'] : (int) $row['senderId'];
            if (!isset($memberships[$id])) {
                continue;
            }
            $contacts[$id] ??= ['member' => $memberships[$id], 'unread' => 0, 'latest' => 0];
            $contacts[$id]['unread'] += (int) $row['unread'];
            $contacts[$id]['latest'] = max($contacts[$id]['latest'], (int) $row['latest']);
        }
        $contacts = array_filter($contacts, static fn(array $contact): bool => $contact['member']?->universe->id === $viewer->universe->id);
        usort($contacts, static fn(array $a, array $b): int => [(int) ($b['unread'] > 0), $b['latest']] <=> [(int) ($a['unread'] > 0), $a['latest']]);
        if ($contacts === []) {
            return [];
        }

        // Lire uniquement l’horodatage des identifiants privés autorisés par les contacts
        // ci-dessus. Le contenu ne doit jamais être ajouté au fragment de notifications.
        $latestDates = $this->em->createQueryBuilder()->select('message.id AS id', 'message.createdAt AS sentAt')
            ->from(\App\Entity\SocialMessage::class, 'message')
            ->where('message.id IN (:ids)')->andWhere('message.guild IS NULL AND message.recipient IS NOT NULL')
            ->andWhere('(message.sender = :viewer OR message.recipient = :viewer)')
            ->setParameter('ids', array_column($contacts, 'latest'))->setParameter('viewer', $viewer)
            ->getQuery()->getArrayResult();
        $latestById = array_column($latestDates, 'sentAt', 'id');
        foreach ($contacts as &$contact) {
            $contact['sentAt'] = $latestById[$contact['latest']] ?? null;
        }
        unset($contact);
        return $contacts;
    }

    public function searchMessageRecipients(PlayerUniverse $viewer, string $query): array
    {
        if (mb_strlen($query) < 2) {
            return [];
        }
        return $this->em->createQueryBuilder()->select('m', 'p')->from(PlayerUniverse::class, 'm')->join('m.player', 'p')->where('m.universe = :universe')->andWhere('m != :viewer')->andWhere("LOWER(p.username) LIKE :query ESCAPE '!' ")->setParameter('universe', $viewer->universe)->setParameter('viewer', $viewer)->setParameter('query', '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query)) . '%')->orderBy('p.username', 'ASC')->setMaxResults(20)->getQuery()->getResult();
    }

    public function unreadGuildMessageCount(PlayerUniverse $viewer, \App\Entity\Guild $guild, int $lastRead): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(\App\Entity\SocialMessage::class, 'm')->where('m.guild = :guild')->andWhere('m.sender != :viewer')->andWhere('m.id > :lastRead')->setParameter('guild', $guild)->setParameter('viewer', $viewer)->setParameter('lastRead', $lastRead)->getQuery()->getSingleScalarResult();
    }

    public function privateConversation(PlayerUniverse $a, PlayerUniverse $b, int $limit = 100): array
    {
        $rows = $this->em->createQueryBuilder()->select('m')->from(\App\Entity\SocialMessage::class, 'm')->where('m.guild IS NULL')->andWhere('((m.sender = :a AND m.recipient = :b) OR (m.sender = :b AND m.recipient = :a))')->setParameter('a', $a)->setParameter('b', $b)->orderBy('m.createdAt', 'DESC')->addOrderBy('m.id', 'DESC')->setMaxResults(max(1, min(500, $limit)))->getQuery()->getResult();
        return array_reverse($rows);
    }

    public function markPrivateConversationRead(PlayerUniverse $reader, PlayerUniverse $sender, \DateTimeImmutable $readAt): int
    {
        return $this->em->createQueryBuilder()->update(\App\Entity\SocialMessage::class, 'm')->set('m.readAt', ':readAt')->where('m.recipient = :reader')->andWhere('m.sender = :sender')->andWhere('m.readAt IS NULL')->setParameter('readAt', $readAt)->setParameter('reader', $reader)->setParameter('sender', $sender)->getQuery()->execute();
    }

    public function unreadPrivateMessageCount(PlayerUniverse $recipient): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(\App\Entity\SocialMessage::class, 'm')->where('m.recipient = :recipient')->andWhere('m.readAt IS NULL')->setParameter('recipient', $recipient)->getQuery()->getSingleScalarResult();
    }

    public function globalConversation(Universe $universe, int $limit = 100): array
    {
        $rows = $this->em->createQueryBuilder()->select('m', 'sender', 'player')->from(\App\Entity\SocialMessage::class, 'm')->join('m.sender', 'sender')->leftJoin('sender.player', 'player')->where('m.guild IS NULL')->andWhere('m.recipient IS NULL')->andWhere('sender.universe = :universe')->setParameter('universe', $universe)->orderBy('m.createdAt', 'DESC')->addOrderBy('m.id', 'DESC')->setMaxResults(max(1, min(500, $limit)))->getQuery()->getResult();
        return array_reverse($rows);
    }

    public function guildConversation(\App\Entity\Guild $guild, int $limit = 100): array
    {
        $rows = $this->em->createQueryBuilder()->select('m')->from(\App\Entity\SocialMessage::class, 'm')->where('m.guild = :guild')->setParameter('guild', $guild)->orderBy('m.createdAt', 'DESC')->addOrderBy('m.id', 'DESC')->setMaxResults(max(1, min(500, $limit)))->getQuery()->getResult();
        return array_reverse($rows);
    }

    public function activeUniverses(): array
    {
        return $this->all(Universe::class, ['status' => 'active'], ['id' => 'ASC']);
    }

    /** @return list<int> Identifiants actifs, à relever avant la transaction de rotation. */
    public function activeUniverseIds(): array
    {
        return array_map('intval', $this->em->createQueryBuilder()
            ->select('u.id')->from(Universe::class, 'u')->where('u.status = :status')
            ->setParameter('status', 'active')->orderBy('u.id', 'ASC')->getQuery()->getSingleColumnResult());
    }

    /** @return list<int> */
    public function universeIdsWithFeature(string $key, bool $legacyDefault): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            "SELECT id FROM universe WHERE COALESCE(JSON_UNQUOTE(JSON_EXTRACT(game_settings, ?)), ?) = 'true'",
            ['$.features.'.$key, $legacyDefault ? 'true' : 'false'],
        );
        return array_map('intval', $ids);
    }

    /** @return iterable<OutboxMessage> Échéances de cet univers dont le relais a déjà consommé le message. */
    public function missingForgottenEmpireMessages(int $universeId): iterable
    {
        $rows = $this->em->getConnection()->iterateAssociative(
            "SELECT pending.* FROM (
                SELECT 'occupation' AS kind, o.id AS target_id, o.dispatch_token AS token, COALESCE(o.next_check_at, o.capture_at) AS due_at
                FROM planet_occupation o JOIN player_universe m ON m.id = o.occupant_id
                WHERE m.universe_id = ? AND o.status = 'active' AND o.final_enabled = 1
                UNION ALL
                SELECT 'reconstruction', r.id, r.dispatch_token, r.next_at
                FROM empire_reconstruction r JOIN player_universe m ON m.id = r.membership_id
                JOIN planet p ON p.id = r.planet_id AND p.owner_id = m.id
                WHERE m.universe_id = ? AND m.forgotten_at IS NOT NULL AND r.next_at IS NOT NULL
            ) pending WHERE NOT EXISTS (
                SELECT 1 FROM outbox_message q WHERE q.kind = pending.kind
                AND q.target_id = pending.target_id AND q.token = pending.token
            )",
            [$universeId, $universeId],
        );
        foreach ($rows as $row) {
            $message = new OutboxMessage();
            $message->kind = $row['kind'];
            $message->targetId = (int) $row['target_id'];
            $message->token = $row['token'];
            $message->dueAt = new \DateTimeImmutable($row['due_at'], new \DateTimeZone('UTC'));
            yield $message;
        }
    }

    /** @param list<int> $ids @return list<Universe> */
    public function lockActiveUniversesForRotation(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        // Les lectures précédant ce verrou doivent être verrouillantes. Une lecture
        // ordinaire avant ce verrou figerait un instantané ignorant la rotation déjà inscrite.
        return $this->em->createQueryBuilder()->select('u')->from(Universe::class, 'u')
            ->where('u.id IN (:ids)')->andWhere('u.status = :status')
            ->setParameter('ids', $ids)->setParameter('status', 'active')->orderBy('u.id', 'ASC')
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    /** @return array{events: list<int>, members: list<int>} Lignes à verrouiller pour les clôtures de cet instant. */
    public function closingBoostLockIds(\DateTimeImmutable $now): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT DISTINCT e.id, c.player_universe_id
             FROM boost_event e LEFT JOIN boost_event_contribution c ON c.event_id = e.id
             WHERE e.status = 'active' AND e.ends_at <= ? ORDER BY e.id, c.player_universe_id",
            [$now], [Types::DATETIME_IMMUTABLE],
        );
        $events = $members = [];
        foreach ($rows as $row) {
            $events[(int) $row['id']] = (int) $row['id'];
            if ($row['player_universe_id'] !== null) {
                $members[(int) $row['player_universe_id']] = (int) $row['player_universe_id'];
            }
        }
        sort($members, SORT_NUMERIC);

        return ['events' => array_values($events), 'members' => $members];
    }

    /** @param list<int> $ids */
    public function lockRewardMembers(array $ids): void
    {
        if ($ids !== []) {
            $this->em->getConnection()->fetchFirstColumn(
                'SELECT id FROM player_universe WHERE id IN (?) ORDER BY id FOR UPDATE',
                [$ids], [ArrayParameterType::INTEGER],
            );
        }
    }

    /** @param list<int> $ids */
    public function lockClosingBoostEvents(array $ids): void
    {
        if ($ids !== []) {
            $this->em->getConnection()->fetchFirstColumn(
                'SELECT id FROM boost_event WHERE id IN (?) ORDER BY id FOR UPDATE',
                [$ids], [ArrayParameterType::INTEGER],
            );
        }
    }

    public function weeklyBoostEventFor(Universe $universe, \DateTimeImmutable $monday): ?BoostEvent
    {
        return $this->em->createQueryBuilder()->select('e')->from(BoostEvent::class, 'e')->where('e.universe = :universe')->andWhere('e.eventKey LIKE :prefix')->setParameter('universe', $universe)->setParameter('prefix', 'weekly-' . $monday->format('Ymd') . '-u' . $universe->id . '-%')->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    public function boostEventByKey(string $eventKey): ?BoostEvent
    {
        $event = $this->one(BoostEvent::class, ['eventKey' => $eventKey]);
        return $event instanceof BoostEvent ? $event : null;
    }

    public function boostEvents(string $status): array
    {
        return $this->all(BoostEvent::class, ['status' => $status], ['scheduledAt' => 'ASC', 'id' => 'ASC']);
    }

    public function boostEventsForUniverse(string $status, Universe $universe): array
    {
        return $this->all(BoostEvent::class, ['status' => $status, 'universe' => $universe], ['scheduledAt' => 'ASC', 'id' => 'ASC']);
    }

    public function activeBoostEventsFor(PlayerUniverse $membership, string $templateKey, \DateTimeImmutable $now): array
    {
        return $this->em->createQueryBuilder()->select('e')->from(BoostEvent::class, 'e')->where('e.universe = :universe')->andWhere('e.templateKey = :template')->andWhere('e.status = :status')->andWhere('e.startedAt <= :now')->andWhere('e.endsAt > :now')->setParameter('universe', $membership->universe)->setParameter('template', $templateKey)->setParameter('status', 'active')->setParameter('now', $now)->orderBy('e.startedAt', 'ASC')->getQuery()->getResult();
    }

    public function boostEventContributionExists(BoostEvent $event, string $sourceKey): bool
    {
        return $this->one(BoostEventContribution::class, ['event' => $event, 'sourceKey' => $sourceKey]) !== null;
    }

    public function boostEventContributionTotal(BoostEvent $event, PlayerUniverse $membership): float
    {
        return (float) $this->em->createQueryBuilder()->select('COALESCE(SUM(c.value), 0)')->from(BoostEventContribution::class, 'c')->where('c.event = :event')->andWhere('c.playerUniverse = :membership')->setParameter('event', $event)->setParameter('membership', $membership)->getQuery()->getSingleScalarResult();
    }

    /**
     * @param list<BoostEvent> $events Défis du panneau déjà filtrés pour ce joueur.
     * @return array<int,array{score:float,rank:?int}>
     */
    public function panelChallengeStandings(PlayerUniverse $viewer, array $events): array
    {
        if ($events === [] || !$viewer->isPlayerControlled()) {
            return [];
        }
        $db = $this->em->getConnection();
        $scores = $db->fetchAllKeyValue(
            'SELECT c.event_id, SUM(c.value)
             FROM boost_event_contribution c JOIN boost_event e ON e.id = c.event_id
             WHERE c.player_universe_id = :viewer AND e.universe_id = :universe AND e.id IN (:events)
             GROUP BY c.event_id',
            ['viewer' => $viewer->id, 'universe' => $viewer->universe->id, 'events' => array_column($events, 'id')],
            ['events' => ArrayParameterType::INTEGER],
        );
        $standings = [];
        $rankedIds = [];
        foreach ($events as $event) {
            $score = (float) ($scores[$event->id] ?? 0);
            $standings[$event->id] = ['score' => $score, 'rank' => null];
            if ($score > 0 && $event->rewardMode === 'top3') {
                $rankedIds[] = $event->id;
            }
        }
        if ($rankedIds !== []) {
            // Le filtre du joueur intervient après RANK pour conserver les ex æquo et les places sautées.
            $ranks = $db->fetchAllKeyValue(
                'SELECT event_id, position FROM (
                    SELECT event_id, player_universe_id,
                           RANK() OVER (PARTITION BY event_id ORDER BY SUM(value) DESC) AS position
                    FROM boost_event_contribution WHERE event_id IN (:events)
                    GROUP BY event_id, player_universe_id
                 ) ranked WHERE player_universe_id = :viewer',
                ['events' => $rankedIds, 'viewer' => $viewer->id],
                ['events' => ArrayParameterType::INTEGER],
            );
            foreach ($ranks as $id => $rank) {
                $standings[$id]['rank'] = (int) $rank;
            }
        }
        return $standings;
    }

    public function boostEventContributions(BoostEvent $event): array
    {
        return $this->all(BoostEventContribution::class, ['event' => $event], ['id' => 'ASC']);
    }

    /** Lecture restreinte avec contrôle du propriétaire courant, même si l'appelant possède une ancienne participation en mémoire. */
    public function ownPirateReconnaissance(PlayerUniverse $membership, string $missionKey, \DateTimeImmutable $now): ?PirateReconnaissance
    {
        return $this->em->createQueryBuilder()
            ->select('mission')->from(PirateReconnaissance::class, 'mission')
            ->join('mission.membership', 'participation')->join('participation.universe', 'universe')
            ->where('participation.id = :membership')
            ->andWhere('mission.missionKey = :missionKey')
            ->andWhere('mission.owner = :owner AND participation.player = :owner AND participation.forgottenAt IS NULL')
            ->andWhere('universe.id = :universe AND universe.status = :active')
            ->andWhere('universe.startsAt IS NULL OR universe.startsAt <= :now')
            ->andWhere('universe.endsAt IS NULL OR universe.endsAt > :now')
            ->setParameter('membership', $membership->id)
            ->setParameter('missionKey', $missionKey)
            ->setParameter('owner', $membership->player)
            ->setParameter('universe', $membership->universe->id)
            ->setParameter('active', 'active')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** Relire sous verrou uniquement la mission rattachée à la participation déjà verrouillée. */
    public function lockPirateReconnaissance(int $id, PlayerUniverse $membership): ?PirateReconnaissance
    {
        return $this->em->createQueryBuilder()
            ->select('recon')->from(PirateReconnaissance::class, 'recon')
            ->where('recon.id = :id AND recon.membership = :membership')
            ->setParameter('id', $id)
            ->setParameter('membership', $membership)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** Traiter seulement l'agrégat encore présent et rattaché à la participation verrouillée. */
    public function lockPirateAttack(int $id, PlayerUniverse $membership): ?PirateAttackCampaign
    {
        return $this->em->createQueryBuilder()
            ->select('campaign')->from(PirateAttackCampaign::class, 'campaign')
            ->join('campaign.reconnaissance', 'recon')
            ->where('campaign.id = :id AND recon.membership = :membership')
            ->setParameter('id', $id)
            ->setParameter('membership', $membership)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** Portée immutable du droit, relue après verrou de la participation et de son univers. */
    public function lockPirateConvoy(int $id, PlayerUniverse $membership): ?\App\Entity\PirateConvoyDelivery
    {
        return $this->em->createQueryBuilder()
            ->select('delivery')->from(\App\Entity\PirateConvoyDelivery::class, 'delivery')
            ->where('delivery.id = :id AND delivery.membershipId = :membership')
            ->andWhere('delivery.ownerId = :owner AND delivery.universeId = :universe')
            ->setParameter('id', $id)
            ->setParameter('membership', $membership->id)
            ->setParameter('owner', $membership->player?->id)
            ->setParameter('universe', $membership->universe->id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function outbox(bool $notifications, \DateTimeImmutable $now): array
    {
        $query = $this->em->createQueryBuilder()->select('o')->from(OutboxMessage::class, 'o')->where($notifications ? 'o.kind = :kind' : 'o.kind IN (:kind)')->setParameter('kind', $notifications ? 'notification' : OutboxMessage::EVENT_KINDS);
        if (!$notifications) {
            // La programmation annuelle et les gros lots du Dock peuvent précéder l’échéance de plusieurs mois.
            // L’outbox conserve les échéances longues jusqu’à leur heure, sans délai AMQP de longue durée.
            $query->andWhere('o.kind NOT IN (:holdUntilDue) OR o.dueAt <= :now')
                ->setParameter('holdUntilDue', OutboxMessage::HELD_UNTIL_DUE)
                ->setParameter('now', $now->setTimezone(new \DateTimeZone('UTC')));
        }

        return $query->orderBy('o.id', 'ASC')->setMaxResults(100)->getQuery()->getResult();
    }

    public function activeQueueItems(): array
    {
        return $this->em->createQueryBuilder()->select('q')->from(QueueItem::class, 'q')->where('q.startedAt IS NOT NULL')->getQuery()->getResult();
    }

    public function activeQueueItemsFor(PlayerUniverse $membership): array
    {
        return $this->em->createQueryBuilder()->select('q')->from(QueueItem::class, 'q')->where('q.playerUniverse = :membership')->andWhere('q.startedAt IS NOT NULL')->setParameter('membership', $membership)->orderBy('q.startedAt', 'ASC')->getQuery()->getResult();
    }

    public function boostsFor(PlayerUniverse $membership): array
    {
        return $this->all(PlayerBoost::class, ['playerUniverse' => $membership], ['earnedAt' => 'ASC', 'id' => 'ASC']);
    }

    /** @return list<array{status:string,kind:string,quantity:int|string}> Comptages privés sans charger l’historique utilisé. */
    public function inventoryCounts(PlayerUniverse $membership): array
    {
        return $this->em->createQueryBuilder()->select('b.status', 'b.kind', 'COUNT(b.id) AS quantity')
            ->from(PlayerBoost::class, 'b')->where('b.playerUniverse = :membership')
            ->andWhere('b.status IN (:statuses)')->setParameter('membership', $membership)
            ->setParameter('statuses', ['available', 'pending'])->groupBy('b.status', 'b.kind')
            ->getQuery()->getArrayResult();
    }

    /** @return list<PlayerBoost> Les objets disponibles partagent une capacité maximale de 100. */
    public function availableResourceBoxes(PlayerUniverse $membership): array
    {
        return $this->em->getRepository(PlayerBoost::class)->findBy(
            ['playerUniverse' => $membership, 'status' => 'available', 'kind' => 'resource_box'],
            ['earnedAt' => 'ASC', 'id' => 'ASC'], 100,
        );
    }

    /** @return list<PlayerBoost> La file d’attente reste illimitée en stockage, sa lecture est paginée. */
    public function pendingInventoryItems(PlayerUniverse $membership, int $page, int $limit = 25): array
    {
        $limit = max(1, min(25, $limit));
        return $this->em->getRepository(PlayerBoost::class)->findBy(
            ['playerUniverse' => $membership, 'status' => 'pending'],
            ['earnedAt' => 'ASC', 'id' => 'ASC'], $limit, (max(1, $page) - 1) * $limit,
        );
    }

    public function countBoosts(PlayerUniverse $membership, string $status): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(b.id)')->from(PlayerBoost::class, 'b')->where('b.playerUniverse = :membership')->andWhere('b.status = :status')->setParameter('membership', $membership)->setParameter('status', $status)->getQuery()->getSingleScalarResult();
    }

    public function oldestBoost(PlayerUniverse $membership, string $status, ?string $kind = null): ?PlayerBoost
    {
        return $this->em->getRepository(PlayerBoost::class)->findOneBy(['playerUniverse' => $membership, 'status' => $status] + ($kind === null ? [] : ['kind' => $kind]), ['earnedAt' => 'ASC', 'id' => 'ASC']);
    }

    // Une échéance absente dans le contenu historique donne NULL, jamais une expiration immédiate.
    public const BOX_DEADLINE_SQL = "CAST(JSON_VALUE(payload, '$.expires_at') AS UNSIGNED)";

    /** @return list<PlayerBoost> Boîtes disponibles ou en attente dont la date limite est passée. */
    public function expiredInventoryItems(PlayerUniverse $membership, \DateTimeImmutable $now): array
    {
        $query = $this->em->getConnection()->createQueryBuilder()->from('player_boost', 'e')
            ->where('e.player_universe_id = :member')->andWhere("e.status IN ('available', 'pending')")
            ->andWhere("(e.kind = 'resource_box' AND ".self::BOX_DEADLINE_SQL." <= :now)")
            ->setParameter('member', $membership->id)
            ->setParameter('now', $now->getTimestamp());

        return $this->nativeEntities($query, PlayerBoost::class);
    }

    /** @return list<PlayerBoost> La capacité de l’inventaire borne cette liste. */
    public function availableTimedBoosts(PlayerUniverse $membership): array
    {
        return $this->em->getRepository(PlayerBoost::class)->findBy(
            ['playerUniverse' => $membership, 'status' => 'available', 'kind' => \App\Service\Boost\TimedBoostEffects::KIND],
            ['earnedAt' => 'ASC', 'id' => 'ASC'], 100,
        );
    }

    /** @return list<PlayerBoost> Historique borné par le début possible et celui demandé. */
    public function timedBoostWindows(PlayerUniverse $membership, \DateTimeImmutable $after, \DateTimeImmutable $until, ?string $effect): array
    {
        $query = $this->em->createQueryBuilder()->select('b')->from(PlayerBoost::class, 'b')
            ->where('b.playerUniverse = :membership AND b.kind = :kind AND b.status = :used')
            ->andWhere('b.usedAt > :after AND b.usedAt <= :until')
            ->setParameter('membership', $membership)->setParameter('kind', \App\Service\Boost\TimedBoostEffects::KIND)
            ->setParameter('used', 'used')->setParameter('after', $after)->setParameter('until', $until)
            ->orderBy('b.usedAt', 'ASC');
        if ($effect !== null) {
            $query->andWhere('b.operationType = :effect')->setParameter('effect', $effect);
        }

        return $query->getQuery()->getResult();
    }

    public function riskBoostCountSince(PlayerUniverse $membership, \DateTimeImmutable $from, \DateTimeImmutable $until): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(b.id)')->from(PlayerBoost::class, 'b')->where('b.playerUniverse = :membership')->andWhere('b.sourceType = :source')->andWhere('b.earnedAt >= :from')->andWhere('b.earnedAt < :until')->setParameter('membership', $membership)->setParameter('source', 'risk_mission')->setParameter('from', $from)->setParameter('until', $until)->getQuery()->getSingleScalarResult();
    }
}
