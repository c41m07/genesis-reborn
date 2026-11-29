<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conserver le volume et le prix des ventes conclues entre joueurs, par univers et sans identifiant de commandant.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX audit_target_action_time ON admin_audit_log (target_type, target_id, action, created_at)');
        $this->addSql('CREATE TABLE market_player_sale (
            id INT AUTO_INCREMENT NOT NULL, universe_id INT NOT NULL, resource VARCHAR(12) NOT NULL,
            quantity INT NOT NULL, unit_cents INT NOT NULL, sold_at DATETIME NOT NULL,
            INDEX market_sale_period (universe_id, sold_at), PRIMARY KEY (id),
            FOREIGN KEY (universe_id) REFERENCES universe (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Le journal des ventes conclues doit être conservé.');
    }
}
