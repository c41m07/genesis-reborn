<?php
namespace App\Repository;

use App\Entity\{CommandCentre, Player};
use App\Service\Search\SearchCriteria;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CommandTransmissionRepository
{
    public function __construct(private EntityManagerInterface $em) {}

    public function centre(): ?Player
    {
        return $this->em->find(CommandCentre::class, CommandCentre::ID)?->player;
    }

    /** @return list<array{id: int, username: string}> */
    public function search(string $query, ?int $exclude): array
    {
        if ($query === '') {
            return [];
        }
        return $this->em->createQueryBuilder()->select('p.id, p.username')->from(Player::class, 'p')
            ->where("LOWER(p.username) LIKE :pattern ESCAPE '!'")->andWhere('p.id != :exclude')
            ->setParameter('pattern', SearchCriteria::pattern($query))->setParameter('exclude', $exclude ?? 0)
            ->orderBy('p.username', 'ASC')->setMaxResults(25)->getQuery()->getArrayResult();
    }

    /**
     * Le LEFT JOIN conserve aussi les comptes sans boîte. La première boîte par compte
     * est la participation courante éligible, puis celle dont l’identifiant est le plus petit.
     * À la confirmation, la lecture verrouille comptes, participations et univers sélectionnés.
     * @return array{mailboxes: array<int,array{int,int}>, unreachable: int}
     */
    public function audience(int $centreId, ?int $targetId, \DateTimeImmutable $now, bool $lock): array
    {
        $sql = <<<'SQL'
            SELECT p.id, m.id AS recipient_id, sender.id AS sender_id
            FROM player p
            LEFT JOIN (
                player_universe m
                INNER JOIN player_universe sender ON sender.universe_id = m.universe_id
                    AND sender.player_id = :centre AND sender.forgotten_at IS NULL
                INNER JOIN universe u ON u.id = m.universe_id AND u.status = 'active'
                    AND (u.starts_at IS NULL OR u.starts_at <= :now)
                    AND (u.ends_at IS NULL OR u.ends_at > :now)
            ) ON m.player_id = p.id AND m.forgotten_at IS NULL AND p.locked_at IS NULL
            WHERE p.id != :centre
            SQL;
        $params = ['centre' => $centreId, 'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
        if ($targetId !== null) {
            $sql .= ' AND p.id = :target';
            $params['target'] = $targetId;
        }
        $sql .= ' ORDER BY p.id, (p.current_player_universe_id = m.id) DESC, m.id';
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }
        $mailboxes = [];
        $unreachable = 0;
        foreach ($this->em->getConnection()->iterateAssociative($sql, $params) as $row) {
            if ($row['recipient_id'] === null) {
                ++$unreachable;
            } else {
                $mailboxes[(int) $row['id']] ??= [(int) $row['sender_id'], (int) $row['recipient_id']];
            }
        }
        return ['mailboxes' => $mailboxes, 'unreachable' => $unreachable];
    }
}
