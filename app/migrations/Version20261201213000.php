<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Pièce jointe privée des messages, stockée séparément de la lecture du fil.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS social_message_image (message_id INT NOT NULL, encoded MEDIUMTEXT NOT NULL, PRIMARY KEY(message_id), FOREIGN KEY (message_id) REFERENCES social_message (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('ALTER TABLE social_message ADD COLUMN IF NOT EXISTS image_digest VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les images partagées par les joueurs doivent être conservées.');
    }
}
