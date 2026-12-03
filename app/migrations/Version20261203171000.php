<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203171000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rapports de combat personnels de Voraclys et avis de lecture.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE voraclys_report (
            id INT AUTO_INCREMENT NOT NULL, membership_id INT NOT NULL, appearance_id INT NOT NULL,
            engagement_key VARCHAR(64) NOT NULL, phase VARCHAR(16) NOT NULL, outcome VARCHAR(24) NOT NULL,
            location VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, rounds JSON NOT NULL,
            PRIMARY KEY(id), UNIQUE INDEX voraclys_report_engagement (membership_id, appearance_id, engagement_key),
            INDEX voraclys_report_recipient_date (membership_id, created_at),
            CONSTRAINT fk_voraclys_report_member FOREIGN KEY (membership_id) REFERENCES player_universe (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('ALTER TABLE report_notice ADD voraclys_report_id INT DEFAULT NULL,
            DROP CONSTRAINT report_notice_one_report,
            ADD CONSTRAINT report_notice_one_report CHECK ((combat_log_id IS NOT NULL) + (espionage_report_id IS NOT NULL) + (transport_report_id IS NOT NULL) + (diplomatic_report_id IS NOT NULL) + (pirate_mission_report_id IS NOT NULL) + (northpol_reward_id IS NOT NULL) + (voraclys_report_id IS NOT NULL) = 1),
            ADD UNIQUE INDEX report_notice_voraclys_unique (player_universe_id, voraclys_report_id),
            ADD INDEX report_notice_voraclys_idx (voraclys_report_id),
            ADD CONSTRAINT fk_report_notice_voraclys FOREIGN KEY (voraclys_report_id) REFERENCES voraclys_report (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM voraclys_report LIMIT 1'), 'Des rapports de chasse sont conservés.');
        $this->addSql('ALTER TABLE report_notice DROP FOREIGN KEY fk_report_notice_voraclys, DROP CONSTRAINT report_notice_one_report, ADD CONSTRAINT report_notice_one_report CHECK ((combat_log_id IS NOT NULL) + (espionage_report_id IS NOT NULL) + (transport_report_id IS NOT NULL) + (diplomatic_report_id IS NOT NULL) + (pirate_mission_report_id IS NOT NULL) + (northpol_reward_id IS NOT NULL) = 1), DROP INDEX report_notice_voraclys_unique, DROP INDEX report_notice_voraclys_idx, DROP COLUMN voraclys_report_id');
        $this->addSql('DROP TABLE voraclys_report');
    }
}
