<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{Guild, Planet, Player, PlayerUniverse, Universe};
use App\Repository\GameRepository;
use App\Service\Admin\UniverseMetricsService;
use App\Service\Colony\ResourceService;
use App\Service\Player\{DiplomacyService, RegistrationService};
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Tests\Support\{GuildHallFixture, PageQueries, PopulatedUniverse};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class PageSqlBudgetTest extends WebTestCase
{
    private const PUBLIC_PAGES = [
        '/', '/connexion', '/inscription', '/mot-de-passe/oublie', '/mentions-legales', '/cgu',
        '/confidentialite', '/cookies', '/health', '/robots.txt', '/sitemap.xml',
    ];

    private const PLAYER_PAGES = [
        '/planetes', '/planetes/flotte', '/technologies', '/carte', '/carte-v2', '/rapports', '/simulateur',
        '/recompense-quotidienne', '/recompense-quotidienne/panneau?colony={id}', '/guildes',
        '/guildes/membres', '/guildes/grades', '/guildes/gestion', '/diplomatie/commandants', '/diplomatie',
        '/flottes/modernisations', '/feedback', '/premiers-pas', '/premiers-pas/panneau?colony={id}',
        '/flottes/compositions/creer', '/flottes/compositions', '/flottes', '/flottes/preparer',
        '/flottes/orbites', '/flottes/quai', '/flottes/destinations', '/flottes/surveillance', '/evenements',
        '/evenements/defis', '/guildes/hall', '/guildes/projets', '/guildes/projets/disponibles',
        '/guildes/projets/historique', '/guildes/candidatures', '/classement', '/api/classement', '/bourse',
        '/messages/recherche', '/bourse/joueurs', '/profil/preferences', '/profil', '/profil/supprimer',
        '/rapports/non-lus', '/messages/non-lus', '/messages', '/univers', '/profil/vacances', '/wiki',
        '/wiki/recherche', '/hauts-faits', '/boosts', '/inventaire/boites', '/inventaire/recompenses',
        '/patchnotes', '/planetes/{id}', '/planetes/{id}/ressources', '/planetes/{id}?section=buildings',
        '/planetes/{id}?section=technologies', '/planetes/{id}?section=ships',
        '/planetes/{id}?section=defenses',
    ];

    private const ADMIN_PAGES = [
        '/admin/events/avent', '/admin/sauvegardes', '/admin/surveillance', '/admin/dossiers',
        '/admin/dossiers/nouveau', '/admin/defis', '/admin/transmissions', '/admin', '/admin/joueurs',
        '/admin/univers', '/admin/moderation', '/admin/securite', '/admin/exploitation', '/admin/journal',
        '/admin/universes/nouveau', '/admin/contenus', '/admin/events/assistant', '/admin/events',
        '/admin/events/nouveau', '/admin/guildes', '/admin/projets-guilde', '/admin/projets-guilde/nouveau',
        '/admin/flottes', '/admin/events/northpol', '/admin/notifications', '/admin/permissions',
        '/admin/rotations', '/admin/rotations/nouveau', '/admin/feedbacks', '/admin/patchnotes',
        '/admin/patchnotes/nouvelle', '/admin/universes/{id}/gerer', '/admin/universes/{id}/catalogue',
        '/admin/universes/{id}/observatoire', '/admin/universes/{id}/mesures',
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private PageQueries $queries;
    private MockClock $clock;
    private array $singleColony = [];

    public function testPageBudgets(): void
    {
        $this->exercisePages(false);
    }

    public function testHundredPlayersWithTwentyColoniesEach(): void
    {
        $this->exercisePages(true);
    }

    private function exercisePages(bool $populated): void
    {
        $this->client = static::createClient(['debug' => true], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $this->client->disableReboot();
        $container = static::getContainer();
        $this->clock = new MockClock('2026-12-20T10:00:00Z');
        $container->set('clock', $this->clock);
        $this->queries = new PageQueries();
        $container->set('doctrine.debug_data_holder', $this->queries);
        // Le parcours du Hall exige un financement disponible, y compris sur un runner sans pilote actif.
        GuildHallFixture::enable($container);
        $this->em = $container->get(EntityManagerInterface::class);
        $db = $this->em->getConnection();
        self::assertSame('database-test', $db->getParams()['host']);
        self::assertSame('genesis_v2_test', $db->getParams()['dbname']);
        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $container->get(UniverseImporter::class)->import();

        foreach (self::PUBLIC_PAGES as $path) {
            $this->measure($path, 0);
        }

        $data = new RegistrationData();
        $data->username = 'SqlBudget';
        $data->email = 'sql-budget@example.test';
        $data->plainPassword = 'Synthetic-password-2026';
        $player = $container->get(RegistrationService::class)->register($data);
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        mt_srand(20261220);
        try {
            $container->get(UniverseService::class)->select($player, $universe->id);
        } finally {
            mt_srand();
        }
        $player->emailVerifiedAt = $player->currentPlayerUniverse->joinedAt;
        $this->em->flush();
        $member = $player->currentPlayerUniverse;
        $home = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $member]);
        $container->get(DiplomacyService::class)->create($member, 'Guilde de mesure', 'SQL');
        $this->client->loginUser($player);
        if ($populated) {
            $this->queries->reset();
            PopulatedUniverse::populate($this->em, $home);
            $counts = $db->fetchFirstColumn('SELECT COUNT(p.id) FROM player_universe m LEFT JOIN planet p ON p.owner_id=m.id
                WHERE m.universe_id=? AND m.player_id IS NOT NULL GROUP BY m.player_id', [$universe->id]);
            self::assertSame(array_fill(0, 100, 20), array_map('intval', $counts));
            $this->queries->reset();
            $other = $db->fetchOne('SELECT p.id FROM planet p JOIN player_universe m ON m.id=p.owner_id
                WHERE m.universe_id=? AND m.id<>? ORDER BY p.id LIMIT 1', [$universe->id, $member->id]);
            $this->client->request('GET', '/planetes/'.$other);
            self::assertResponseStatusCodeSame(404);
            $this->client->request('GET', '/admin/universes/'.$universe->id.'/mesures');
            self::assertResponseRedirects('/acces-refuse');
        }
        foreach ($populated ? [20] : [1, 12] as $size) {
            if ($size === 12) {
                $free = $db->fetchFirstColumn('SELECT p.id FROM planet p JOIN solar_system s ON s.id=p.solar_system_id
                    JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id=? AND p.owner_id IS NULL AND p.npc_planet=0 ORDER BY p.id LIMIT 11', [$universe->id]);
                self::assertCount(11, $free);
                foreach ($free as $id) {
                    $db->update('planet', ['owner_id' => $member->id, 'acquired_at' => gmdate('Y-m-d H:i:s', $home->acquiredAt->getTimestamp() + 1)], ['id' => $id]);
                    $db->executeStatement('INSERT INTO planet_resource (planet_id, resource_type, current_stock, production_rate, last_updated_at)
                        SELECT ?, resource_type, current_stock, production_rate, last_updated_at FROM planet_resource WHERE planet_id=?', [$id, $home->id]);
                }
            }
            foreach (self::PLAYER_PAGES as $path) {
                $this->measure($path, $size, $home->id);
            }
        }
        if ($populated) {
            $this->client->request('GET', '/admin/joueurs/'.$player->id);
            self::assertResponseRedirects('/acces-refuse');
            $guild = $this->em->getRepository(Guild::class)->findOneBy(['universe' => $universe->id]);
            $guildId = $guild->id;
            $otherMember = $this->em->find(Planet::class, $other)->owner->id;
            $this->measure('/joueurs/{id}', 20, $otherMember);
            $this->measure('/classement/signaler/{id}', 20, $otherMember);
            $this->measure('/guildes/{id}', 20, $guildId);
            $this->measure('/guildes/{id}/personnaliser', 20, $guildId);
            $this->measure('/planetes/{id}/objectif-technologique?goal=ships:probe-basic', 20, $home->id);
            $this->measure('/planetes/{id}/construction-maximum?group=ships&slug=probe&tier=basic', 20, $home->id);
            foreach (['/premiers-pas/exercice-pirate', '/wiki/chapitres/missions', '/wiki/references/regles'] as $path) {
                $this->measure($path, 20);
            }
        }
        $admin = $this->em->find(Player::class, $player->id);
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $this->client->loginUser($admin);
        $this->measure('/admin/joueurs/{id}', $populated ? 20 : 12, $player->id);
        foreach (self::ADMIN_PAGES as $path) {
            $this->measure($path, $populated ? 20 : 12, $universe->id);
        }
        if ($populated) {
            $this->measure('/admin/joueurs/{id}/apparence', 20, $player->id);
            foreach ([
                '/admin/rubriques/players', '/admin/juridique/cgu', '/admin/univers/{id}/bourse',
                '/admin/univers/{id}/campagne', '/admin/universes/{id}/boites',
                '/admin/universes/{id}/catalogue/buildings', '/admin/universes/{id}/catalogue/buildings/mine_metal',
                '/admin/universes/{id}/catalogue/buildings/mine_metal/historique',
            ] as $path) {
                $this->measure($path, 20, $universe->id);
            }
            $this->assertIndividualProjections($universe->id, $member->id);
        }
    }

    private function assertIndividualProjections(int $universeId, int $memberId): void
    {
        $this->queries->trace = false;
        $this->em->clear();
        $universe = $this->em->find(Universe::class, $universeId);
        $repo = static::getContainer()->get(GameRepository::class);
        $resources = static::getContainer()->get(ResourceService::class);
        $page = $repo->observedColonies($universe, 0, UniverseMetricsService::PAGE_SIZE);
        self::assertCount(25, $page);
        $now = $this->clock->now();
        $grouped = $resources->observedSnapshots($universe, $page, $now);
        foreach ($page as $planet) {
            self::assertSame($resources->snapshot($planet, observedAt: $now), $grouped[$planet->id]);
        }
        $owner = $this->em->find(PlayerUniverse::class, $memberId);
        $planets = $repo->planets($universe, owners: [$owner]);
        self::assertCount(20, $planets);
        $individual = $resources->individualSnapshots($owner, $planets);
        foreach ($planets as $planet) {
            self::assertSame($resources->snapshot($planet, observedAt: $now), $individual[$planet->id]);
        }
        $this->expectException(\DomainException::class);
        $resources->individualSnapshots($owner, $page);
    }

    private function measure(string $path, int $size, int $id = 0): void
    {
        $label = $size.':'.$path;
        $mode = getenv('PAGE_SQL');
        $this->queries->trace = $mode === 'trace';
        $db = $this->em->getConnection();
        $questions = static fn (): int => (int) $db->fetchNumeric("SHOW SESSION STATUS LIKE 'Questions'")[1];
        $synchronized = in_array($path, [
            '/technologies', '/flottes', '/flottes/preparer', '/flottes/orbites', '/flottes/quai',
            '/boosts', '/inventaire/boites', '/inventaire/recompenses',
        ], true) || str_starts_with($path, '/planetes/{id}');
        for ($i = 0; $i <= ($mode === 'measure' ? 5 : 1); ++$i) {
            // Un clic à la seconde suivante exerce aussi le suivi de visite.
            $this->clock->sleep(1);
            $this->em->clear();
            $before = $questions();
            $this->queries->reset();
            $start = hrtime(true);
            $this->client->request('GET', str_replace('{id}', (string) $id, $path));
            $ms = (hrtime(true) - $start) / 1e6;
            $queries = $this->queries->getData()['default'] ?? [];
            $count = $questions() - $before - 1;
            $response = $this->client->getResponse();
            if ($mode) {
                fprintf(STDERR, "PAGE %s %d %d %d %.2f %.2f %d %d\n",
                    $label, $response->getStatusCode(), $count, count($queries),
                    1000 * array_sum(array_column($queries, 'executionMS')), $ms, strlen($response->getContent()), $i);
                $this->queries->report($label);
            }
            self::assertResponseIsSuccessful($label);
            if ($i === 0) {
                // La première ouverture reconstruit le classement et rattrape aussi les files hors ligne.
                if ($path === '/classement' && $size === 20) {
                    self::assertLessThanOrEqual(3650, $count, $label.' avec recalcul');
                }
                continue;
            }

            $limit = self::budget($path, $size, $synchronized);
            self::assertLessThanOrEqual($limit, $count, $label);
            if ($size === 1) {
                $this->singleColony[$path] = $count;
            } elseif ($size === 12 && isset($this->singleColony[$path])) {
                // Une lecture verrouillée par colonie supplémentaire, et quatre commandes de marge.
                self::assertLessThanOrEqual($this->singleColony[$path] + ($synchronized ? 11 : 0) + 4, $count, $label);
            }
        }
    }

    private static function budget(string $path, int $size, bool $synchronized): int
    {
        if ($size === 0) {
            return 2;
        }
        if (str_starts_with($path, '/admin')) {
            return match ($path) {
                '/admin' => 24,
                '/admin/joueurs/{id}' => 28,
                '/admin/universes/{id}/mesures', '/admin/universes/{id}/observatoire' => $size === 20 ? 50 : 30,
                default => 15,
            };
        }
        if (str_contains($path, '/objectif-technologique?')) {
            return 14;
        }
        if (str_contains($path, '/construction-maximum?')) {
            return 50;
        }
        if ($synchronized) {
            return $size + match ($path) {
                '/planetes/{id}' => 118,
                '/planetes/{id}/ressources' => 40,
                '/technologies', '/flottes', '/flottes/orbites', '/flottes/quai', '/flottes/preparer' => 90,
                default => 95,
            };
        }

        return match ($path) {
            '/flottes/destinations', '/api/classement', '/rapports/non-lus', '/flottes/surveillance' => 12,
            '/messages/non-lus' => 19,
            '/premiers-pas/panneau?colony={id}', '/recompense-quotidienne/panneau?colony={id}' => 30,
            '/wiki', '/wiki/recherche', '/univers', '/feedback', '/patchnotes',
            '/profil', '/profil/preferences', '/profil/vacances', '/profil/supprimer' => 51,
            '/carte-v2' => 94,
            '/joueurs/{id}' => 84,
            '/wiki/chapitres/missions', '/wiki/references/regles' => 53,
            '/classement' => 89,
            '/premiers-pas' => 74,
            '/planetes', '/carte', '/guildes', '/bourse' => 80,
            default => 77,
        };
    }
}
