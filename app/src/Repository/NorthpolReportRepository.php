<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{NorthpolReward, PlayerUniverse};
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Reçu privé et état de convoi distinct : le compte à rebours ne fait pas foi. */
final readonly class NorthpolReportRepository
{
    // La même règle couvre le détail, la liste, les archives et le badge.
    public const SOURCE = ' FROM northpol_reward r JOIN northpol_edition edition ON edition.id=r.edition_id
        JOIN universe u ON u.id=edition.universe_id JOIN player_universe seat ON seat.id=r.membership_id
        JOIN player account ON account.id=seat.player_id';
    public const ACCESS = "seat.id=:member AND seat.universe_id=:universe AND edition.universe_id=:universe
        AND seat.forgotten_at IS NULL AND account.current_player_universe_id=seat.id AND account.locked_at IS NULL
        AND u.status='active' AND (u.starts_at IS NULL OR u.starts_at<=:northpolNow)
        AND (u.ends_at IS NULL OR u.ends_at>:northpolNow) AND edition.published_at<=:northpolNow
        AND r.delivered_at IS NOT NULL AND r.delivery_snapshot IS NOT NULL";
    public const PLANET = "LOWER(JSON_UNQUOTE(JSON_EXTRACT(r.delivery_snapshot, '$.destination.name')))";
    public const COORDINATES = "JSON_UNQUOTE(JSON_EXTRACT(r.delivery_snapshot, '$.destination.coordinates'))";

    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock) {}

    /** Le droit fait aussi office d'identité du rapport : un convoi ne peut produire deux preuves. */
    public function delivery(PlayerUniverse $owner, int $id): ?array
    {
        if (!$owner->isPlayerControlled() || $id <= 0) {
            return null;
        }
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT r.tier, r.delivered_at, r.delivery_snapshot'.self::SOURCE.' WHERE '.self::ACCESS
                .' AND r.id=:id AND '.ReportArchiveRepository::notRemovedSql('r.id', 'northpol', 'seat.id'),
            $this->parameters($owner) + ['id' => $id],
        );
        if ($row === false) {
            return null;
        }

        return [
            'id' => $id,
            'tier' => (int) $row['tier'],
            'deliveredAt' => new \DateTimeImmutable($row['delivered_at'], new \DateTimeZone('UTC')),
            ...json_decode($row['delivery_snapshot'], true, flags: JSON_THROW_ON_ERROR),
        ];
    }

    /** @param list<int> $ids @return array<int, array> */
    public function summaries(PlayerUniverse $owner, array $ids, string $now): array
    {
        if ($ids === [] || !$owner->isPlayerControlled()) {
            return [];
        }
        // Ne pas remonter le fret d'une page entière pour afficher ses destinations.
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT r.id, r.delivered_at,
                JSON_UNQUOTE(JSON_EXTRACT(r.delivery_snapshot, '$.destination.name')) AS planet, "
                .self::COORDINATES.' AS coordinates'.self::SOURCE.' WHERE '.self::ACCESS
                .' AND r.id IN (:ids) AND '.ReportArchiveRepository::notRemovedSql('r.id', 'northpol', 'seat.id'),
            ['member' => $owner->id, 'universe' => $owner->universe->id, 'northpolNow' => $now, 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $summaries = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $summaries[$id] = [
                'id' => $id,
                'deliveredAt' => new \DateTimeImmutable($row['delivered_at'], new \DateTimeZone('UTC')),
                'location' => $row['planet'].' · '.$row['coordinates'],
            ];
        }

        return $summaries;
    }

    public static function utcParameter(\DateTimeImmutable $now): string
    {
        return $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function parameters(PlayerUniverse $owner): array
    {
        return ['member' => $owner->id, 'universe' => $owner->universe->id, 'northpolNow' => self::utcParameter($this->clock->now())];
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
            'boxed' => $right['deliverySnapshot']['boxed'] ?? false,
            'reason' => $stage === 'recoverable' ? $reason : null,
            'cargo' => $right['cargo'],
            'dispatchAt' => $dispatch,
            'deliveryAt' => $arrival,
            'canChooseDestination' => $stage === 'scheduled' && $now < $dispatch,
            'canRecover' => $stage === 'recoverable',
            'reportAvailable' => $stage === 'delivered' && $this->delivery($owner, $id) !== null,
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
