<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{PlayerUniverse, VoraclysReport};
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class VoraclysReportRepository
{
    public const SOURCE = ' FROM voraclys_report r JOIN player_universe seat ON seat.id=r.membership_id JOIN player account ON account.id=seat.player_id';
    public const ACCESS = 'seat.id=:member AND seat.universe_id=:universe AND seat.forgotten_at IS NULL
        AND account.current_player_universe_id=seat.id AND account.locked_at IS NULL';

    public function __construct(private EntityManagerInterface $em) {}

    public function forReader(PlayerUniverse $member, int $id): ?VoraclysReport
    {
        $visible = $this->em->getConnection()->fetchOne('SELECT r.id'.self::SOURCE.' WHERE '.self::ACCESS
            .' AND r.id=:id AND '.ReportArchiveRepository::notRemovedSql('r.id', 'voraclys', 'seat.id'),
            ['id' => $id, 'member' => $member->id, 'universe' => $member->universe->id]);
        return $visible ? $this->em->find(VoraclysReport::class, $id) : null;
    }

    public function summaries(PlayerUniverse $member, array $ids): array
    {
        return $this->em->getConnection()->fetchAllAssociativeIndexed('SELECT r.id, r.phase, r.location, r.outcome, r.created_at'
            .self::SOURCE.' WHERE '.self::ACCESS.' AND r.id IN (:ids) AND '.ReportArchiveRepository::notRemovedSql('r.id', 'voraclys', 'seat.id'),
            ['ids' => $ids, 'member' => $member->id, 'universe' => $member->universe->id], ['ids' => ArrayParameterType::INTEGER]);
    }
}
