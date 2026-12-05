<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{Galaxy, Planet, PlayerUniverse, MarketMerchantDelivery, MarketOffer, MarketTrade, ResourceMarket, Universe};
use Doctrine\ORM\EntityManagerInterface;

final readonly class ResourceMarketRepository
{
    public const ACTIVE_STATUSES = ['outbound', 'returning', 'awaiting_colony'];

    public function __construct(private EntityManagerInterface $em, private \Psr\Clock\ClockInterface $clock)
    {
    }

    public function find(Universe $universe, int $station = 0): ?ResourceMarket
    {
        return $this->em->find(ResourceMarket::class, ['universe' => $universe->id, 'station' => $station]);
    }

    /** @return array<int, Galaxy> Clé persistée de la station vers sa galaxie publique. */
    public function stations(Universe $universe): array
    {
        $galaxies = $this->em->getRepository(Galaxy::class)->findBy(['universe' => $universe], ['id' => 'ASC']);
        $stations = [];
        foreach ($galaxies as $index => $galaxy) {
            $stations[$index === 0 ? 0 : $galaxy->id] = $galaxy;
        }
        return $stations;
    }

    /** @return list<int> */
    public function openStationKeys(Universe $universe): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT station FROM resource_market WHERE universe_id = ? AND enabled = 1 ORDER BY station',
            [$universe->id],
        ));
    }

    /** @return list<MarketOffer> */
    public function offers(PlayerUniverse $member, string $resource, int $page, int $station = 0): array
    {
        return $this->em->createQueryBuilder()->select('o')->from(MarketOffer::class, 'o')
            ->join('o.seller', 's')->where('o.universe = :world AND s.universe = :world AND o.station = :station')->setParameter('station', $station)
            ->andWhere('o.expiresAt IS NULL OR o.expiresAt > :now')
            ->setParameter('now',$this->clock->now()->setTimezone(new \DateTimeZone('UTC')))
            ->andWhere('s.player IS NOT NULL AND s.forgottenAt IS NULL AND o.resource = :resource')
            ->setParameter('world', $member->universe)->setParameter('resource', $resource)
            ->orderBy('o.unitCents', 'ASC')->addOrderBy('o.id', 'ASC')
            ->setFirstResult(($page - 1) * 20)->setMaxResults(21)->getQuery()->getResult();
    }

    /** @return list<MarketTrade> */
    public function trades(Universe $universe, int $membershipId): array
    {
        $recent = $this->em->getRepository(MarketTrade::class)->findBy(
            ['universe' => $universe, 'membershipId' => $membershipId], ['id' => 'DESC'], 30
        );
        if (count($recent) < 30) {
            return $recent;
        }
        // Les liens de suivi et les commandes de rappel ou de redirection doivent rester accessibles.
        $olderActive = $this->em->createQueryBuilder()->select('t')->from(MarketTrade::class, 't')
            ->where('t.universe = :universe AND t.membershipId = :member AND t.id < :oldest')
            ->andWhere('t.status IN (:active)')->orderBy('t.id', 'DESC')
            ->setParameter('universe', $universe)->setParameter('member', $membershipId)
            ->setParameter('oldest', end($recent)->id)->setParameter('active', self::ACTIVE_STATUSES)
            ->getQuery()->getResult();
        return array_merge($recent, $olderActive);
    }

    /** Convois actifs du seul empire consulté, avec leur colonie de départ ou de retour en une lecture. */
    public function activeTraffic(PlayerUniverse $member, ?Galaxy $colonyGalaxy, ?int $station = null): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('t, p.name AS colonyName, IDENTITY(p.owner) AS planetOwner, s.id AS systemId, g.id AS galaxyId')
            ->from(MarketTrade::class, 't')
            ->leftJoin(Planet::class, 'p', 'WITH', "p.id = CASE WHEN t.status = 'outbound' THEN t.originId ELSE t.returnPlanetId END")
            ->leftJoin('p.solarSystem', 's')
            ->leftJoin('s.galaxy', 'g')
            ->where('t.membershipId = :member AND t.universe = :universe')
            ->andWhere('g.universe = :universe OR p.id IS NULL')
            ->andWhere('t.status IN (:active)')
            ->setParameter('member', $member->id)
            ->setParameter('universe', $member->universe)
            ->setParameter('active', self::ACTIVE_STATUSES)
            ->orderBy('t.id', 'DESC');
        if ($colonyGalaxy) {
            $query->andWhere('g = :galaxy OR t.station = :station')
                ->setParameter('galaxy', $colonyGalaxy)->setParameter('station', $station ?? -1);
        }
        return $query->getQuery()->getResult();
    }

    /** @return list<MarketMerchantDelivery> */
    public function merchantLog(Universe $universe, int $station = 0): array
    {
        return $this->em->getRepository(MarketMerchantDelivery::class)->findBy(
            ['universe' => $universe, 'station' => $station], ['occurrence' => 'DESC'], 8
        );
    }

    /** @return list<int> */
    public function dueUniverses(string $occurrence): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT universe_id FROM resource_market WHERE enabled = 1 AND last_occurrence < ? ORDER BY universe_id',
            [$occurrence]
        ));
    }

    /** @return array{incoming: array<string, int>, outgoing: array<string, int>} */
    public function reserved(Universe $universe, int $station = 0): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT pay_resource, receive_resource, SUM(pay_quantity) AS paid, SUM(receive_quantity) AS received
             FROM market_trade WHERE universe_id = ? AND station = ? AND operation IN (\'barter\', \'buy\', \'sell\') AND status = ? GROUP BY pay_resource, receive_resource',
            [$universe->id, $station, 'outbound']
        );
        $incoming = $outgoing = [];
        foreach ($rows as $row) {
            $incoming[$row['pay_resource']] = ($incoming[$row['pay_resource']] ?? 0) + (int) $row['paid'];
            $outgoing[$row['receive_resource']] = ($outgoing[$row['receive_resource']] ?? 0) + (int) $row['received'];
        }

        return ['incoming' => $incoming, 'outgoing' => $outgoing];
    }

    /** @return array<string, int> */
    public function soldBetween(Universe $universe, \DateTimeImmutable $from, \DateTimeImmutable $until, int $station = 0): array
    {
        $rows = $this->em->getConnection()->fetchAllKeyValue(
            'SELECT receive_resource, SUM(receive_quantity) FROM market_trade
             WHERE universe_id = ? AND station = ? AND operation IN (\'barter\', \'buy\', \'sell\') AND exchanged_at >= ? AND exchanged_at < ? GROUP BY receive_resource',
            [$universe->id, $station, $from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]
        );

        return array_map('intval', $rows);
    }
}
