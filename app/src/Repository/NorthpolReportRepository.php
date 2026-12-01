<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{NorthpolReward, PlayerUniverse};
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Prépare les données privées pour Rapports et la future vue de convoi, sans acquitter un rapport. */
final readonly class NorthpolReportRepository
{
    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock) {}

    /** Le droit fait aussi office d'identité du rapport : un convoi ne peut produire deux preuves. */
    public function delivery(PlayerUniverse $owner, int $id): ?array
    {
        $right = $this->visibleRight($owner, $id);
        if ($right === null || $right['deliveredAt'] === null || $right['deliverySnapshot'] === null) {
            return null;
        }

        return [
            'id' => $id,
            'editionId' => $right['editionId'],
            'tier' => $right['tier'],
            'deliveredAt' => self::storedUtc($right['deliveredAt']),
            ...$right['deliverySnapshot'],
        ];
    }

    /** Le délai affiché seul ne transforme jamais le lot en livraison. */
    public function progress(PlayerUniverse $owner, int $id): ?array
    {
        $right = $this->visibleRight($owner, $id);
        if ($right === null) {
            return null;
        }
        $dispatch = self::storedUtc($right['dispatchAt']);
        $arrival = self::storedUtc($right['deliveryAt']);
        $now = $this->clock->now();
        $reason = $right['deliveryBlock'];
        if ($right['targetPlanetId'] === null && $now >= $arrival) {
            $reason = 'destination';
        }
        $stage = match (true) {
            $right['deliveredAt'] !== null && $right['deliverySnapshot'] !== null => 'delivered',
            $reason !== null => 'recoverable',
            $now >= $arrival, $now >= $dispatch && $right['dispatchedAt'] === null => 'processing',
            $right['dispatchedAt'] !== null => 'traveling',
            default => 'scheduled',
        };

        return [
            'id' => $id,
            'stage' => $stage,
            'reason' => $stage === 'recoverable' ? $reason : null,
            'cargo' => $right['cargo'],
            'dispatchAt' => $dispatch,
            'deliveryAt' => $arrival,
            'canChooseDestination' => $stage === 'scheduled' && $now < $dispatch,
            'canRecover' => $stage === 'recoverable',
        ];
    }

    private function visibleRight(PlayerUniverse $owner, int $id): ?array
    {
        if ($owner->id === null || !$owner->isPlayerControlled() || $id <= 0) {
            return null;
        }

        // Les données proviennent d'une lecture scalaire, jamais d'un objet
        // détaché capturé avant le commit du worker ou un changement d'univers.
        return $this->em->createQueryBuilder()
            ->select('r.tier, r.cargo, r.deliveredAt, r.deliverySnapshot, r.dispatchedAt, r.targetPlanetId, r.deliveryBlock, e.id AS editionId, e.dispatchAt, e.deliveryAt')
            ->from(NorthpolReward::class, 'r')
            ->join('r.edition', 'e')
            ->join('r.membership', 'm')
            ->join('m.player', 'account')
            ->where('r.id = :id AND m.id = :member AND m.universe = :universe AND e.universe = :universe')
            ->andWhere('m.forgottenAt IS NULL AND IDENTITY(account.currentPlayerUniverse) = m.id AND account.lockedAt IS NULL')
            ->setParameter('id', $id)
            ->setParameter('member', $owner->id)
            ->setParameter('universe', $owner->universe->id)
            ->getQuery()
            ->getOneOrNullResult(\Doctrine\ORM\Query::HYDRATE_ARRAY);
    }

    private static function storedUtc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
