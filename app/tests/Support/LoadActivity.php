<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\{Fleet, FleetShip, Planet, PlanetBuilding, PlanetResource};
use App\Service\Fleet\FleetService;
use App\Service\Queue\QueueService;
use Doctrine\ORM\EntityManagerInterface;

/** Préparation réservée à l’univers synthétique du banc HTTP, avant le démarrage du relais. */
final class LoadActivity
{
    public static function prepare(EntityManagerInterface $em, QueueService $queues, FleetService $fleets, int $players): void
    {
        $db = $em->getConnection();
        $pairs = $db->fetchAllAssociative(<<<'SQL'
            SELECT m.id AS member_id, MIN(p.id) AS origin, MAX(p.id) AS target
            FROM planet p JOIN player_universe m ON m.id = p.owner_id JOIN player a ON a.id = m.player_id
            WHERE a.username LIKE 'Volume%' AND a.current_player_universe_id = m.id
            GROUP BY m.id, p.solar_system_id HAVING COUNT(*) > 1
            ORDER BY m.id, MIN(p.id)
            SQL);
        $seen = [];
        foreach ($pairs as $pair) {
            if (isset($seen[$pair['member_id']])) {
                continue;
            }
            $origin = $em->find(Planet::class, $pair['origin']);
            $member = $origin->owner;
            $seen[$member->id] = true;
            foreach ($em->getRepository(PlanetResource::class)->findBy(['planet' => $origin]) as $stock) {
                $stock->currentStock = 100000;
            }
            $lab = new PlanetBuilding();
            $lab->planet = $origin;
            $lab->slug = 'lab';
            $lab->level = 1;
            $em->persist($lab);
            $idle = $em->getRepository(Fleet::class)->findOneBy(['homePlanet' => $origin, 'status' => 'idle']) ?? new Fleet();
            $idle->playerUniverse = $member;
            $idle->homePlanet = $origin;
            $em->persist($idle);
            $ship = new FleetShip();
            $ship->fleet = $idle;
            $ship->slug = 'transport';
            $ship->quantity = 2;
            $em->persist($ship);
            $em->flush();

            $queues->add($member, $origin, 'buildings', 'mine_metal', 1, bin2hex(random_bytes(16)));
            $queues->add($member, $origin, 'technologies', 'engineering_foundations', 1, bin2hex(random_bytes(16)));
            $fleets->send($member, $origin, 'station', (int) $pair['target'], ['transport' => 2], 1, [], bin2hex(random_bytes(16)));
            $em->clear();
        }
        if (count($seen) !== $players || (int) $db->fetchOne("SELECT COUNT(*) FROM outbox_message WHERE kind IN ('queue','fleet')") !== 3 * $players) {
            throw new \RuntimeException('Ordres incomplets sur le banc de charge.');
        }

        // Les connexions et le classement de chauffe ne doivent pas consommer les échéances du test.
        $db->executeStatement('UPDATE queue_item SET started_at = UTC_TIMESTAMP() + INTERVAL 1 DAY');
        $db->executeStatement("UPDATE fleet SET arrival_at = UTC_TIMESTAMP() + INTERVAL 1 DAY WHERE status = 'traveling'");
        $db->executeStatement("UPDATE outbox_message SET due_at = UTC_TIMESTAMP() + INTERVAL 1 DAY WHERE kind IN ('queue','fleet')");
    }
}
