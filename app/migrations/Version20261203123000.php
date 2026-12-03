<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203123000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Dégâts, réserves et travaux de Voraclys par colonie et apparition.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE planet ADD voraclys_damage JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM planet WHERE JSON_LENGTH(voraclys_damage) > 0 LIMIT 1'), 'La colonne contient des réserves ou des travaux de colonie.');
        $this->addSql('ALTER TABLE planet DROP voraclys_damage');
    }
}
