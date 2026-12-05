<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{Galaxy, Planet, Player, SolarSystem, Universe};
use App\Service\Fleet\IntergalacticDeparturePolicy;
use App\Repository\GameRepository;
use App\Service\Universe\UniverseCreationService;
use App\Tests\Support\WaitsForDatabaseLock;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\Process;

final class UniverseStartingGalaxyTest extends WebTestCase
{
    use WaitsForDatabaseLock;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Universe $universe;
    private Galaxy $first;
    private Galaxy $second;
    private Galaxy $outside;
    private array $previousFlag;

    protected function setUp(): void
    {
        $this->previousFlag = [getenv('INTERGALACTIC_DEPARTURES_ENABLED'), $_SERVER['INTERGALACTIC_DEPARTURES_ENABLED'] ?? null, $_ENV['INTERGALACTIC_DEPARTURES_ENABLED'] ?? null];
        $this->setDepartures(true);
        $this->client = self::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $this->client->disableReboot();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }

        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->universe = $container->get(UniverseCreationService::class)->create('Expansion de recette', 'expansion-recette', 'normal', 3, 1);
        $this->em->flush();
        [$this->first, $this->second, $this->outside] = $this->em->getRepository(Galaxy::class)->findBy(['universe' => $this->universe], ['id' => 'ASC']);
        $this->first->name = 'Alpha';
        $this->configureWorlds(1, 9, 9);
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

    /** @return iterable<string, array{bool, bool}> */
    public static function closedDepartureCases(): iterable
    {
        yield 'drapeau moteur coupé malgré un corridor ouvert' => [false, true];
        yield 'corridor fermé malgré un drapeau moteur ouvert' => [true, false];
    }

    #[DataProvider('closedDepartureCases')]
    public function testAClosedExpansionNeverGetsNewArrivals(bool $enabled, bool $open): void
    {
        $this->universe->gameSettings['features'][Universe::NAVIGATION] = $enabled;
        $this->em->flush();
        // Un empire préexistant en B reste utilisable même après fermeture.
        $this->configureWorlds(0, 9, 0);
        $existing = $this->player('EmpireDejaPresent');
        $this->join($existing);
        $home = $this->position($existing);
        self::assertSame($this->second->id, $home['galaxy_id']);

        $this->markExtension($open, true);
        $this->join($existing);
        self::assertSame($home, $this->position($existing));
        $this->configureWorlds(1, 9, 9);
        $firstArrival = $this->player('PlaceAlphaRestante');
        $this->join($firstArrival);
        self::assertSame($this->first->id, $this->position($firstArrival)['galaxy_id']);

        $late = $this->player('ArriveeGalaxieFermee');
        $this->join($late, '/univers');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Cet univers ne dispose plus de planète libre.');
        self::assertNull($this->position($late));
        self::assertSame($home, $this->position($existing));
    }

    public function testTheJoinFormDrawsFromEitherReachableGalaxyAndKeepsExistingColonies(): void
    {
        $this->configureWorlds(0, 0, 9);
        $previous = $this->player('AncienMembre');
        $this->join($previous);
        $oldPosition = $this->position($previous);
        self::assertSame($this->outside->id, $oldPosition['galaxy_id']);

        $this->markExtension();
        $existingHome = $this->position($previous);
        $this->join($previous);
        self::assertSame($existingHome, $this->position($previous));

        $this->configureWorlds(1, 9, 9);
        // Les deux galaxies ont encore de la place au moment de chacun de ces deux tirages.
        foreach ([0 => $this->second, 1 => $this->first] as $seed => $expectedGalaxy) {
            $arrival = $this->player('Arrivant'.$seed);
            $form = $this->joinForm($arrival);
            mt_srand($seed);
            try {
                $this->client->submit($form);
            } finally {
                mt_srand();
            }
            self::assertResponseRedirects('/');
            self::assertSame($expectedGalaxy->id, $this->position($arrival)['galaxy_id']);
        }

        // La seule place d’Alpha vient d’être attribuée.
        $next = $this->player('ArriveeGalaxieDisponible');
        $this->join($next);
        self::assertSame($this->second->id, $this->position($next)['galaxy_id']);

        $this->configureWorlds(0, 0, 9);
        $late = $this->player('ArriveeSansPlace');
        $this->join($late, '/univers');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Cet univers ne dispose plus de planète libre.');
        self::assertNull($this->position($late));
        self::assertSame($oldPosition, $this->position($previous));
    }

    public function testAnUnmarkedUniverseKeepsTheOriginalCrossGalaxyDraw(): void
    {
        $arrival = $this->player('TirageHistorique');
        $page = $this->joinForm($arrival);
        $original = $this->freeNonNpcPlanets();
        self::assertCount(19, $original);
        // Figer la graine pour obtenir un tirage historique hors d’Alpha bien qu’Alpha dispose d’une place.
        $seed = 0;
        do {
            $shuffled = $original;
            mt_srand(++$seed);
            shuffle($shuffled);
        } while ($shuffled[0]->solarSystem->galaxy->id === $this->first->id && $seed < 50);
        $expected = $shuffled[0];
        self::assertNotSame($this->first->id, $expected->solarSystem->galaxy->id);

        mt_srand($seed);
        try {
            $this->client->submit($page);
        } finally {
            mt_srand();
        }
        self::assertResponseRedirects('/');
        self::assertSame($expected->id, $this->position($arrival)['id']);
        self::assertNotNull($this->freeNonNpcPlanets()[0]);
        self::assertSame($this->first->id, $this->freeNonNpcPlanets()[0]->solarSystem->galaxy->id);
    }

    public function testTwoConcurrentArrivalsTakeTheLastFreePlanetOfEachReachableGalaxy(): void
    {
        $this->configureWorlds(1, 1, 9);
        $this->markExtension();
        $one = $this->player('ArriveeConcurrenceUn');
        $two = $this->player('ArriveeConcurrenceDeux');
        $workers = [];
        foreach ([$one, $two] as $player) {
            $workers[] = new Process([
                PHP_BINARY, dirname(__DIR__).'/Support/concurrent_universe_join.php',
                (string) $player->id, (string) $this->universe->id,
            ], env: ['INTERGALACTIC_DEPARTURES_ENABLED' => '1'], timeout: 25);
        }

        $db = $this->em->getConnection();
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM universe WHERE id = ? FOR UPDATE', [$this->universe->id]);
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->waitForLock($worker, 'universe');
            }
            $db->commit();
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            }
            $onePosition = $this->position($one);
            $twoPosition = $this->position($two);
            self::assertNotNull($onePosition);
            self::assertNotNull($twoPosition);
            self::assertNotSame($onePosition['id'], $twoPosition['id']);
            self::assertEqualsCanonicalizing([$this->first->id, $this->second->id], [$onePosition['galaxy_id'], $twoPosition['galaxy_id']]);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }

    /** @return list<Planet> */
    private function freeNonNpcPlanets(): array
    {
        $planets = self::getContainer()->get(GameRepository::class)->planets($this->universe, null, true);
        return array_values(array_filter($planets, static fn (Planet $planet): bool => !$planet->npcPlanet));
    }

    private function configureWorlds(int $first, int $second, int $outside): void
    {
        $counts = [$this->first->id => $first, $this->second->id => $second, $this->outside->id => $outside];
        foreach (self::getContainer()->get(GameRepository::class)->planets($this->universe, null, true) as $planet) {
            $planet->npcPlanet = $planet->position > $counts[$planet->solarSystem->galaxy->id];
        }
        $this->em->flush();
    }

    private function markExtension(bool $routeOpen = true, bool $includeThird = false): void
    {
        $this->universe = $this->em->find(Universe::class, $this->universe->id);
        $systems = $this->em->getRepository(SolarSystem::class);
        $first = $systems->findOneBy(['galaxy' => $this->first]);
        $second = $systems->findOneBy(['galaxy' => $this->second]);
        $outside = $systems->findOneBy(['galaxy' => $this->outside]);
        $order = [$this->first->id, $this->second->id];
        $routes = [[
            'id' => 1, 'revision' => 1, 'first_system_id' => $first->id, 'second_system_id' => $second->id,
            'distance' => 500, 'open' => $routeOpen,
        ]];
        if ($includeThird) {
            $order[] = $this->outside->id;
            $routes[] = [
                'id' => 2, 'revision' => 1, 'first_system_id' => $second->id, 'second_system_id' => $outside->id,
                'distance' => 500, 'open' => true,
            ];
        }
        $this->universe->gameSettings[Universe::STARTING_GALAXY_ORDER] = $order;
        $this->universe->gameSettings[IntergalacticDeparturePolicy::SETTING] = $routes;
        $this->em->flush();
    }

    private function setDepartures(bool $enabled): void
    {
        $value = $enabled ? '1' : '0';
        $_SERVER['INTERGALACTIC_DEPARTURES_ENABLED'] = $_ENV['INTERGALACTIC_DEPARTURES_ENABLED'] = $value;
        putenv('INTERGALACTIC_DEPARTURES_ENABLED='.$value);
    }

    private function player(string $name): Player
    {
        $player = new Player();
        $player->username = $name;
        $player->email = strtolower($name).'@example.test';
        $player->password = bin2hex(random_bytes(32));
        $player->emailVerifiedAt = new \DateTimeImmutable();
        $this->em->persist($player);
        $this->em->flush();

        return $player;
    }

    private function joinForm(Player $player): \Symfony\Component\DomCrawler\Form
    {
        $this->client->loginUser($player);
        $page = $this->client->request('GET', '/univers');
        self::assertResponseIsSuccessful();
        return $page->filter('form[action="/univers/'.$this->universe->id.'/rejoindre"]')->form();
    }

    private function join(Player $player, string $redirect = '/'): void
    {
        $this->client->submit($this->joinForm($player));
        self::assertResponseRedirects($redirect);
    }

    /** @return array{id: int, galaxy_id: int}|null */
    private function position(Player $player): ?array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT p.id, s.galaxy_id FROM planet p JOIN solar_system s ON s.id = p.solar_system_id JOIN player_universe m ON m.id = p.owner_id WHERE m.player_id = ? AND m.universe_id = ?',
            [$player->id, $this->universe->id],
        );

        return $row === false ? null : array_map('intval', $row);
    }
}
