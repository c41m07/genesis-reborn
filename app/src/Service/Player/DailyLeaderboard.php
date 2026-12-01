<?php

namespace App\Service\Player;

use App\Entity\{CommandCentre, Guild, LeaderboardSnapshot, PlayerUniverse, Universe};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Queue\QueueService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final class DailyLeaderboard
{
    public const TIMEZONE = 'Europe/Paris';
    private const PAGE_SIZE = 50;
    private const SCORE_FIELDS = [
        'points' => 'total_points', 'buildings' => 'building_points', 'research' => 'research_points',
        'fleet' => 'fleet_points', 'planets' => 'planets', 'credits' => 'credit_cents',
    ];

    public function __construct(
        private GameRepository $repo,
        private GameManager $manager,
        private EntityManagerInterface $em,
        private LeaderboardService $scores,
        private QueueService $queues,
        private ClockInterface $clock,
    )
    {
    }

    public function tick(): int
    {
        $now = $this->clock->now();
        // Une ancienne formule est recalculée une fois, même pendant le créneau courant.
        $universes = $this->em->createQueryBuilder()
            ->select('u')->from(Universe::class, 'u')
            ->leftJoin(LeaderboardSnapshot::class, 's', 'WITH', 's.universe = u')
            ->where('u.status = :active')
            ->andWhere('(u.startsAt IS NULL OR u.startsAt <= :now)')
            ->andWhere('(u.endsAt IS NULL OR u.endsAt > :now)')
            ->andWhere('(s.id IS NULL OR s.updatedAt < :periodStart OR s.scoreVersion != :scoreVersion)')
            ->andWhere('EXISTS (SELECT m.id FROM App\Entity\PlayerUniverse m WHERE m.universe = u AND m.player IS NOT NULL AND m.forgottenAt IS NULL)')
            ->setParameter('active', 'active')
            ->setParameter('now', $now)
            ->setParameter('periodStart', self::periodStart($now)->setTimezone(new \DateTimeZone('UTC')))
            ->setParameter('scoreVersion', LeaderboardService::SCORE_VERSION)
            ->getQuery()->getResult();
        foreach ($universes as $universe) {
            $this->refresh($universe);
        }
        return count($universes);
    }

    public function forUniverse(PlayerUniverse $viewer): array
    {
        $snapshot = $this->refresh($viewer->universe);
        return $this->dates($snapshot) + [
            'players' => $this->withProtections($viewer, $this->playerRows($snapshot)),
            'guilds' => $this->guildRows($snapshot),
        ];
    }

    /** L’API publie les rangs du relevé et les pseudos actuels. */
    public function publishedRanking(PlayerUniverse $viewer): array
    {
        $snapshot = $this->refresh($viewer->universe);
        return $this->dates($snapshot) + ['players' => array_values($this->playerRows($snapshot))];
    }

    public function page(PlayerUniverse $viewer, string $tab, string $category, string $direction, int $page): array
    {
        $snapshot = $this->refresh($viewer->universe);
        $dates = $this->dates($snapshot);
        if ($tab === 'guilds') {
            return $dates + ['players' => [], 'guilds' => $this->guildRows($snapshot), 'ownRow' => null, 'page' => 1, 'pages' => 1];
        }
        $rows = $this->playerRows($snapshot);
        $own = $rows[$viewer->id] ?? null;
        $field = self::SCORE_FIELDS[$category];
        // Conserver le rang global et le départage d’origine avant de lire les protections de la page.
        usort($rows, static fn(array $a, array $b): int => $direction === 'asc'
            ? $a[$field] <=> $b[$field] ?: $a['ranks'][$category] <=> $b['ranks'][$category]
            : $a['ranks'][$category] <=> $b['ranks'][$category]);
        $pages = max(1, (int) ceil(count($rows) / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $rows = array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        return $dates + ['players' => $this->withProtections($viewer, $rows), 'guilds' => [], 'ownRow' => $own, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<int,array> Lignes publiées indexées par participation. */
    private function playerRows(LeaderboardSnapshot $snapshot): array
    {
        $players = [];
        $names = $this->repo->leaderboardNames($snapshot->universe);
        foreach ($this->publishedPlayers($snapshot, $this->excludedMemberships($snapshot->universe)) as $row) {
            $id = $row['membership_id'];
            if (isset($names[$id])) {
                $players[$id] = $row + ['credit_cents' => 0, 'username' => $names[$id]];
            }
        }
        foreach (['buildings' => 'building_points', 'research' => 'research_points', 'credits' => 'credit_cents'] as $category => $field) {
            if (!array_filter($players, static fn(array $row): bool => !isset($row['ranks'][$category]))) {
                continue;
            }
            $sorted = $players;
            usort($sorted, static fn(array $a, array $b): int => $b[$field] <=> $a[$field] ?: strcasecmp($a['username'], $b['username']));
            $ranks = array_flip(array_column($sorted, 'membership_id'));
            foreach ($players as &$player) {
                $player['ranks'][$category] ??= $ranks[$player['membership_id']] + 1;
                $player['score_changes'][$category] ??= null;
                $player['rank_changes'][$category] ??= null;
            }
            unset($player);
        }
        return $players;
    }

    private function withProtections(PlayerUniverse $viewer, array $rows): array
    {
        $scores = $this->scores->scoresForMembers($viewer, array_column($rows, 'membership_id'));
        $current = [];
        foreach ($scores as $score) {
            $current[$score['membership']->id] = $score;
        }
        $players = [];
        foreach ($rows as $row) {
            $score = $current[$row['membership_id']] ?? null;
            if ($score !== null) {
                unset($row['username']);
                $players[] = $row + ['membership' => $score['membership'], 'protection' => $score['protection']];
            }
        }
        return $players;
    }

    private function guildRows(LeaderboardSnapshot $snapshot): array
    {
        $guilds = [];
        $currentGuilds = [];
        foreach ($this->repo->all(Guild::class, ['universe' => $snapshot->universe, 'archivedAt' => null]) as $guild) {
            $currentGuilds[$guild->id] = $guild;
        }
        foreach ($snapshot->guilds as $row) {
            if (isset($currentGuilds[$row['guild_id']])) {
                $guilds[] = $row + ['guild' => $currentGuilds[$row['guild_id']]];
            }
        }
        return $guilds;
    }

    private function dates(LeaderboardSnapshot $snapshot): array
    {
        return [
            'updated_at' => $snapshot->updatedAt,
            'comparison_at' => $snapshot->comparisonAt,
            'next_update' => self::periodStart($this->clock->now())->modify('+12 hours'),
        ];
    }

    /** Scores du profil : le recalcul quotidien reste commun, sans enrichissement de tout l’univers à chaud. */
    public function forPlayer(PlayerUniverse $viewer, PlayerUniverse $target): array
    {
        if (!$viewer->isPlayerControlled() || !$target->isPlayerControlled() || $target->universe->id !== $viewer->universe->id) {
            throw new \DomainException('Commandant inaccessible dans cet univers.');
        }
        $snapshot = $this->refresh($viewer->universe);
        $excluded = $this->excludedMemberships($viewer->universe);
        if (isset($excluded[$target->id])) {
            return ['player' => null, 'updated_at' => $snapshot->updatedAt, 'unranked' => true];
        }
        foreach ($this->publishedPlayers($snapshot, $excluded) as $row) {
            if ($row['membership_id'] !== $target->id) {
                continue;
            }
            if (!isset($row['ranks']['buildings'], $row['ranks']['research'], $row['ranks']['credits'])) {
                // Les anciens snapshots complètent ces rangs avec le départage actuel par pseudo.
                $legacy = $this->playerRows($snapshot)[$target->id] ?? null;
                $row = $legacy === null ? null : ($this->withProtections($viewer, [$legacy])[0] ?? null);
            }
            return ['player' => $row, 'updated_at' => $snapshot->updatedAt];
        }
        return ['player' => null, 'updated_at' => $snapshot->updatedAt];
    }

    private function refresh(Universe $universe): LeaderboardSnapshot
    {
        $periodStart = self::periodStart($this->clock->now());
        $snapshot = $this->repo->one(LeaderboardSnapshot::class, ['universe' => $universe]);
        if ($this->isCurrent($snapshot, $periodStart)) {
            return $snapshot;
        }
        // Rattraper les constructions terminées, même si le consommateur vient de redémarrer.
        foreach ($this->repo->all(PlayerUniverse::class, ['universe' => $universe]) as $membership) {
            if ($membership->isPlayerControlled()) {
                $this->queues->synchronize($membership);
            }
        }
        return $this->manager->transaction(function () use ($universe): LeaderboardSnapshot {
            // Le verrou de l'univers sérialise l'initialisation et les recalculs concurrents.
            $this->manager->lock($universe);
            $snapshot = $this->repo->one(LeaderboardSnapshot::class, ['universe' => $universe]);
            if ($snapshot !== null) {
                $this->manager->lock($snapshot);
            }
            $now = $this->clock->now();
            if ($this->isCurrent($snapshot, self::periodStart($now))) {
                return $snapshot;
            }
            // En Alpha, le premier recalcul pondéré se compare aussi au dernier relevé brut.
            $excluded = $this->excludedMemberships($universe);
            $previousPlayers = $snapshot === null ? [] : array_column($this->publishedPlayers($snapshot, $excluded), null, 'membership_id');
            $previousGuilds = $snapshot === null ? [] : array_column($snapshot->guilds, null, 'guild_id');
            $viewer = null;
            foreach ($this->repo->all(PlayerUniverse::class, ['universe' => $universe]) as $membership) {
                if ($membership->isPlayerControlled()) {
                    $viewer = $membership;
                    break;
                }
            }
            $allScores = $viewer === null ? [] : $this->scores->playerScores($viewer);
            $guildRows = $viewer === null ? [] : $this->scores->guildsForUniverse($viewer, $allScores);
            $eligible = array_filter($allScores, static fn (array $row): bool => !isset($excluded[$row['membership']->id]));
            $rows = $this->scores->rankPlayers($eligible);
            // Les crédits sont relevés avec le classement, sous le même verrou que les échanges.
            $credits = $this->em->getConnection()->fetchAllKeyValue(
                'SELECT a.membership_id, a.cents FROM market_account a
                 JOIN player_universe m ON m.id = a.membership_id
                 WHERE m.universe_id = ? AND m.player_id IS NOT NULL AND m.forgotten_at IS NULL',
                [$universe->id],
            );
            $byWealth = $rows;
            usort($byWealth, static fn (array $a, array $b): int =>
                ($credits[$b['membership']->id] ?? 0) <=> ($credits[$a['membership']->id] ?? 0)
                ?: strcasecmp($a['membership']->player->username, $b['membership']->player->username)
            );
            $wealthRanks = [];
            foreach ($byWealth as $index => $entry) {
                $wealthRanks[$entry['membership']->id] = $index + 1;
            }
            $players = [];
            foreach ($rows as $row) {
                $id = $row['membership']->id;
                $row['credit_cents'] = (int) ($credits[$id] ?? 0);
                $row['ranks']['credits'] = $wealthRanks[$id];
                unset($row['membership'], $row['protection']);
                $old = $previousPlayers[$id] ?? null;
                foreach (self::SCORE_FIELDS as $sort => $field) {
                    $row['score_changes'][$sort] = !isset($old[$field]) ? null : $row[$field] - $old[$field];
                    $row['rank_changes'][$sort] = !isset($old['ranks'][$sort]) ? null : $old['ranks'][$sort] - $row['ranks'][$sort];
                }
                $players[] = $row + ['membership_id' => $id];
            }
            $guilds = [];
            foreach ($guildRows as $row) {
                $id = $row['guild']->id;
                unset($row['guild']);
                $old = $previousGuilds[$id] ?? null;
                $row['points_change'] = $old === null ? null : $row['total_points'] - $old['total_points'];
                $row['rank_change'] = $old === null ? null : $old['rank'] - $row['rank'];
                $guilds[] = $row + ['guild_id' => $id];
            }
            $snapshot ??= new LeaderboardSnapshot();
            $snapshot->universe = $universe;
            $snapshot->comparisonAt = isset($snapshot->updatedAt) ? $snapshot->updatedAt : null;
            $snapshot->scoreVersion = LeaderboardService::SCORE_VERSION;
            $snapshot->updatedAt = $now->setTimezone(new \DateTimeZone('UTC'));
            $snapshot->players = $players;
            $snapshot->guilds = $guilds;
            $this->manager->save($snapshot);
            return $snapshot;
        });
    }

    /** @return array<int,true> Participations hors classement dans cet univers. */
    private function excludedMemberships(Universe $universe): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT m.id FROM player_universe m WHERE m.universe_id = ?
             AND (m.player_id IS NULL OR m.forgotten_at IS NOT NULL OR m.player_id =
                  (SELECT c.player_id FROM command_centre c WHERE c.id = ?))',
            [$universe->id, CommandCentre::ID],
        );
        return array_fill_keys($ids, true);
    }

    /** Un relevé antérieur conserve ses valeurs, ses départages et son heure de calcul. */
    private function publishedPlayers(LeaderboardSnapshot $snapshot, array $excludedIds): array
    {
        if (!$excludedIds) {
            return $snapshot->players;
        }
        $rows = array_column($snapshot->players, null, 'membership_id');
        $excluded = array_intersect_key($rows, $excludedIds);
        if (!$excluded) {
            return $snapshot->players;
        }
        $rows = array_diff_key($rows, $excludedIds);
        foreach (['points', 'buildings', 'research', 'fleet', 'planets', 'credits'] as $category) {
            // Les rangs archivés gardent l’ordre exact des égalités lors du relevé.
            $order = [];
            foreach ($rows as $id => $row) {
                if (isset($row['ranks'][$category])) {
                    $order[$id] = $row['ranks'][$category];
                }
            }
            asort($order, SORT_NUMERIC);
            $previousExcluded = [];
            foreach ($excluded as $row) {
                if (isset($row['ranks'][$category], $row['rank_changes'][$category])) {
                    $previousExcluded[] = $row['ranks'][$category] + $row['rank_changes'][$category];
                }
            }
            $rank = 0;
            foreach ($order as $id => $recordedRank) {
                $rows[$id]['ranks'][$category] = ++$rank;
                $change = $rows[$id]['rank_changes'][$category] ?? null;
                $rows[$id]['rank_changes'][$category] = null;
                if ($change !== null && count($previousExcluded) === count($excluded)) {
                    $previous = $recordedRank + $change;
                    $removedBefore = count(array_filter($previousExcluded, static fn (int $position): bool => $position < $previous));
                    $rows[$id]['rank_changes'][$category] = $previous - $removedBefore - $rank;
                }
            }
        }
        return array_values($rows);
    }

    private function isCurrent(?LeaderboardSnapshot $snapshot, \DateTimeImmutable $periodStart): bool
    {
        return $snapshot !== null
            && $snapshot->scoreVersion === LeaderboardService::SCORE_VERSION
            && $snapshot->updatedAt >= $periodStart;
    }

    private static function periodStart(\DateTimeImmutable $at): \DateTimeImmutable
    {
        $local = $at->setTimezone(new \DateTimeZone(self::TIMEZONE));
        return $local->setTime((int) $local->format('G') >= 12 ? 12 : 0, 0);
    }
}
