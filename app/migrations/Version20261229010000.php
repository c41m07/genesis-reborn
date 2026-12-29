<?php

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229010000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fleet ADD recovery_attempts INT DEFAULT 0 NOT NULL, ADD recovery_checked_at DATETIME DEFAULT NULL, ADD recovery_after DATETIME DEFAULT NULL, ADD INDEX fleet_recovery_idx (mission, status, arrival_at)');
        $this->addSql('CREATE INDEX publication_target_idx ON outbox_message (kind, target_id, token)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM fleet WHERE recovery_attempts > 0 LIMIT 1'), 'Conserver les compteurs des reprises.');
        $this->addSql('DROP INDEX publication_target_idx ON outbox_message');
        $this->addSql('ALTER TABLE fleet DROP INDEX fleet_recovery_idx, DROP recovery_attempts, DROP recovery_checked_at, DROP recovery_after');
    }
}
