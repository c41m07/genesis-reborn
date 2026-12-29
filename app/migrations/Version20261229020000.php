<?php

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229020000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE planet_occupation ADD final_enabled TINYINT(1) DEFAULT 0 NOT NULL, ADD final_combat_id INT DEFAULT NULL, ADD checked_at DATETIME DEFAULT NULL, ADD next_check_at DATETIME DEFAULT NULL, ADD checks INT DEFAULT 0 NOT NULL, ADD wait_reason VARCHAR(32) DEFAULT NULL, ADD INDEX occupation_due_idx (status, capture_at)");
        // Une ancienne occupation déjà échue nécessite une adoption individuelle.
        $this->addSql("UPDATE planet_occupation SET final_enabled=1, next_check_at=capture_at WHERE status='active' AND capture_at > UTC_TIMESTAMP()");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM planet_occupation WHERE final_combat_id IS NOT NULL OR checks>0 LIMIT 1'), 'Conserver les contrôles et les combats finaux.');
        $this->addSql('ALTER TABLE planet_occupation DROP INDEX occupation_due_idx, DROP final_enabled, DROP final_combat_id, DROP checked_at, DROP next_check_at, DROP checks, DROP wait_reason');
    }
}
