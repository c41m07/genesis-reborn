<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partage personnel de production au Hall et conservation des fractions de matériaux.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE guild_member ADD share_production TINYINT(1) NOT NULL DEFAULT 1, ADD share_since DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
        $this->addSql('ALTER TABLE guild_hall_stock ADD production_fractions JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM guild_hall_stock WHERE production_fractions IS NOT NULL LIMIT 1'), 'Des fractions de production ont été enregistrées.');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM guild_member WHERE share_production = 0 LIMIT 1'), 'Des membres ont désactivé leur partage.');
        $this->addSql('ALTER TABLE guild_hall_stock DROP production_fractions');
        $this->addSql('ALTER TABLE guild_member DROP share_production, DROP share_since');
    }
}
