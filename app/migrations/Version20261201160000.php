<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Désignation du Centre de commandement et reçus de transmission.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE command_centre (id INT NOT NULL, player_id INT DEFAULT NULL, INDEX IDX_79E3233699E6F5DF (player_id), PRIMARY KEY(id), FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('INSERT INTO command_centre (id) VALUES (1)');
        $this->addSql('ALTER TABLE admin_audit_log ADD operation_key VARCHAR(32) DEFAULT NULL, ADD UNIQUE INDEX UNIQ_1F16C5C795B1BD95 (operation_key)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('La désignation et les reçus de transmission doivent être conservés.');
    }
}
