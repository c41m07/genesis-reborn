<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rattache les échanges, cours et dépôts à leur station et conserve la durée des convois.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE resource_market ADD station INT NOT NULL DEFAULT 0, ADD opened_at DATETIME DEFAULT NULL, DROP PRIMARY KEY, ADD PRIMARY KEY(universe_id,station)');
        $this->addSql('ALTER TABLE market_trade ADD station INT NOT NULL DEFAULT 0, ADD leg_seconds INT NOT NULL DEFAULT 1800');
        $this->addSql('ALTER TABLE market_account ADD station_goods JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE market_offer ADD station INT NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE market_player_sale ADD station INT NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE market_merchant_delivery ADD station INT NOT NULL DEFAULT 0, DROP INDEX market_merchant_occurrence, ADD UNIQUE INDEX market_merchant_occurrence (universe_id,station,occurrence)');
        // Les actifs historiques restent à la station initiale. Seul le stock de départ est créé ailleurs.
        $this->addSql("INSERT INTO resource_market (universe_id,station,opened_at,enabled,stock,targets,pressure,last_occurrence)
            SELECT m.universe_id,g.id,UTC_TIMESTAMP(),m.enabled,IF(m.enabled,m.targets,'{}'),m.targets,'{}',m.last_occurrence
            FROM resource_market m JOIN galaxy g ON g.universe_id=m.universe_id
            WHERE m.station=0 AND g.id<>(SELECT MIN(a.id) FROM galaxy a WHERE a.universe_id=m.universe_id)");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM resource_market WHERE station<>0 LIMIT 1'), 'Des stations galactiques existent.');
        foreach (['market_trade','market_offer','market_player_sale','market_merchant_delivery'] as $table) {
            $this->abortIf((bool) $this->connection->fetchOne("SELECT 1 FROM $table WHERE station<>0 LIMIT 1"), 'Des échanges galactiques existent.');
        }
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM market_account WHERE station_goods IS NOT NULL LIMIT 1'), 'Des dépôts galactiques existent.');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM market_trade WHERE leg_seconds<>1800 LIMIT 1'), 'Des convois intergalactiques existent.');
        $this->addSql('ALTER TABLE market_merchant_delivery DROP INDEX market_merchant_occurrence, ADD UNIQUE INDEX market_merchant_occurrence(universe_id,occurrence), DROP station');
        $this->addSql('ALTER TABLE market_player_sale DROP station');
        $this->addSql('ALTER TABLE market_offer DROP station');
        $this->addSql('ALTER TABLE market_account DROP station_goods');
        $this->addSql('ALTER TABLE market_trade DROP leg_seconds, DROP station');
        $this->addSql('ALTER TABLE resource_market DROP PRIMARY KEY, ADD PRIMARY KEY(universe_id), DROP station, DROP opened_at');
    }
}
