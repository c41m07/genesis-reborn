<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207213500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Progression des planètes PNJ, identité de leurs flottes et réservations des attaques reçues.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE planet_occupation ADD destructive TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE planet ADD npc_world_destroyed TINYINT(1) NOT NULL DEFAULT 0, ADD npc_development JSON DEFAULT NULL, ADD npc_next_action_at DATETIME DEFAULT NULL, ADD INDEX native_npc_due_idx (npc_planet, owner_id, npc_next_action_at, id)');
        $this->addSql('ALTER TABLE player_universe ADD native_npc_origin_id INT DEFAULT NULL, ADD UNIQUE INDEX UNIQ_67E279D538D8E974 (native_npc_origin_id), ADD CONSTRAINT FK_67E279D538D8E974 FOREIGN KEY (native_npc_origin_id) REFERENCES planet (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne("SELECT 1 FROM fleet WHERE mission = 'conquer' AND status IN ('traveling', 'attacking', 'occupying') AND JSON_VALUE(navigation, '$.conquest_order') = 'destroy' LIMIT 1"), 'Des flottes ont un ordre de destruction en cours.');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM planet_occupation WHERE destructive = 1 LIMIT 1'), 'Des occupations avec ordre de destruction sont enregistrées.');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM planet WHERE npc_development IS NOT NULL LIMIT 1'), 'Des PNJ ont commencé leur développement.');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM player_universe WHERE native_npc_origin_id IS NOT NULL LIMIT 1'), 'Des départs PNJ sont enregistrés.');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM planet WHERE npc_world_destroyed = 1 LIMIT 1'), 'Des mondes PNJ ont été détruits.');
        $this->addSql('ALTER TABLE player_universe DROP FOREIGN KEY FK_67E279D538D8E974, DROP INDEX UNIQ_67E279D538D8E974, DROP native_npc_origin_id');
        $this->addSql('ALTER TABLE planet_occupation DROP destructive');
        $this->addSql('ALTER TABLE planet DROP npc_world_destroyed, DROP INDEX native_npc_due_idx, DROP npc_development, DROP npc_next_action_at');
    }
}
