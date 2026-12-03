<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{CombatEvent, Fleet, FleetShip, GuildHallBuilding, Planet, PlayerUniverse};
use Doctrine\ORM\EntityManagerInterface;

final readonly class FleetWatchRepository
{
    public function __construct(private EntityManagerInterface $em) {}

    /** @return list<int> Membres couverts par le relais terminé du Hall de la guilde actuelle. */
    public function relayMembers(PlayerUniverse $viewer): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(<<<'SQL'
            SELECT peer.player_universe_id FROM guild_member roster
            JOIN guild g ON g.id = roster.guild_id AND g.archived_at IS NULL
            JOIN guild_hall h ON h.guild_id = g.id AND h.placed_at IS NOT NULL
            JOIN solar_system s ON s.id = h.solar_system_id
            JOIN galaxy area ON area.id = s.galaxy_id AND area.universe_id = g.universe_id
            JOIN guild_hall_building b ON b.hall_id = h.id AND b.slug = :relay AND b.level > 0
            JOIN guild_member peer ON peer.guild_id = g.id
            JOIN player_universe m ON m.id = peer.player_universe_id AND m.universe_id = g.universe_id
            JOIN player account ON account.id = m.player_id AND account.locked_at IS NULL
            WHERE roster.player_universe_id = :viewer AND g.universe_id = :universe AND m.forgotten_at IS NULL
            SQL, ['viewer' => $viewer->id, 'universe' => $viewer->universe->id, 'relay' => GuildHallBuilding::RELAY]));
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
        return $this->em->createQueryBuilder()->select('f', 'p', 's', 'g', 'host', 'pilot', 'senderAccount', 'hostAccount')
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
