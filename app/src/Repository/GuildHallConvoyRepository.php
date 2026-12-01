<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{Fleet, Guild, GuildHall, GuildHallConvoy, PlayerUniverse};
use App\Service\Guild\GuildCommandBerth;
use Doctrine\ORM\EntityManagerInterface;

final readonly class GuildHallConvoyRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** Seule la prochaine livraison de matériaux du joueur est résumée dans son Hall. */
    public function nextMaterialDelivery(PlayerUniverse $member, GuildHall $hall): ?Fleet
    {
        return $this->entityManager->createQueryBuilder()
            ->select('fleet', 'origin')
            ->from(Fleet::class, 'fleet')
            ->join('fleet.homePlanet', 'origin')
            ->join(GuildHallConvoy::class, 'receipt', 'WITH', 'receipt.fleet = fleet')
            ->where('fleet.playerUniverse = :member AND fleet.status = :traveling AND fleet.mission = :mission')
            ->andWhere('receipt.hallId = :hall AND receipt.guildId = :guild AND receipt.settledAt IS NULL')
            ->andWhere('receipt.shipDonation = false AND receipt.commandStation = false')
            ->andWhere('fleet.arrivalAt IS NOT NULL AND fleet.departureAt IS NOT NULL')
            ->setParameter('member', $member)
            ->setParameter('traveling', 'traveling')
            ->setParameter('mission', GuildHallConvoy::MISSION)
            ->setParameter('hall', $hall->id)
            ->setParameter('guild', $hall->guild->id)
            ->orderBy('fleet.arrivalAt', 'ASC')
            ->addOrderBy('fleet.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /** @return list<GuildHallConvoy> Les dix derniers dons reçus, visibles uniquement par leur donateur. */
    public function receivedHallShipDonations(PlayerUniverse $member, GuildHall $hall): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('receipt', 'fleet')
            ->from(GuildHallConvoy::class, 'receipt')
            ->join('receipt.fleet', 'fleet')
            ->where('receipt.hallId = :hall AND receipt.guildId = :guild')
            ->andWhere('fleet.playerUniverse = :member')
            ->andWhere('receipt.shipDonation = true AND receipt.deliveredShips IS NOT NULL AND receipt.settledAt IS NOT NULL')
            ->setParameter('hall', $hall->id)
            ->setParameter('guild', $hall->guild->id)
            ->setParameter('member', $member)
            ->orderBy('receipt.settledAt', 'DESC')
            ->addOrderBy('fleet.id', 'DESC')
            ->setMaxResults(10)
            ->getQuery()->getResult();
    }

    /** @return list<GuildHallConvoy> Stationnements privés, pas les dons ni les vols en approche. */
    public function commandBerths(Guild $guild, ?PlayerUniverse $owner): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('receipt', 'fleet')
            ->from(GuildHallConvoy::class, 'receipt')
            ->join('receipt.fleet', 'fleet')
            ->join('fleet.playerUniverse', 'participant')
            ->where('receipt.guildId = :guild AND participant.universe = :universe')
            ->andWhere('receipt.commandStation = true AND receipt.shipDonation = false AND receipt.settledAt IS NOT NULL')
            ->andWhere('fleet.mission = :mission AND fleet.status = :docked')
            ->setParameter('guild', $guild->id)
            ->setParameter('universe', $guild->universe)
            ->setParameter('mission', GuildHallConvoy::MISSION)
            ->setParameter('docked', GuildCommandBerth::DOCKED)
            ->orderBy('fleet.id', 'ASC');
        if ($owner !== null) {
            $query->andWhere('fleet.playerUniverse = :owner')->setParameter('owner', $owner);
        }

        return $query->getQuery()->getResult();
    }
}
