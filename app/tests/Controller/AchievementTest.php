<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Universe;
use App\Manager\GameManager;
use App\Service\Player\{AchievementCatalog, Achievements, ProfileCosmetics, RegistrationService};
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AchievementTest extends WebTestCase
{
    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $client->disableReboot();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $params = $em->getConnection()->getParams();
        self::assertSame('database-test', $params['host']);
        self::assertSame('genesis_v2_test', $params['dbname']);
        $schema = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $container->get(UniverseImporter::class)->import();
        $data = new RegistrationData();
        $data->email = 'achievement@example.test';
        $data->username = 'Achievement';
        $data->plainPassword = 'Synthetic-example-2026!';
        $player = $container->get(RegistrationService::class)->register($data);
        return [$client, $em, $player];
    }

    public function testMigrationRestoresOnlyAttestedProgress(): void
    {
        [, $em, $player] = $this->fixture();
        $universe = $em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        self::getContainer()->get(UniverseService::class)->select($player, $universe->id);
        $universe->name = 'AlphaTest';
        $em->flush();
        $db = $em->getConnection();
        $db->insert('player_technology', ['player_universe_id' => $player->currentPlayerUniverse->id, 'slug' => 'achievement_fixture', 'tier' => 'basic', 'level' => 21]);
        // Reconstituer le schéma de la version précédente uniquement dans cette base de test.
        $db->executeStatement('DROP TABLE achievement_progress');
        $db->executeStatement('ALTER TABLE profile_cosmetic DROP achievement_unread');
        require_once dirname(__DIR__, 2).'/migrations/Version20261129235500.php';
        $migration = new \DoctrineMigrations\Version20261129235500($db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $view = self::getContainer()->get(Achievements::class)->page($player->currentPlayerUniverse);
        self::assertArrayHasKey('achievement_alpha', $view['awards']);
        self::assertArrayHasKey('achievement_research_20', $view['awards']);
        self::assertArrayNotHasKey('achievement_exploration_1', $view['awards']);
        self::assertSame(21, array_column($view['tracks'], 'amount', 'name')['Recherche']);
    }

    public function testUnlockReadEquipAndChangeUniverse(): void
    {
        [$client, $em, $player] = $this->fixture();
        $container = self::getContainer();
        $universe = $em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        $select = $container->get(UniverseService::class);
        $service = $container->get(Achievements::class);
        $cosmetics = $container->get(ProfileCosmetics::class);
        $universe->name = 'alphatest';
        $em->flush();
        $select->select($player, $universe->id);
        self::assertSame(0, $service->unread($player));
        $universe->name = 'AlphaTest';
        $em->flush();
        $select->select($player, $universe->id);
        $select->select($player, $universe->id);
        self::assertSame(1, $service->unread($player));
        self::assertCount(33, AchievementCatalog::titles());
        $member = $player->currentPlayerUniverse;
        $container->get(GameManager::class)->transaction(function () use ($service, $member): void {
            for ($day = 1; $day <= 7; ++$day) {
                $service->record($member, 'hall', distinct: "2026-11-".$day);
                $service->record($member, 'hall', distinct: "2026-11-".$day);
            }
            $service->record($member, 'freight', 100000.5);
        });
        self::assertSame(5, $service->unread($player));
        $client->loginUser($player);
        $client->request('GET', '/messages/non-lus');
        self::assertSame(5, json_decode($client->getResponse()->getContent(), true)['achievementUnread']);
        $page = $client->request('GET', '/hauts-faits');
        self::assertResponseIsSuccessful();
        self::assertCount(5, $page->filter('#achievement-news + ul li'));
        self::assertStringContainsString('Quartier-maître', $page->filter('main')->text());
        self::assertSame(0, $service->unread($player));
        $player = $em->find(\App\Entity\Player::class, $player->id);
        $cosmetics->equip($player, [AchievementCatalog::ALPHA, 'achievement_hall_7']);
        self::assertContains('Quartier-maître', $cosmetics->display($player)['titles']);
        $other = $em->getRepository(Universe::class)->findOneBy(['slug' => 'turbo-1']);
        $select->select($player, $other->id);
        $view = $service->page($player->currentPlayerUniverse);
        self::assertSame(0, array_sum(array_column($view['tracks'], 'amount')));
        self::assertCount(5, $view['awards']);
        self::assertSame([], $view['newAwards']);
        $this->expectException(\DomainException::class);
        $cosmetics->grantLocked($player, [AchievementCatalog::ALPHA], new \DateTimeImmutable());
    }
}
