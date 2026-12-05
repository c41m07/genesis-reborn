<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{AdminAuditLog, Galaxy, Planet, Player, PlayerUniverse, SolarSystem, Universe};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Fleet\IntergalacticDeparturePolicy;
use App\Service\Universe\{UniverseCreationService, UniverseExpansionService, UniverseMapGenerator, UniverseStartingGalaxies};
use App\Tests\Support\WaitsForDatabaseLock;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\Process;
use Psr\Clock\ClockInterface;

final class AdminGalaxyExpansionTest extends WebTestCase
{
    use WaitsForDatabaseLock;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Universe $universe;
    private Universe $other;
    private Player $admin;
    private Player $player;
    private array $previousFlag;

    protected function setUp(): void
    {
        $this->previousFlag = [getenv('INTERGALACTIC_DEPARTURES_ENABLED'), $_SERVER['INTERGALACTIC_DEPARTURES_ENABLED'] ?? null, $_ENV['INTERGALACTIC_DEPARTURES_ENABLED'] ?? null];
        $this->setDepartures(false);
        $this->client = self::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }

        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);

        $creation = self::getContainer()->get(UniverseCreationService::class);
        $this->universe = $creation->create('Univers en cours', 'carte-recette', 'normal', 1, 2);
        $this->other = $creation->create('Autre univers', 'autre-carte', 'normal', 1, 1);
        $this->admin = $this->createPlayer('AdminRecette', ['ROLE_ADMIN']);
        $this->player = $this->createPlayer('JoueurRecette', ['ROLE_USER']);

        $owner = new PlayerUniverse();
        $owner->player = $this->player;
        $owner->universe = $this->universe;
        $owner->joinedAt = new \DateTimeImmutable('2026-01-01');
        $this->em->persist($owner);
        $this->em->flush();
        $galaxy = $this->em->getRepository(Galaxy::class)->findOneBy(['universe' => $this->universe]);
        $galaxy->name = 'Alpha';
        $system = $this->em->getRepository(SolarSystem::class)->findOneBy(['galaxy' => $galaxy, 'coordX' => 0, 'coordY' => 0]);
        $planet = $this->em->getRepository(Planet::class)->findOneBy(['solarSystem' => $system, 'position' => 1]);
        $planet->name = 'Colonie existante';
        $planet->owner = $owner;
        $planet->npcPlanet = false;
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        [$shell, $server, $env] = $this->previousFlag;
        $shell === false ? putenv('INTERGALACTIC_DEPARTURES_ENABLED') : putenv('INTERGALACTIC_DEPARTURES_ENABLED='.$shell);
        if ($server === null) {
            unset($_SERVER['INTERGALACTIC_DEPARTURES_ENABLED']);
        } else {
            $_SERVER['INTERGALACTIC_DEPARTURES_ENABLED'] = $server;
        }
        if ($env === null) {
            unset($_ENV['INTERGALACTIC_DEPARTURES_ENABLED']);
        } else {
            $_ENV['INTERGALACTIC_DEPARTURES_ENABLED'] = $env;
        }
        parent::tearDown();
    }

    public function testTheAdminCanPreviewButCannotOpenAGalaxy(): void
    {
        $this->universe->gameSettings['features'][Universe::NAVIGATION] = false;
        $this->em->flush();
        $id = $this->universe->id;
        $manage = '/admin/universes/'.$id.'/gerer';
        $preview = '/admin/universes/'.$id.'/galaxie/apercu';
        $original = $this->readMap();
        $this->client->request('GET', $manage);
        self::assertResponseRedirects('http://genesis-reborn.localhost/connexion');
        $this->client->loginUser($this->player);
        $this->client->request('POST', $preview, ['galaxy_systems' => '12']);
        self::assertResponseRedirects('/acces-refuse');

        $this->client->loginUser($this->admin);
        $page = $this->client->request('GET', $manage);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#extension-galactique h2', 'Ajouter une galaxie');
        self::assertSelectorTextContains('#galaxy-expansion-status', 'L’ouverture est indisponible');
        self::assertSelectorNotExists('#galaxy-expansion-preview');

        $this->client->submit($page->selectButton('Aperçu de la galaxie')->form(['galaxy_systems' => '12']));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#galaxy-expansion-preview h3', 'Galaxie B');
        self::assertSelectorTextContains('#galaxy-expansion-preview', '12 systèmes et 108 emplacements planétaires');
        self::assertSelectorTextContains('#galaxy-expansion-preview', 'Aucune modification enregistrée');
        self::assertSelectorTextContains('#galaxy-expansion-preview', '2000 UA dans chaque sens');
        self::assertSelectorNotExists('form[aria-labelledby="galaxy-confirm-title"]');

        $validToken = $page->filter('#extension-galactique input[name="_token"]')->attr('value');
        $this->client->request('POST', $preview, ['galaxy_systems' => '100', '_token' => $validToken]);
        self::assertSelectorTextContains('#galaxy-expansion-preview', '100 systèmes et 900 emplacements planétaires');
        foreach (['0', '101', '1e100', str_repeat('9', 150), ['12']] as $invalid) {
            $this->client->request('POST', $preview, ['galaxy_systems' => $invalid, '_token' => $validToken]);
            self::assertSelectorTextContains('#galaxy-expansion-error', 'Choisis entre 1 et 100 systèmes.');
            self::assertSelectorNotExists('#galaxy-expansion-preview');
        }

        $this->client->request('POST', $preview, ['galaxy_systems' => '1']);
        self::assertResponseRedirects('/acces-refuse');
        $this->client->request('POST', '/admin/universes/'.$this->other->id.'/galaxie/apercu', ['galaxy_systems' => '1', '_token' => $validToken]);
        self::assertResponseRedirects('/acces-refuse');
        $this->client->request('POST', '/admin/universes/'.$id.'/galaxie/ouvrir', ['galaxy_systems' => '1', '_token' => $validToken]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($original, $this->readMap());
    }

    public function testTheAdminOpensThroughTheConfirmedFormAndReplayCannotAddAnotherGalaxy(): void
    {
        $this->setDepartures(true);
        $id = $this->universe->id;
        $before = $this->readMap();
        $this->client->loginUser($this->admin);
        $page = $this->client->request('GET', '/admin/universes/'.$id.'/gerer');
        $page = $this->client->submit($page->selectButton('Aperçu de la galaxie')->form(['galaxy_systems' => '12']));
        $form = $page->selectButton('Ouvrir Galaxie B')->form();
        $fields = $form->getPhpValues();
        $opening = '/admin/universes/'.$id.'/galaxie/ouvrir';

        $this->client->request('POST', $opening, $fields);
        self::assertResponseRedirects('/admin/universes/'.$id.'/gerer#extension-galactique', 303);
        self::assertSame($before, $this->readMap());

        $this->client->request('POST', $opening, array_replace($fields, ['confirmed' => '1', '_token' => 'faux']));
        self::assertResponseRedirects('/acces-refuse');
        $this->client->request('POST', $opening, array_replace($fields, ['confirmed' => '1', 'preview_token' => 'faux']));
        self::assertResponseRedirects('/admin/universes/'.$id.'/gerer#extension-galactique', 303);
        self::assertSame($before, $this->readMap());

        $this->client->submit($form, ['confirmed' => '1']);
        self::assertResponseRedirects('/admin/universes/'.$id.'/gerer#extension-galactique', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Galaxie B ouverte');

        $after = $this->readMap();
        foreach ($before as $table => $rows) {
            if ($table !== 'universe') {
                self::assertSame($rows, array_slice($after[$table], 0, count($rows)), $table);
            }
        }
        self::assertSame($before['universe'][1], $after['universe'][1]);
        self::assertCount(count($before['galaxy']) + 1, $after['galaxy']);
        self::assertCount(count($before['solar_system']) + 12, $after['solar_system']);
        self::assertCount(count($before['planet']) + 108, $after['planet']);

        $world = $this->em->find(Universe::class, $id);
        $added = $this->em->getRepository(Galaxy::class)->findOneBy(['name' => 'Galaxie B', 'universe' => $world]);
        $systems = $this->em->getRepository(SolarSystem::class)->findBy(['galaxy' => $added], ['id' => 'ASC']);
        self::assertSame(range(1, 12), array_map(static fn (SolarSystem $system): int => $system->number(), $systems));
        foreach ($systems as $system) {
            $planets = $this->em->getRepository(Planet::class)->findBy(['solarSystem' => $system], ['position' => 'ASC']);
            self::assertSame(range(1, 9), array_map(static fn (Planet $planet): int => $planet->position, $planets));
            self::assertSame(array_fill(0, 9, null), array_map(static fn (Planet $planet): ?PlayerUniverse => $planet->owner, $planets));
        }

        $settings = $world->gameSettings;
        $alpha = $this->em->getRepository(Galaxy::class)->findOneBy(['name' => 'Alpha', 'universe' => $world]);
        self::assertSame([$alpha->id, $added->id], $settings[Universe::STARTING_GALAXY_ORDER]);
        $route = $settings[IntergalacticDeparturePolicy::SETTING][0];
        self::assertSame([1, 1, 2_000, true], [$route['id'], $route['revision'], $route['distance'], $route['open']]);
        self::assertSame(1, $this->em->find(SolarSystem::class, $route['first_system_id'])->number());
        self::assertSame(5, $this->em->find(SolarSystem::class, $route['second_system_id'])->number());
        self::assertSame($added->id, $this->em->find(SolarSystem::class, $route['second_system_id'])->galaxy->id);
        self::assertSame($alpha->id, $this->em->find(SolarSystem::class, $route['first_system_id'])->galaxy->id);
        unset($settings[IntergalacticDeparturePolicy::SETTING], $settings[Universe::STARTING_GALAXY_ORDER]);
        self::assertSame(json_decode($before['universe'][0]['game_settings'], true), $settings);

        $this->client->request('POST', $opening, array_replace($fields, ['confirmed' => '1']));
        self::assertResponseRedirects('/admin/universes/'.$id.'/gerer#extension-galactique', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.error', 'nouvel aperçu');
        self::assertSame($after, $this->readMap());
        $entries = $this->em->getRepository(AdminAuditLog::class)->findBy(['action' => 'universe_galaxy_opened', 'targetId' => $id]);
        self::assertCount(1, $entries);
        self::assertSame($this->admin->id, $entries[0]->actor->id);
        self::assertSame($route, $entries[0]->details['corridor']);
    }

    public function testApprovalLimitsAndExistingRouteChangesAreCheckedUnderLock(): void
    {
        $this->setDepartures(true);
        $service = self::getContainer()->get(UniverseExpansionService::class);
        $first = $service->preview($this->universe, 1);
        $second = $service->appendGalaxy($first, $this->admin);

        try {
            $service->appendGalaxy($first, $this->admin);
            self::fail('Un rejeu de l’aperçu B ne peut pas créer la galaxie C.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('La carte a changé', $error->getMessage());
        }

        try {
            $service->preview($this->universe, 1);
            self::fail('Choix exigé lorsqu’il y a déjà plusieurs galaxies.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Choisis une galaxie de raccordement', $error->getMessage());
        }
        $plan = $service->preview($this->universe, 1, $first->originGalaxyId);
        $this->universe->gameSettings[IntergalacticDeparturePolicy::SETTING][0]['revision']++;
        $this->em->flush();
        try {
            $service->appendGalaxy($plan, $this->admin);
            self::fail('Un aperçu antérieur à la modification du registre ne peut ouvrir une galaxie.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('La carte a changé', $error->getMessage());
        }

        $this->universe->gameSettings[IntergalacticDeparturePolicy::SETTING][0]['open'] = false;
        $this->em->flush();
        try {
            $service->preview($this->universe, 1, $second->id);
            self::fail('Un raccordement à une galaxie isolée doit être refusé.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('n’est pas joignable', $error->getMessage());
        }
        $this->universe->gameSettings[IntergalacticDeparturePolicy::SETTING][0]['open'] = true;
        $this->universe->gameSettings[IntergalacticDeparturePolicy::SETTING][0]['revision']++;
        $this->em->flush();
        $third = $service->appendGalaxy($service->preview($this->universe, 1, $second->id), $this->admin);
        self::assertSame('Galaxie C', $third->name);
        $nextRoute = $this->universe->gameSettings[IntergalacticDeparturePolicy::SETTING][1];
        self::assertSame($second->id, $this->em->find(SolarSystem::class, $nextRoute['first_system_id'])->galaxy->id);
        foreach (['Galaxie D', 'Galaxie E'] as $name) {
            self::assertSame($name, $service->appendGalaxy($service->preview($this->universe, 1, $first->originGalaxyId), $this->admin)->name);
        }
        $this->expectExceptionMessage('cinq galaxies autorisées');
        $service->preview($this->universe, 1, $first->originGalaxyId);
    }

    public function testProductionRequiresTheSavedUniverseChoiceAndRechecksBeforeOpening(): void
    {
        $container = self::getContainer();
        $repo = $container->get(GameRepository::class);
        $departures = new IntergalacticDeparturePolicy($repo, true);
        $service = new UniverseExpansionService(
            $container->get(GameManager::class), $repo, $container->get(UniverseMapGenerator::class),
            $container->get(ClockInterface::class), $departures, new UniverseStartingGalaxies($repo, $departures), 'prod',
        );
        self::assertTrue($service->canOpen($this->universe));
        $legacy = clone $this->universe;
        unset($legacy->gameSettings['features'][Universe::NAVIGATION]);
        self::assertFalse($service->canOpen($legacy));
        $plan = $service->preview($this->universe, 1);
        $this->universe->gameSettings['features'][Universe::NAVIGATION] = false;
        $this->em->flush();
        $before = $this->readMap();
        try {
            $service->appendGalaxy($plan, $this->admin);
            self::fail('Le retrait de l’autorisation invalide la confirmation.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('indisponible', $error->getMessage());
        }
        self::assertSame($before, $this->readMap());
        $this->universe->gameSettings['features'][Universe::NAVIGATION] = true;
        $this->em->flush();
        self::assertSame('Galaxie B', $service->appendGalaxy($service->preview($this->universe, 1), $this->admin)->name);
    }

    public function testTwoConcurrentConfirmationsCannotOpenTwoGalaxies(): void
    {
        $this->setDepartures(true);
        $db = $this->em->getConnection();
        $service = self::getContainer()->get(UniverseExpansionService::class);
        $plan = $service->preview($this->universe, 2);
        $workers = [];
        for ($i = 0; $i < 2; ++$i) {
            $workers[] = new Process([
                PHP_BINARY, dirname(__DIR__).'/Support/concurrent_galaxy_expansion.php',
                (string) $this->admin->id, json_encode(get_object_vars($plan), JSON_THROW_ON_ERROR),
            ], env: ['INTERGALACTIC_DEPARTURES_ENABLED' => '1'], timeout: 25);
        }

        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM universe WHERE id = ? FOR UPDATE', [$plan->universeId]);
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->waitForLock($worker, 'universe');
            }
            $db->commit();

            $outcomes = [];
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $outcomes[] = trim(explode("\n", trim($worker->getOutput()))[1]);
            }
            self::assertEqualsCanonicalizing(['aperçu périmé', 'galaxie créée'], $outcomes);
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM galaxy WHERE universe_id = ?', [$plan->universeId]));
            self::assertSame(1, (int) $db->fetchOne("SELECT COUNT(*) FROM admin_audit_log WHERE action = 'universe_galaxy_opened' AND target_id = ?", [$plan->universeId]));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }

    private function setDepartures(bool $enabled): void
    {
        $value = $enabled ? '1' : '0';
        $_SERVER['INTERGALACTIC_DEPARTURES_ENABLED'] = $_ENV['INTERGALACTIC_DEPARTURES_ENABLED'] = $value;
        putenv('INTERGALACTIC_DEPARTURES_ENABLED='.$value);
    }

    /** @param list<string> $roles */
    private function createPlayer(string $name, array $roles): Player
    {
        $player = new Player();
        $player->username = $name;
        $player->email = strtolower($name).'@example.test';
        $player->password = bin2hex(random_bytes(32));
        $player->roles = $roles;
        $player->emailVerifiedAt = new \DateTimeImmutable();
        $this->em->persist($player);

        return $player;
    }

    private function readMap(): array
    {
        $map = [];
        foreach (['universe', 'galaxy', 'solar_system', 'planet', 'player_universe'] as $table) {
            $map[$table] = $this->em->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $map;
    }
}
