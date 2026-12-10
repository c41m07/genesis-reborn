<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Registre durable des échecs Messenger et reçus de reprise individuelle.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE failed_task (
            id INT AUTO_INCREMENT NOT NULL, receipt VARCHAR(64) NOT NULL, status VARCHAR(24) NOT NULL,
            message_type VARCHAR(100) DEFAULT NULL, source VARCHAR(32) DEFAULT NULL, reference_id INT DEFAULT NULL, parent_id INT DEFAULT NULL,
            failed_at DATETIME DEFAULT NULL, recorded_at DATETIME NOT NULL, action_at DATETIME DEFAULT NULL,
            retries INT DEFAULT NULL, error_class VARCHAR(160) DEFAULT NULL, error_summary VARCHAR(160) DEFAULT NULL, token_hash VARCHAR(64) DEFAULT NULL,
            accept_late TINYINT DEFAULT NULL, sealed_message LONGTEXT DEFAULT NULL, import_batch VARCHAR(64) DEFAULT NULL,
            archived_diagnosis VARCHAR(160) DEFAULT NULL, UNIQUE INDEX UNIQ_FAILED_RECEIPT (receipt),
            INDEX failed_status_id (status, id), INDEX failed_type_id (message_type, id),
            INDEX failed_source_id (source, id), INDEX failed_ref_id (reference_id, id),
            INDEX failed_date_id (failed_at, id), INDEX failed_import (import_batch), PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM failed_task LIMIT 1'), 'Le registre contient encore des reçus.');
        $this->addSql('DROP TABLE failed_task');
    }
}
