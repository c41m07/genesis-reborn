<?php

declare(strict_types=1);

namespace App\Service\Player;

use App\Entity\{Player, PlayerUniverse};
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Psr\Clock\ClockInterface;

final readonly class Achievements
{
    // Une action de jeu peut déjà avoir ouvert un instantané avant d’attendre le verrou.
    // Les lectures verrouillantes et la mise à jour associée utilisent la version courante.
    private const CURRENT_VERSION = 'SET STATEMENT innodb_snapshot_isolation=OFF FOR ';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /** Appelé dans la transaction qui valide l’effet métier, après ses contrôles de rejeu. */
    public function record(PlayerUniverse $member, string $track, float $amount = 1, int|string|null $distinct = null): void
    {
        if (!$member->isPlayerControlled() || $amount <= 0) {
            return;
        }
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('La progression doit accompagner la transaction du résultat de jeu.');
        }
        $tiers = AchievementCatalog::TRACKS[$track][2];
        $maximum = array_key_last($tiers);
        $key = [$member->player->id, $member->universe->id, $track];
        // Le compte sérialise aussi deux univers qui débloquent le même titre. Lire la
        // ligne courante avant toute insertion évite de réutiliser un instantané périmé.
        if (!$this->db->fetchOne(self::CURRENT_VERSION.'SELECT id FROM player WHERE id=? AND locked_at IS NULL FOR UPDATE', [$member->player->id])) {
            return;
        }
        $row = $this->db->fetchAssociative(
            self::CURRENT_VERSION.'SELECT amount, milestones FROM achievement_progress WHERE player_id=? AND universe_id=? AND track=? FOR UPDATE', $key);
        $previous = (float) ($row['amount'] ?? 0);
        if ($previous >= $maximum) {
            return;
        }
        $keys = json_decode($row['milestones'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        if ($distinct !== null) {
            if (in_array($distinct, $keys, true)) {
                return;
            }
            $keys[] = $distinct;
        }
        $next = min($maximum, $previous + $amount);
        $encodedKeys = json_encode($keys, JSON_THROW_ON_ERROR);
        if ($row === false) {
            $this->db->executeStatement('INSERT INTO achievement_progress (player_id, universe_id, track, amount, milestones) VALUES (?, ?, ?, ?, ?)',
                [...$key, $next, $encodedKeys]);
        } else {
            $this->db->executeStatement(self::CURRENT_VERSION.'UPDATE achievement_progress SET amount=?, milestones=? WHERE player_id=? AND universe_id=? AND track=?',
                [$next, $encodedKeys, ...$key]);
        }
        foreach ($tiers as $threshold => $label) {
            if ($previous < $threshold && $next >= $threshold) {
                $this->award($member->player, AchievementCatalog::code($track, $threshold));
            }
        }
    }

    public function enteredUniverse(PlayerUniverse $member): void
    {
        if ($member->isPlayerControlled() && $member->universe->name === 'AlphaTest') {
            $this->award($member->player, AchievementCatalog::ALPHA);
        }
    }

    private function award(Player $player, string $code): void
    {
        if ($this->db->fetchOne(self::CURRENT_VERSION.'SELECT id FROM profile_cosmetic WHERE player_id=? AND code=? FOR UPDATE', [$player->id, $code])) {
            return;
        }
        $this->db->executeStatement(
            'INSERT INTO profile_cosmetic (player_id, code, awarded_at, equipped, achievement_unread)
             VALUES (?, ?, ?, 0, 1)',
            [$player->id, $code, $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
    }

    public function unread(Player $player): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM profile_cosmetic WHERE player_id=? AND achievement_unread=1', [$player->id]);
    }

    /** Acquitter après le rendu réussi, seulement les gains réellement présentés. */
    public function markDisplayed(Player $player, array $awards): void
    {
        if ($awards !== []) {
            $this->db->executeStatement('UPDATE profile_cosmetic SET achievement_unread=0 WHERE player_id=? AND id IN (?)',
                [$player->id, array_column($awards, 'id')], [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER]);
        }
    }

    public function page(PlayerUniverse $member): array
    {
        $progress = $this->db->fetchAllAssociativeIndexed('SELECT track, amount, milestones FROM achievement_progress WHERE player_id=? AND universe_id=?',
            [$member->player->id, $member->universe->id]);
        $hallDays = json_decode($progress['hall']['milestones'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        $titles = AchievementCatalog::titles();
        $pirateTitles = [];
        foreach ([ProfileCosmetics::PIRATE_HUNTER_TITLE, ProfileCosmetics::CONFIRMED_PIRATE_HUNTER_TITLE, ProfileCosmetics::SENIOR_PIRATE_HUNTER_TITLE] as $index => $code) {
            $pirateTitles[$code] = ProfileCosmetics::DEFINITIONS[$code] + ['description' => 'Remporter la finale de la campagne pirate T'.($index + 1).'.'];
        }
        $titles += $pirateTitles + ProfileCosmetics::VORACLYS_TITLES;
        $awards = $this->db->fetchAllAssociative(
            'SELECT id, code, awarded_at, achievement_unread FROM profile_cosmetic WHERE player_id=? AND code IN (?) ORDER BY awarded_at DESC, id DESC',
            [$member->player->id, array_keys($titles)], [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::STRING]);
        $new = array_filter($awards, static fn(array $award): bool => (bool) $award['achievement_unread']);
        $tracks = [];
        foreach (AchievementCatalog::TRACKS as $track => [$name, $objective, $tiers]) {
            $levels = [];
            foreach ($tiers as $threshold => $label) {
                $levels[] = ['code' => AchievementCatalog::code($track, $threshold), 'label' => $label, 'threshold' => $threshold];
            }
            $tracks[] = ['name' => $name, 'objective' => $objective, 'creditedToday' => $track === 'hall' && in_array($today, $hallDays, true), 'amount' => (int) ($progress[$track]['amount'] ?? 0), 'levels' => $levels];
        }
        return ['tracks' => $tracks, 'pirateTitles' => $pirateTitles, 'titles' => $titles, 'newAwards' => $new, 'awards' => array_column($awards, null, 'code')];
    }
}
