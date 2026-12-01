<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201142000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Créneaux, reçus de flotte et contributions uniques de la Défense de Northpol.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE northpol_edition (id INT AUTO_INCREMENT NOT NULL, reward_packages JSON DEFAULT NULL, reward_destinations JSON DEFAULT NULL, reward_token VARCHAR(36) DEFAULT NULL, rewards_prepared_at DATETIME DEFAULT NULL, published_at DATETIME DEFAULT NULL, starts_at DATETIME NOT NULL, dispatch_at DATETIME NOT NULL, delivery_at DATETIME NOT NULL, universe_id INT NOT NULL, destination_system_id INT DEFAULT NULL, UNIQUE INDEX northpol_edition_universe_start (universe_id, starts_at), INDEX IDX_61BE94BE5CD9AF2 (universe_id), INDEX IDX_61BE94BE81159F5F (destination_system_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('CREATE TABLE northpol_wave (id INT AUTO_INCREMENT NOT NULL, victory TINYINT DEFAULT NULL, resolved_at DATETIME DEFAULT NULL, battle_input JSON DEFAULT NULL, work_plan JSON DEFAULT NULL, work_token VARCHAR(36) DEFAULT NULL, awaiting_arrivals TINYINT DEFAULT 0 NOT NULL, wave_number INT NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, edition_id INT NOT NULL, UNIQUE INDEX northpol_wave_edition_number (edition_id, wave_number), INDEX IDX_F06BC64B74281A5E (edition_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('CREATE TABLE northpol_contribution (wave_id INT NOT NULL, membership_id INT NOT NULL, INDEX IDX_29D4CC6A9461E358 (wave_id), INDEX IDX_29D4CC6A1FB354CD (membership_id), PRIMARY KEY (wave_id, membership_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('CREATE TABLE northpol_flight (id INT AUTO_INCREMENT NOT NULL, composition JSON DEFAULT NULL, withdrawn_at DATETIME DEFAULT NULL, fleet_id INT NOT NULL, due_at DATETIME NOT NULL, dispatch_token VARCHAR(36) NOT NULL, wave_id INT NOT NULL, membership_id INT NOT NULL, UNIQUE INDEX northpol_flight_one_receipt (fleet_id), INDEX IDX_E1FBC17D9461E358 (wave_id), INDEX IDX_E1FBC17D1FB354CD (membership_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('CREATE TABLE northpol_reward (id INT AUTO_INCREMENT NOT NULL, target_planet_id INT DEFAULT NULL, convoy_token VARCHAR(36) DEFAULT NULL, dispatched_at DATETIME DEFAULT NULL, delivered_at DATETIME DEFAULT NULL, delivery_block VARCHAR(24) DEFAULT NULL, delivery_snapshot JSON DEFAULT NULL, tier INT NOT NULL, cargo JSON NOT NULL, reserved_at DATETIME NOT NULL, edition_id INT NOT NULL, membership_id INT NOT NULL, UNIQUE INDEX northpol_reward_edition_membership (edition_id, membership_id), INDEX IDX_6D7D552074281A5E (edition_id), INDEX IDX_6D7D55201FB354CD (membership_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('ALTER TABLE northpol_edition ADD CONSTRAINT FK_61BE94BE5CD9AF2 FOREIGN KEY (universe_id) REFERENCES universe (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE northpol_edition ADD CONSTRAINT FK_61BE94BE81159F5F FOREIGN KEY (destination_system_id) REFERENCES solar_system (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE northpol_wave ADD CONSTRAINT FK_F06BC64B74281A5E FOREIGN KEY (edition_id) REFERENCES northpol_edition (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE northpol_contribution ADD CONSTRAINT FK_29D4CC6A9461E358 FOREIGN KEY (wave_id) REFERENCES northpol_wave (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE northpol_contribution ADD CONSTRAINT FK_29D4CC6A1FB354CD FOREIGN KEY (membership_id) REFERENCES player_universe (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE northpol_flight ADD CONSTRAINT FK_E1FBC17D9461E358 FOREIGN KEY (wave_id) REFERENCES northpol_wave (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE northpol_flight ADD CONSTRAINT FK_E1FBC17D1FB354CD FOREIGN KEY (membership_id) REFERENCES player_universe (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE northpol_reward ADD CONSTRAINT FK_6D7D552074281A5E FOREIGN KEY (edition_id) REFERENCES northpol_edition (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE northpol_reward ADD CONSTRAINT FK_6D7D55201FB354CD FOREIGN KEY (membership_id) REFERENCES player_universe (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE report_notice
            ADD northpol_reward_id INT DEFAULT NULL,
            DROP CONSTRAINT report_notice_one_report,
            ADD CONSTRAINT report_notice_one_report CHECK (
                (combat_log_id IS NOT NULL) + (espionage_report_id IS NOT NULL)
                + (transport_report_id IS NOT NULL) + (diplomatic_report_id IS NOT NULL)
                + (pirate_mission_report_id IS NOT NULL) + (northpol_reward_id IS NOT NULL) = 1
            ),
            ADD INDEX report_notice_northpol_idx (northpol_reward_id),
            ADD UNIQUE INDEX report_notice_northpol_unique (player_universe_id, northpol_reward_id),
            ADD CONSTRAINT FK_61FE905DB774272D FOREIGN KEY (northpol_reward_id) REFERENCES northpol_reward (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les résultats de Northpol et les contributions doivent être conservés.');
    }
}
