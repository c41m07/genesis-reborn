<?php
declare(strict_types=1);

namespace App\Repository;

use App\Entity\{Fleet, Planet, PlayerUniverse};
use Doctrine\DBAL\{ArrayParameterType, Connection};

final readonly class AttackCommitmentRepository
{
    public function __construct(private Connection $db) {}

    /** Les deux parcours de départ détiennent le verrou univers avant la première lecture du devis. */
    public function occupied(PlayerUniverse $target, array $attackerIds, ?int $guild, \DateTimeImmutable $now): array
    {
        // Le trajet courant donne l’échéance après boost. Un rappel, une annulation ou la
        // réutilisation de la flotte au Hall libère la réservation sans effacer un impact acquis.
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT a.attacker_id, a.guild_id, COALESCE(a.impact_at, f.arrival_at) AS impact
            FROM attack_commitment a LEFT JOIN fleet f ON f.id = a.fleet_id
            WHERE a.universe_id = :universe AND a.defender_id = :target AND a.counted = 1
              AND (a.attacker_id IN (:attackers) OR a.guild_id = :guild)
              AND (a.impact_at > :since OR (a.impact_at IS NULL AND f.status = 'traveling'
                   AND f.mission IN ('attack', 'hall_command') AND JSON_VALUE(f.navigation, '$.attack_commitment') = a.id))
            ORDER BY impact
            SQL, ['universe' => $target->universe->id, 'target' => $target->id, 'attackers' => $attackerIds,
                'guild' => $guild, 'since' => self::utc($now->modify('-24 hours'))], ['attackers' => ArrayParameterType::INTEGER]);
    }

    /** Reprendre les raids déjà lancés avant l’introduction du calendrier individuel. */
    public function lastNativeDeparture(Planet $origin): ?int
    {
        $at = $this->db->fetchOne('SELECT MAX(a.departed_at) FROM attack_commitment a
            JOIN player_universe npc ON npc.id = a.attacker_id
            WHERE npc.native_npc_origin_id = ? AND a.universe_id = ?', [$origin->id, $origin->solarSystem->galaxy->universe->id]);
        return $at === null ? null : (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->getTimestamp();
    }

    /** Toutes les origines PNJ partagent les places du défenseur. Le verrou univers sérialise les départs. */
    public function nativeRaidCount(PlayerUniverse $target, \DateTimeImmutable $now): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM attack_commitment a
            JOIN player_universe npc ON npc.id = a.attacker_id AND npc.native_npc_origin_id IS NOT NULL
            LEFT JOIN fleet f ON f.id = a.fleet_id
            WHERE a.universe_id = ? AND a.defender_id = ? AND a.counted = 1
              AND (a.impact_at > ? OR (a.impact_at IS NULL AND f.status = 'traveling'
                    AND f.mission = 'attack' AND JSON_VALUE(f.navigation, '$.attack_commitment') = a.id))",
            [$target->universe->id, $target->id, self::utc($now->modify('-24 hours'))]);
    }

    public function hasRecentDeparture(PlayerUniverse $sender, PlayerUniverse $target, \DateTimeImmutable $at): bool
    {
        $at = $at->setTimezone(new \DateTimeZone('UTC'));
        return (bool) $this->db->fetchOne('SELECT 1 FROM attack_commitment
            WHERE universe_id = ? AND attacker_id = ? AND defender_id = ? AND departed_at > ? AND departed_at <= ? LIMIT 1',
            [$target->universe->id, $sender->id, $target->id, self::utc($at->modify('-24 hours')), self::utc($at)]);
    }

    public function reserve(Fleet $fleet, PlayerUniverse $target, ?int $guildId, bool $counted): void
    {
        $this->db->insert('attack_commitment', ['universe_id' => $target->universe->id,
            'defender_id' => $target->id, 'attacker_id' => $fleet->playerUniverse->id, 'guild_id' => $guildId,
            'fleet_id' => $fleet->id, 'counted' => (int) $counted, 'departed_at' => self::utc($fleet->departureAt)]);
        $fleet->navigation['attack_commitment'] = (int) $this->db->lastInsertId();
    }

    public function arrive(Fleet $fleet): bool
    {
        $id = $fleet->navigation['attack_commitment'] ?? null;
        if ($id === null) {
            // Les ordres antérieurs au changement gardent leur trajet et leurs droits d’arrivée.
            return true;
        }

        return 1 === $this->db->executeStatement('UPDATE attack_commitment SET impact_at = :impact
            WHERE id = :id AND universe_id = :universe AND fleet_id = :fleet AND attacker_id = :attacker
              AND defender_id = :target AND impact_at IS NULL', [
            'impact' => self::utc($fleet->arrivalAt), 'id' => $id, 'fleet' => $fleet->id,
            'universe' => $fleet->playerUniverse->universe->id, 'attacker' => $fleet->playerUniverse->id,
            'target' => $fleet->destination?->owner?->id,
        ]);
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
