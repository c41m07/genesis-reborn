<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261205160000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MarketStationUpgradeTest extends KernelTestCase
{
    public function testExistingMarketKeepsItsFundsAndPendingTradeWhenASecondStationIsAdded(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $params = $connection->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('La migration de recette exige la base MariaDB de test isolée.');
        }

        require_once dirname(__DIR__, 2).'/migrations/Version20261205160000.php';
        $prefix = 'market_upgrade_'.bin2hex(random_bytes(5)).'_';
        $tables = ['market_merchant_delivery', 'market_player_sale', 'market_offer', 'market_account', 'market_trade', 'resource_market', 'galaxy', 'universe'];
        // Réutilise les instructions de la migration, uniquement sur les tables synthétiques.
        $sql = static fn (string $statement): string => preg_replace(
            '/\b('.implode('|', $tables).')\b/',
            $prefix.'$1',
            $statement,
        ) ?? throw new \RuntimeException('Échec de la qualification des tables de recette.');

        try {
            $setup = [
                'CREATE TABLE universe (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB',
                'CREATE TABLE galaxy (id INT NOT NULL PRIMARY KEY, universe_id INT NOT NULL) ENGINE=InnoDB',
                'CREATE TABLE resource_market (universe_id INT NOT NULL PRIMARY KEY, enabled TINYINT NOT NULL, stock JSON NOT NULL, targets JSON NOT NULL, pressure JSON NOT NULL, last_occurrence VARCHAR(10) NOT NULL, FOREIGN KEY (universe_id) REFERENCES universe(id) ON DELETE CASCADE) ENGINE=InnoDB',
                'CREATE TABLE market_trade (id INT NOT NULL PRIMARY KEY, universe_id INT NOT NULL, status VARCHAR(18) NOT NULL, pay_quantity INT NOT NULL, receive_quantity INT NOT NULL, due_at DATETIME NOT NULL, FOREIGN KEY (universe_id) REFERENCES universe(id) ON DELETE CASCADE) ENGINE=InnoDB',
                'CREATE TABLE market_account (membership_id INT NOT NULL PRIMARY KEY, cents BIGINT NOT NULL, goods JSON NOT NULL) ENGINE=InnoDB',
                'CREATE TABLE market_offer (id INT NOT NULL PRIMARY KEY, remaining INT NOT NULL) ENGINE=InnoDB',
                'CREATE TABLE market_player_sale (id INT NOT NULL PRIMARY KEY, quantity INT NOT NULL) ENGINE=InnoDB',
                'CREATE TABLE market_merchant_delivery (id INT NOT NULL PRIMARY KEY, universe_id INT NOT NULL, occurrence VARCHAR(10) NOT NULL, quantities JSON NOT NULL, UNIQUE INDEX market_merchant_occurrence (universe_id, occurrence), FOREIGN KEY (universe_id) REFERENCES universe(id) ON DELETE CASCADE) ENGINE=InnoDB',
                'INSERT INTO universe VALUES (1), (2)',
                'INSERT INTO galaxy VALUES (10,1), (11,1), (20,2), (21,2)',
                <<<'SQL'
                INSERT INTO resource_market VALUES
                    (1,1,'{"metal":60}','{"metal":100}','{"metal":17}','2026-12-04'),
                    (2,0,'{}','{"metal":90}','{}','2026-12-04')
                SQL,
                "INSERT INTO market_trade VALUES (1,1,'outbound',20,35,'2026-12-05 13:15:00')",
                "INSERT INTO market_account VALUES (1,750,'{\"nano\":25}')",
                'INSERT INTO market_offer VALUES (1,8)',
                'INSERT INTO market_player_sale VALUES (1,3)',
                "INSERT INTO market_merchant_delivery VALUES (1,1,'2026-12-04','{\"metal\":10}')",
            ];
            foreach ($setup as $statement) {
                $connection->executeStatement($sql($statement));
            }

            $migration = new Version20261205160000($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($sql($query->getStatement()), $query->getParameters(), $query->getTypes());
            }

            $markets = $connection->fetchAllAssociative($sql(
                'SELECT universe_id,station,stock,pressure FROM resource_market ORDER BY universe_id,station',
            ));
            self::assertSame([[1, 0], [1, 11], [2, 0], [2, 21]], array_map(
                static fn (array $row): array => [(int) $row['universe_id'], (int) $row['station']],
                $markets,
            ));
            self::assertJsonStringEqualsJsonString('{"metal":60}', $markets[0]['stock']);
            self::assertJsonStringEqualsJsonString('{"metal":17}', $markets[0]['pressure']);
            self::assertJsonStringEqualsJsonString('{"metal":100}', $markets[1]['stock']);
            self::assertJsonStringEqualsJsonString('{}', $markets[1]['pressure']);
            self::assertJsonStringEqualsJsonString('{}', $markets[3]['stock']);

            $trade = $connection->fetchAssociative($sql('SELECT * FROM market_trade WHERE id=1'));
            self::assertSame('outbound', $trade['status']);
            self::assertSame([20, 35, 0, 1800], array_map(
                'intval',
                [$trade['pay_quantity'], $trade['receive_quantity'], $trade['station'], $trade['leg_seconds']],
            ));
            self::assertSame('2026-12-05 13:15:00', $trade['due_at']);

            $account = $connection->fetchAssociative($sql('SELECT * FROM market_account WHERE membership_id=1'));
            self::assertSame(750, (int) $account['cents']);
            self::assertJsonStringEqualsJsonString('{"nano":25}', $account['goods']);
            self::assertNull($account['station_goods']);
            foreach (['market_offer' => 'remaining', 'market_player_sale' => 'quantity', 'market_merchant_delivery' => 'occurrence'] as $table => $column) {
                $row = $connection->fetchAssociative($sql('SELECT station,'.$column.' FROM '.$table.' WHERE id=1'));
                self::assertSame(0, (int) $row['station']);
                self::assertSame(['remaining' => '8', 'quantity' => '3', 'occurrence' => '2026-12-04'][$column], (string) $row[$column]);
            }
        } finally {
            foreach ($tables as $table) {
                $connection->executeStatement($sql('DROP TABLE IF EXISTS '.$table));
            }
        }
    }
}
