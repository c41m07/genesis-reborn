<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203093000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Valeur de construction des pirates effectivement détruits par vague de Northpol.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE northpol_wave ADD destroyed_pirate_value JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les valeurs de combat servent aux convois déjà engagés.');
    }
}
