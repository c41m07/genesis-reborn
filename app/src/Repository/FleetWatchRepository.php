<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{CombatEvent, Fleet, FleetShip, GuildHallBuilding, Planet, PlayerDiscovery, PlayerUniverse, SolarSystem};
use Doctrine\ORM\EntityManagerInterface;

final readonly class FleetWatchRepository
{
    public function __construct(private EntityManagerInterface $em) {}

    private const RELAY_COVERAGE = <<<'SQL'
            SELECT peer.player_universe_id, g.id AS viewer_guild, covered.id AS member_guild
            FROM guild_member roster
            JOIN guild g ON g.id = roster.guild_id AND g.archived_at IS NULL
            JOIN guild_hall h ON h.guild_id = g.id AND h.placed_at IS NOT NULL
            JOIN solar_system s ON s.id = h.solar_system_id
            JOIN galaxy area ON area.id = s.galaxy_id AND area.universe_id = g.universe_id
            JOIN guild_hall_building b ON b.hall_id = h.id AND b.slug = :relay AND b.level > 0
            JOIN guild covered ON covered.universe_id = g.universe_id AND covered.archived_at IS NULL
                AND (covered.id = g.id OR EXISTS (
                    SELECT 1 FROM guild_relation treaty WHERE treaty.guild_a_id = LEAST(g.id, covered.id)
                      AND treaty.guild_b_id = GREATEST(g.id, covered.id) AND treaty.status = 'allies'
                ))
            JOIN guild_member peer ON peer.guild_id = covered.id
            JOIN player_universe m ON m.id = peer.player_universe_id AND m.universe_id = g.universe_id
            JOIN player account ON account.id = m.player_id AND account.locked_at IS NULL
            WHERE roster.player_universe_id = :viewer AND g.universe_id = :universe AND m.forgotten_at IS NULL
            SQL;

    /** @return list<int> Commandants de la guilde et de ses alliées directes couverts par le relais terminé. */
    public function relayMembers(PlayerUniverse $viewer): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(self::RELAY_COVERAGE, [
            'viewer' => $viewer->id, 'universe' => $viewer->universe->id, 'relay' => GuildHallBuilding::RELAY,
        ]));
    }

    public function relayMovements(PlayerUniverse $viewer, \DateTimeImmutable $now, int $limit): array
    {
        $utc = new \DateTimeZone('UTC');
        // Les deux extrémités d’un renfort doivent participer à l’alliance du lecteur.
        // Pour une offensive, vérifier l’hostilité du pilote et protéger le préavis radar du destinataire.
        $rows = $this->em->getConnection()->fetchAllAssociative('WITH coverage AS ('.self::RELAY_COVERAGE.') '.<<<'SQL'
            SELECT f.id, f.mission, sender.username AS commander, recipient.username AS host,
                   CASE WHEN f.mission = :sortie THEN JSON_VALUE(f.navigation, '$.origin[0]') ELSE hs.id END AS originSystem,
                   CASE WHEN f.mission = :sortie THEN NULL ELSE home.name END AS originName,
                   CASE WHEN f.mission = :sortie THEN 0 ELSE home.position END AS originPosition,
                   ts.id AS destinationSystem, target.name AS destinationName, target.position AS destinationPosition,
                   f.arrival_at AS arrival
            FROM coverage pm
            JOIN player_universe pilot ON pilot.id = pm.player_universe_id AND pilot.universe_id = :universe AND pilot.forgotten_at IS NULL
            JOIN player sender ON sender.id = pilot.player_id AND sender.locked_at IS NULL
            JOIN fleet f ON f.player_universe_id = pilot.id
            JOIN planet target ON target.id = f.destination_id AND target.owner_id <> pilot.id
            JOIN player_universe host ON host.id = target.owner_id AND host.universe_id = :universe AND host.forgotten_at IS NULL
            JOIN player recipient ON recipient.id = host.player_id AND recipient.locked_at IS NULL
            LEFT JOIN coverage ally ON ally.player_universe_id = host.id
            LEFT JOIN guild_member hm ON hm.player_universe_id = host.id
            LEFT JOIN guild hg ON hg.id = hm.guild_id AND hg.universe_id = :universe AND hg.archived_at IS NULL
            LEFT JOIN guild_relation treaty ON treaty.guild_a_id = LEAST(pm.member_guild, hg.id) AND treaty.guild_b_id = GREATEST(pm.member_guild, hg.id)
            LEFT JOIN alliance_contract pact ON pact.player_a_id = LEAST(pilot.id, host.id) AND pact.player_b_id = GREATEST(pilot.id, host.id)
            JOIN planet home ON home.id = f.home_planet_id
            JOIN solar_system hs ON hs.id = home.solar_system_id
            JOIN galaxy home_area ON home_area.id = hs.galaxy_id AND home_area.universe_id = :universe
            JOIN solar_system ts ON ts.id = target.solar_system_id
            JOIN galaxy target_area ON target_area.id = ts.galaxy_id AND target_area.universe_id = :universe
            WHERE f.status = 'traveling' AND f.departure_at <= :now AND f.arrival_at > :now
              AND (target.acquired_at IS NULL OR target.acquired_at <= f.departure_at)
              AND (
                (ally.player_universe_id IS NOT NULL AND (pm.member_guild = pm.viewer_guild OR ally.member_guild = pm.viewer_guild)
                 AND ((f.mission = 'defend' AND f.orbit_duration_seconds = 0)
                   OR (f.mission = 'orbit' AND (JSON_EXTRACT(f.navigation, '$.orbit_request') IS NULL OR (
                       JSON_VALUE(f.navigation, '$.orbit_request.recipient_id') = host.id
                       AND JSON_VALUE(f.navigation, '$.orbit_request.planet_id') = target.id
                       AND JSON_VALUE(f.navigation, '$.orbit_request.status') IN ('pending', 'accepted_auto', 'accepted_manual')
                   )))))
                OR (f.mission IN ('attack', :sortie) AND ally.player_universe_id IS NULL
                    AND (treaty.status = 'enemies' OR (COALESCE(treaty.status, 'neutral') <> 'allies'
                         AND (hg.id IS NULL OR hg.id <> pm.member_guild) AND pact.status IN (:hostile))))
              )
            ORDER BY f.arrival_at, f.id LIMIT :rowLimit
            SQL, ['viewer' => $viewer->id, 'relay' => GuildHallBuilding::RELAY, 'universe' => $viewer->universe->id,
                'sortie' => \App\Service\Guild\GuildCommandSortieDeparture::MISSION, 'hostile' => \App\Entity\AllianceContract::HOSTILE_STATUSES,
                'now' => $now->setTimezone($utc)->format('Y-m-d H:i:s'), 'rowLimit' => $limit],
            ['hostile' => \Doctrine\DBAL\ArrayParameterType::STRING,
                'rowLimit' => \Doctrine\DBAL\ParameterType::INTEGER]);
        foreach ($rows as &$row) {
            $row['arrival'] = new \DateTimeImmutable($row['arrival'], $utc);
        }
        return $rows;
    }

    /** @return array<int,SolarSystem> Systèmes explorés ou possédés parmi les étapes des vols autorisés. */
    public function knownRouteSystems(PlayerUniverse $viewer, array $ids): array
    {
        if (!$ids) {
            return [];
        }

        return $this->em->createQueryBuilder()->select('s', 'g')->from(SolarSystem::class, 's', 's.id')
            ->join('s.galaxy', 'g')->where('s.id IN (:ids) AND g.universe = :universe')
            ->andWhere('EXISTS (SELECT d.id FROM '.PlayerDiscovery::class.' d WHERE d.solarSystem = s AND d.playerUniverse = :viewer)
                OR EXISTS (SELECT p.id FROM '.Planet::class.' p WHERE p.solarSystem = s AND p.owner = :viewer)')
            ->setParameter('ids', $ids)->setParameter('viewer', $viewer)->setParameter('universe', $viewer->universe)
            ->getQuery()->getResult();
    }

    /** @return list<Fleet> Le même critère de présence sert à l’observation et à l’avis d’espionnage. */
    public function stationed(\DateTimeImmutable $now, PlayerUniverse|Planet $scope): array
    {
        $universe = $scope instanceof Planet ? $scope->solarSystem->galaxy->universe : $scope->universe;
        $query = $this->em->createQueryBuilder()->select('f', 'p', 'm', 'host')
            ->from(Fleet::class, 'f')->join('f.destination', 'p')->join('p.solarSystem', 's')->join('s.galaxy', 'g')
            ->join('f.playerUniverse', 'm')->join('m.player', 'pilot')->leftJoin('p.owner', 'host')
            ->where('m.universe = :universe AND (host.id IS NULL OR host.universe = :universe) AND g.universe = :universe AND m.forgottenAt IS NULL AND pilot.lockedAt IS NULL')
            ->andWhere('f.departureAt <= :now')
            ->andWhere('EXISTS (SELECT ship.id FROM '.FleetShip::class.' ship WHERE ship.fleet = f AND ship.quantity > 0)')
            ->setParameter('universe', $universe)->setParameter('now', $now);
        if ($scope instanceof PlayerUniverse) {
            $query->andWhere("m = :viewer AND f.mission = 'orbit'")->setParameter('viewer', $scope);
        } else {
            $query->andWhere("p = :target AND f.mission IN ('orbit', 'defend')")->setParameter('target', $scope);
        }

        return $query->andWhere("((f.status = 'orbiting' AND f.arrivalAt > :now)
            OR (f.status = 'defending' AND (f.arrivalAt IS NULL OR f.arrivalAt > :now)))")
            ->orderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    /** @return list<Fleet> */
    public function approaches(PlayerUniverse $viewer, array $owners, array $orbitPlanets): array
    {
        return $this->em->createQueryBuilder()->select('f', 'p', 's', 'g', 'host', 'pilot', 'senderAccount', 'hostAccount', 'home', 'hs', 'hg')
            ->from(Fleet::class, 'f')->join('f.destination', 'p')->join('p.owner', 'host')
            ->join('p.solarSystem', 's')->join('s.galaxy', 'g')->join('f.playerUniverse', 'pilot')
            ->leftJoin('pilot.player', 'senderAccount')->leftJoin('host.player', 'hostAccount')
            ->join('f.homePlanet', 'home')->join('home.solarSystem', 'hs')->join('hs.galaxy', 'hg')
            ->where("f.status = 'traveling' AND f.mission IN (:missions) AND pilot <> :viewer")
            ->andWhere('pilot.universe = :u AND g.universe = :u AND hg.universe = :u AND host.universe = :u')
            ->andWhere('(host.id IN (:owners) OR p.id IN (:planets))')
            ->setParameter('missions', \App\Service\Fleet\AttackDetection::MISSIONS)
            ->setParameter('viewer', $viewer)->setParameter('u', $viewer->universe)
            ->setParameter('owners', $owners)->setParameter('planets', $orbitPlanets)
            ->orderBy('f.arrivalAt', 'ASC')->addOrderBy('f.id', 'ASC')->getQuery()->getResult();
    }

    /** @return array<int,true> Systèmes pour lesquels le formulaire de défense accepte une destination. */
    public function discovered(PlayerUniverse $viewer, array $systems): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT solar_system_id FROM player_discovery WHERE player_universe_id = ? AND solar_system_id IN (?)',
            [$viewer->id, $systems], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER],
        );
        return array_fill_keys($ids, true);
    }

    /** @return list<CombatEvent> */
    public function battles(PlayerUniverse $viewer, array $owners, array $orbitPlanets): array
    {
        return $this->em->createQueryBuilder()->select('e', 'p', 's', 'g', 'host')
            ->from(CombatEvent::class, 'e')->join('e.planet', 'p')->join('p.solarSystem', 's')
            ->join('s.galaxy', 'g')->leftJoin('p.owner', 'host')
            ->where("e.status = 'pending' AND g.universe = :u AND (host.id IS NULL OR host.universe = :u)")
            ->andWhere('(host.id IN (:owners) OR p.id IN (:planets))')
            ->setParameter('u', $viewer->universe)->setParameter('owners', $owners)->setParameter('planets', $orbitPlanets)
            ->orderBy('e.startedAt', 'ASC')->addOrderBy('e.id', 'ASC')->getQuery()->getResult();
    }
}
