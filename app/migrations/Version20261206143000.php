<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206143000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enregistre les nouvelles attaques JcJ avec leur cible et leur guilde au départ.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE attack_commitment (
            id INT AUTO_INCREMENT NOT NULL, universe_id INT NOT NULL, defender_id INT NOT NULL,
            attacker_id INT NOT NULL, guild_id INT DEFAULT NULL, fleet_id INT NOT NULL, counted TINYINT NOT NULL,
            departed_at DATETIME NOT NULL, impact_at DATETIME DEFAULT NULL,
            INDEX attack_personal_window (universe_id, defender_id, attacker_id, impact_at),
            INDEX attack_guild_window (universe_id, defender_id, guild_id, impact_at),
            PRIMARY KEY(id),
            CONSTRAINT fk_attack_commitment_universe FOREIGN KEY (universe_id) REFERENCES universe (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM attack_commitment LIMIT 1'), 'Des départs JcJ sont déjà enregistrés.');
        $this->addSql('DROP TABLE attack_commitment');
    }
}
