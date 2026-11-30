<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129235500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hauts faits par compte et univers, titres acquis et nouveautés à consulter.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE profile_cosmetic ADD achievement_unread TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TABLE achievement_progress (
            player_id INT NOT NULL, universe_id INT NOT NULL, track VARCHAR(16) NOT NULL, amount DOUBLE PRECISION NOT NULL, milestones JSON NOT NULL,
            PRIMARY KEY (player_id, universe_id, track), INDEX IDX_ACHIEVEMENT_UNIVERSE (universe_id),
            CONSTRAINT FK_EE83DC2B99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE,
            CONSTRAINT FK_EE83DC2B5CD9AF2 FOREIGN KEY (universe_id) REFERENCES universe (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB');
        $this->addSql("INSERT INTO profile_cosmetic (player_id,code,awarded_at,equipped,achievement_unread)
            SELECT DISTINCT COALESCE(m.player_id,m.former_player_id),'achievement_alpha',UTC_TIMESTAMP(),0,1
            FROM player_universe m JOIN universe u ON u.id=m.universe_id
            WHERE BINARY u.name='AlphaTest' AND COALESCE(m.player_id,m.former_player_id) IS NOT NULL");

        // La première découverte persistée est celle de la colonie de départ.
        $this->addSql("INSERT INTO achievement_progress (player_id,universe_id,track,amount,milestones)
            SELECT m.player_id,m.universe_id,'exploration',LEAST(30,COUNT(DISTINCT d.solar_system_id)),
                JSON_ARRAYAGG(DISTINCT d.solar_system_id ORDER BY d.solar_system_id LIMIT 30)
            FROM player_discovery d JOIN player_universe m ON m.id=d.player_universe_id
            JOIN (SELECT player_universe_id,MIN(id) AS starting_id FROM player_discovery GROUP BY player_universe_id) first_discovery
              ON first_discovery.player_universe_id=m.id AND d.id<>first_discovery.starting_id
            WHERE m.player_id IS NOT NULL GROUP BY m.player_id,m.universe_id");
        // Associer la preuve du guide à la prise de possession exacte évite de compter une conquête.
        $this->addSql("INSERT INTO achievement_progress (player_id,universe_id,track,amount,milestones)
            SELECT m.player_id,m.universe_id,'colonies',1,JSON_ARRAY(MIN(p.id))
            FROM first_step_completion c JOIN player_universe m ON m.id=c.player_universe_id
            JOIN planet p ON p.owner_id=m.id AND p.acquired_at=c.completed_at
            JOIN fleet f ON f.destination_id=p.id AND f.player_universe_id=m.id AND f.mission='colonize'
            WHERE c.step_key='colonization' AND m.player_id IS NOT NULL GROUP BY m.player_id,m.universe_id");
        // Les rapports conservés attestent les cibles espionnées et le fret réellement déchargé.
        $this->addSql("INSERT INTO achievement_progress (player_id,universe_id,track,amount,milestones)
            SELECT m.player_id,m.universe_id,'spy',LEAST(30,COUNT(DISTINCT r.target_id)),
                JSON_ARRAYAGG(DISTINCT r.target_id ORDER BY r.target_id LIMIT 30)
            FROM espionage_report r JOIN player_universe m ON m.id=r.sender_id
            WHERE r.result='success' AND m.player_id IS NOT NULL GROUP BY m.player_id,m.universe_id");
        $this->addSql("INSERT INTO achievement_progress (player_id,universe_id,track,amount,milestones)
            SELECT m.player_id,m.universe_id,'research',LEAST(100,SUM(t.level)),'[]'
            FROM player_technology t JOIN player_universe m ON m.id=t.player_universe_id
            WHERE m.player_id IS NOT NULL GROUP BY m.player_id,m.universe_id");
        $this->addSql("INSERT INTO achievement_progress (player_id,universe_id,track,amount,milestones)
            SELECT m.player_id,m.universe_id,'freight',LEAST(10000000,SUM(j.amount)),'[]'
            FROM transport_report r JOIN player_universe m ON m.id=r.sender_id JOIN fleet f ON f.id=r.fleet_id
            CROSS JOIN JSON_TABLE(r.snapshot,'$.delivered.*' COLUMNS(amount DOUBLE PATH '$')) AS j
            WHERE m.player_id IS NOT NULL AND r.sender_id=r.recipient_id AND r.status='delivered'
              AND f.home_planet_id<>f.destination_id GROUP BY m.player_id,m.universe_id");

        // PHP fournit le calendrier parisien même si les tables de fuseaux de MariaDB sont vides.
        $dates = [];
        $paris = new \DateTimeZone('Europe/Paris');
        $utc = new \DateTimeZone('UTC');
        $rows = $this->connection->iterateAssociative('SELECT m.player_id,m.universe_id,c.settled_at,c.delivered
            FROM guild_hall_convoy c JOIN fleet f ON f.id=c.fleet_id JOIN player_universe m ON m.id=f.player_universe_id
            WHERE m.player_id IS NOT NULL AND c.settled_at IS NOT NULL AND c.ship_donation=0 AND c.command_station=0');
        foreach ($rows as $row) {
            if (array_sum(json_decode($row['delivered'], true, flags: JSON_THROW_ON_ERROR)) <= 0) {
                continue;
            }
            $key = $row['player_id'].'/'.$row['universe_id'];
            if (count($dates[$key] ?? []) < 30) {
                $day = (new \DateTimeImmutable($row['settled_at'], $utc))->setTimezone($paris)->format('Y-m-d');
                $dates[$key][$day] = true;
            }
        }
        foreach ($dates as $key => $days) {
            [$player, $universe] = explode('/', $key);
            $this->addSql("INSERT INTO achievement_progress (player_id,universe_id,track,amount,milestones) VALUES (?,?,'hall',?,?)",
                [$player, $universe, count($days), json_encode(array_keys($days), JSON_THROW_ON_ERROR)]);
        }
        foreach (['exploration' => [1,5,15,30], 'colonies' => [1], 'research' => [5,20,50,100], 'spy' => [1,5,15,30], 'freight' => [10000,100000,1000000,10000000], 'hall' => [1,7,15,30]] as $track => $thresholds) {
            foreach ($thresholds as $threshold) {
                $this->addSql('INSERT INTO profile_cosmetic (player_id,code,awarded_at,equipped,achievement_unread)
                    SELECT DISTINCT player_id,?,UTC_TIMESTAMP(),0,1 FROM achievement_progress WHERE track=? AND amount>=?',
                    ['achievement_'.$track.'_'.$threshold, $track, $threshold]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('La progression et les titres déjà acquis doivent être conservés.');
    }
}
