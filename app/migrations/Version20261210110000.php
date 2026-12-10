<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conserve la version des CGU acceptée à l’inscription et la date UTC.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE registration_terms_acceptance (player_id INT NOT NULL, version VARCHAR(32) NOT NULL, accepted_at DATETIME NOT NULL, PRIMARY KEY (player_id), FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM registration_terms_acceptance LIMIT 1'), 'Des acceptations sont enregistrées.');
        $this->addSql('DROP TABLE registration_terms_acceptance');
    }
}
