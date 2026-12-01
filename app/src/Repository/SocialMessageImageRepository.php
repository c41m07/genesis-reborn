<?php
declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlayerUniverse;
use Doctrine\DBAL\Connection;

final readonly class SocialMessageImageRepository
{
    public function __construct(private Connection $db) {}

    /** Vérifie le canal et la modération dans la lecture qui remet les pixels. */
    public function forViewer(int $id, PlayerUniverse $viewer): string|false
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT i.encoded FROM social_message_image i
            JOIN social_message m ON m.id = i.message_id
            JOIN player_universe sender ON sender.id = m.sender_id
            LEFT JOIN player_universe recipient ON recipient.id = m.recipient_id
            WHERE m.id = :id AND m.moderated_at IS NULL AND sender.universe_id = :universe
              AND (
                (m.guild_id IS NULL AND m.recipient_id IS NULL)
                OR (m.guild_id IS NULL AND recipient.universe_id = :universe AND (m.sender_id = :viewer OR m.recipient_id = :viewer))
                OR (m.recipient_id IS NULL AND EXISTS (
                    SELECT 1 FROM guild_member gm JOIN guild g ON g.id = gm.guild_id
                    WHERE gm.guild_id = m.guild_id AND gm.player_universe_id = :viewer
                      AND g.universe_id = :universe AND g.archived_at IS NULL
                ))
              )
            SQL, ['id' => $id, 'universe' => $viewer->universe->id, 'viewer' => $viewer->id]);
    }

    public function forOpenReport(int $reportId): string|false
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT i.encoded FROM message_report r JOIN social_message m ON m.id = r.message_id
            JOIN social_message_image i ON i.message_id = m.id
            WHERE r.id = ? AND r.status = 'open' AND m.moderated_at IS NULL
            SQL, [$reportId]);
    }
}
