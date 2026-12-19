<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{EditorialRevision, Fleet, FleetShip, MarketAccount, MarketOffer, MarketPlayerSale, PlayerUniverse, MarketTrade, Planet, PlanetResource, Player, PlayerBoost, Universe};
use App\Message\MarketConvoyDue;
use App\MessageHandler\MarketConvoyDueHandler;
use App\Repository\ResourceMarketRepository;
use App\Service\Colony\ResourceService;
use App\Service\Market\{MarketConvoys, MarketPresentation, MarketPricing, PlayerMarket, WeeklyMerchantDelivery};
use App\Service\Notification\OutboxRelay;
use App\Service\Player\{LeaderboardService, RegistrationService};
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Process\Process;

final class ResourceMarketTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $this->client->disableReboot();
        $this->clock = new MockClock('2026-11-26T18:40:00+00:00');
        self::getContainer()->set(ClockInterface::class, $this->clock);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        // Une base migrée et les fixtures ont des contraintes de noms différents.
        // Supprimer exclusivement les tables contrôlées dans cette base de test dédiée.
        $connection = $this->em->getConnection();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($connection->createSchemaManager()->listTableNames() as $table) {
                $connection->executeStatement('DROP TABLE '.$connection->quoteSingleIdentifier($table));
            }
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        }
        $tool->createSchema($metadata);
        self::getContainer()->get(UniverseImporter::class)->import();
    }

    public function testClosedMarketShowsOnlyItsPublishedBannersAndAdminCanPreviewTheDraft(): void
    {
        [$admin] = $this->fixture('BannerAdmin', true);
        $world = $admin->currentPlayerUniverse->universe;
        $other = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'turbo-1']);
        $this->client->loginUser($admin);
        $now = $this->clock->now();
        foreach ([
            [$world, 'station', 'Station publiée', $now],
            [$other, 'exchange', 'Autre univers', $now],
            [$world, 'exchange', 'Prochaine ouverture', $now->modify('+1 hour')],
        ] as [$universe, $code, $label, $publication]) {
            $revision = new EditorialRevision();
            $revision->kind = 'page';
            $revision->universe = $universe;
            $revision->code = $code;
            $revision->content = ['label' => $label, 'desktop' => 50, 'mobile' => 50];
            $revision->createdAt = $now;
            $revision->publishAt = $publication;
            $this->em->persist($revision);
        }
        $draft = clone $revision;
        $draft->content['label'] = 'Aperçu privé';
        $draft->publishAt = null;
        $this->em->persist($draft);
        $this->em->flush();

        $this->client->request('GET', '/bourse');
        self::assertSelectorTextSame('.market-hero h1', 'Station publiée');
        $this->client->request('GET', '/bourse/joueurs');
        self::assertSelectorTextSame('.market-hero h1', 'Marché des joueurs');
        $this->client->request('GET', '/admin/contenus?version='.$draft->id);
        self::assertSelectorTextSame('.market-hero h3', 'Aperçu privé');
        $this->clock->sleep(3600);
        $this->client->request('GET', '/bourse/joueurs');
        self::assertSelectorTextSame('.market-hero h1', 'Prochaine ouverture');
    }

    public function testAdminOpeningAndPlayerRoundTripThroughOutboxAndHandler(): void
    {
        [$admin, $home, $transport] = $this->fixture('MarketAdmin', true);
        $admin->preferences['timezone'] = 'Asia/Tokyo';
        $advanced = new FleetShip();
        $advanced->fleet = $transport->fleet;
        $advanced->slug = 'transport';
        $advanced->tier = 'intermediate';
        $advanced->quantity = 1;
        $this->em->persist($advanced);
        $this->em->flush();
        $member = $admin->currentPlayerUniverse;
        $universe = $member->universe;
        $this->client->loginUser($admin);
        $this->client->request('GET', '/bourse');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'n’accepte pas de nouveaux départs');
        $crawler = $this->client->request('GET', '/admin/univers/'.$universe->id.'/bourse');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Enregistrer la configuration')->form($this->targets() + ['enabled' => '1']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', '50 000');

        $crawler = $this->client->request('GET', '/bourse?planet='.$home->id);
        self::assertResponseIsSuccessful();
        self::assertCount(4, $crawler->filter('.market-trend:not([data-direction])'));
        $quote = $crawler->selectButton('Calculer le devis')->form([
            'quantity' => '2000', 'ships[transport][basic]' => 1, 'ships[transport][intermediate]' => 1,
        ]);
        $beforeMetal = $this->stock($home->id, 'metal');
        $beforePoints = self::getContainer()->get(LeaderboardService::class)->forUniverse($member)[0]['fleet_points'];
        $beforeNano = $this->stock($home->id, 'nano');
        $estimate = $quote->getPhpValues();
        $estimate['action'] = 'estimate';
        foreach ([
            ['planet' => -1], ['ships' => ['fighter' => ['basic' => 1]]],
            ['ships' => ['transport' => ['superior' => 1]]], ['ships' => ['transport' => ['basic' => -1]]],
        ] as $invalid) {
            $this->client->request('POST', '/bourse', $invalid + $estimate);
            self::assertResponseStatusCodeSame(422);
        }
        $this->client->request('POST', '/bourse', $estimate);
        self::assertResponseIsSuccessful();
        $live = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['basic' => 1, 'intermediate' => 1], $live['composition']);
        self::assertGreaterThan(0, $live['planetFuel']);
        self::assertSame(0, $this->em->getRepository(MarketTrade::class)->count([]));
        $this->client->submit($quote);
        self::assertResponseRedirects('/bourse', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.market-volumes', '2 000 Métal');
        self::assertSelectorTextContains('[data-quote-expires]', '27/11 à 03:42:00 JST');
        self::assertSelectorTextContains('[data-convoy-arrival]', '27/11 à 04:10 JST');
        self::assertSelectorTextContains('[data-convoy-return]', '27/11 à 04:40 JST');
        self::assertSelectorExists('[data-convoy-return] time[datetime="2026-11-26T19:40:00+00:00"]');
        self::assertSame($beforeMetal, $this->stock($home->id, 'metal'));

        $send = $crawler->selectButton('Confirmer et lancer les cargos')->form();
        $this->client->submit($send);
        self::assertResponseRedirects('/bourse', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.market-trip', 'Vers la station');
        self::assertSelectorTextContains('.market-trip', '27/11 à 04:10 JST');
        self::assertSelectorTextContains('.market-trip', '27/11 à 04:40 JST');
        $this->em->find(Player::class, $admin->id)->preferences['timezone'] = 'Europe/Paris';
        $this->em->flush();
        $this->client->request('GET', '/bourse');
        self::assertSelectorTextContains('.market-trip', '26/11 à 20:10 CET');
        self::assertSelectorExists('.market-trip time[datetime="2026-11-26T19:10:00+00:00"]');
        $first = $this->em->getRepository(MarketTrade::class)->findOneBy(['membershipId' => $member->id]);
        self::assertSame($live['composition'], $first->ships);
        self::assertEqualsWithDelta($live['planetFuel'], $first->reservedFuel, 0.00001);
        $this->client->request('GET', '/planetes/flotte');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.fleet-composition-table td', '2');
        self::assertSame(1800, $first->dueAt->getTimestamp() - $first->departedAt->getTimestamp());
        self::assertSame($beforeMetal - 2000, $this->stock($home->id, 'metal'));
        self::assertSame($beforeNano, $this->stock($home->id, 'nano'));

        $markets = self::getContainer()->get(ResourceMarketRepository::class);
        self::assertSame(50000, $markets->find($universe)->stock['nano'], 'Le lot réservé est toujours physiquement à la station.');
        self::assertSame($first->receiveQuantity, $markets->reserved($universe)['outgoing']['nano']);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT quantity FROM fleet_ship WHERE id = ?', [$transport->id]));
        self::assertSame($beforePoints, self::getContainer()->get(LeaderboardService::class)->forUniverse($member)[0]['fleet_points']);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM fleet WHERE status = 'traveling'"),
            'Le couloir dédié ne crée pas de cible d’attaque dans les flottes ordinaires.');
        $this->client->request('GET', '/flottes');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-market-trade="'.$first->id.'"]', 'Aller');
        $this->client->request('GET', '/flottes/surveillance?galaxy='.$home->solarSystem->galaxy->id);
        self::assertResponseIsSuccessful();
        $traffic = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($first->id, $traffic['marketTraffic'][0]['id']);
        self::assertSame('Bourse · A:0:0', $traffic['marketTraffic'][0]['to']);
        self::assertStringContainsString('Convoi de Bourse', $traffic['fleetLog']);
        $message = $this->relay($first->id);
        self::assertSame(1800000, $message['delay']);
        $handler = self::getContainer()->get(MarketConvoyDueHandler::class);
        $this->clock->sleep(1800);
        $handler($message['message']);
        $handler($message['message']);
        $this->em->clear();

        $return = $this->em->find(MarketTrade::class, $first->id);
        self::assertSame('returning', $return->status);
        $traffic = self::getContainer()->get(\App\Service\Market\MarketTraffic::class)->forViewer($this->em->find(Planet::class, $home->id)->owner);
        self::assertSame('Bourse · A:0:0', $traffic[0]['from']);
        self::assertSame('Retour', $traffic[0]['label']);
        self::assertSame(1800, $return->dueAt->getTimestamp() - $return->exchangedAt->getTimestamp());
        $market = $markets->find($return->universe);
        self::assertSame(50000 - $return->receiveQuantity, $market->stock['nano']);
        self::assertSame(52000, $market->stock['metal']);
        self::assertSame($return->receiveQuantity, $market->pressure['nano']);
        self::assertSame(-2000, $market->pressure['metal']);
        self::assertSame($beforeNano, $this->stock($home->id, 'nano'));
        $message = $this->relay($first->id);
        self::assertSame(1800000, $message['delay']);
        $this->clock->sleep(1800);
        $landingPlanet = $this->em->find(Planet::class, $home->id);
        $beforeDelivery = self::getContainer()->get(ResourceService::class)->snapshot($landingPlanet)['nano']['stock'];
        $handler($message['message']);
        $handler($message['message']);
        $this->em->clear();

        $closed = $this->em->find(MarketTrade::class, $first->id);
        self::assertSame('completed', $closed->status);
        self::assertSame(0, $this->em->getRepository(PlayerBoost::class)->count(['sourceType' => 'market_overflow']));
        $this->client->request('GET', '/flottes');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-market-trade]');
        self::assertEqualsWithDelta($beforeDelivery + $closed->receiveQuantity, $this->stock($home->id, 'nano'), .0001);
        self::assertSame(2, $this->em->find(FleetShip::class, $transport->id)->quantity);
        self::assertSame(1, $this->em->find(FleetShip::class, $advanced->id)->quantity);

        $this->clock->sleep(23 * 3600);
        $page = $this->client->request('GET', '/bourse');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.market-trend[data-direction="-1"]', 'Baisse de 2,0 %');
        $this->client->click($page->selectLink('Afficher les cours détaillés')->link());
        self::assertSelectorTextSame('.market-series[data-resource="nano"] tbody tr:nth-child(2) td', '4,0000');
    }

    public function testRemoteStationKeepsItsOwnPricesAndCargoAndAddsCrossingToBothLegs(): void
    {
        [$player, $origin] = $this->fixture('RemoteMarket');
        $member = $player->currentPlayerUniverse;
        $world = $member->universe;
        $world->gameSettings['features'][Universe::NAVIGATION] = true;
        $remote = new \App\Entity\Galaxy();
        $remote->name = 'B';
        $remote->universe = $world;
        $this->em->persist($remote);
        $this->em->flush();
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($player, $world, true, $this->targets());
        $markets = self::getContainer()->get(ResourceMarketRepository::class);
        $convoys = self::getContainer()->get(MarketConvoys::class);
        $input = ['pay' => 'metal', 'receive' => 'nano', 'quantity' => 100, 'rank' => 'basic', 'cargos' => 1];
        $local = $convoys->preview($member, $origin, $input);
        try {
            $convoys->preview($member, $origin, $input + ['station' => $remote->id]);
            self::fail('Un convoi distant exige le premier niveau.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Terminez la recherche', $error->getMessage());
        }
        $navigation = new \App\Entity\PlayerTechnology();
        $navigation->playerUniverse = $member;
        $navigation->slug = 'intergalactic_navigation';
        $this->em->persist($navigation);
        $speed = self::getContainer()->get(\App\Service\Catalog\GameCatalog::class)->getTierForUniverse($world, 'ships', 'transport', 'basic')['speed_galaxy'];
        foreach ([1 => 1, 0.75, 0.5625, 0.421875, 0.31640625] as $level => $factor) {
            $navigation->level = $level;
            $this->em->flush();
            $quote = $convoys->preview($member, $origin, $input + ['station' => $remote->id]);
            self::assertSame(1800 + max(60, (int) ceil(2000 * $factor / $speed * 3600)), $quote['legSeconds']);
            self::assertSame($local['oneWayFuel'], $quote['oneWayFuel']);
        }
        $navigation->level = 2;
        $this->em->flush();
        $quote = $convoys->preview($member, $origin, $input + ['station' => $remote->id]);
        self::assertSame(1800, $local['legSeconds']);
        self::assertGreaterThan(1800, $quote['legSeconds']);
        $convoys->depart($member, $origin, $quote, str_repeat('f', 32));
        $trade = $this->em->getRepository(MarketTrade::class)->findOneBy(['membershipId' => $member->id]);
        $navigation->level = 5;
        $this->em->flush();
        self::assertSame($remote->id, $trade->station);
        self::assertSame($quote['legSeconds'], $trade->dueAt->getTimestamp() - $trade->departedAt->getTimestamp());
        self::assertSame([], $markets->reserved($world)['outgoing']);
        self::assertSame($quote['received'], $markets->reserved($world, $remote->id)['outgoing']['nano']);
        $traffic = self::getContainer()->get(\App\Service\Market\MarketTraffic::class);
        $route = $traffic->forViewer($member)[0];
        $system = $origin->solarSystem;
        self::assertSame($system->id, $route['mapLegs'][0]['fromSystemId']);
        self::assertSame(-$system->galaxy->id, $route['mapLegs'][0]['toSystemId']);
        self::assertSame($system->galaxy->id, $route['transitRanges'][0]['fromGalaxyId']);
        self::assertSame($remote->id, $route['transitRanges'][0]['toGalaxyId']);
        self::assertSame(1800 / $trade->legSeconds, $route['transitRanges'][0]['start']);
        $world->gameSettings['features'][Universe::NAVIGATION] = false;
        $this->em->flush();
        $this->clock->sleep($trade->legSeconds);
        $token = $trade->token;
        $convoys->processDue($trade->id, $token);
        $convoys->processDue($trade->id, $token);
        self::assertSame('returning', $trade->status);
        self::assertSame($quote['legSeconds'], $trade->legSeconds);
        self::assertSame($trade->legSeconds, $trade->dueAt->getTimestamp() - $this->clock->now()->getTimestamp());
        $route = $traffic->forViewer($member)[0];
        self::assertSame($remote->id, $route['transitRanges'][0]['fromGalaxyId']);
        self::assertSame($system->galaxy->id, $route['transitRanges'][0]['toGalaxyId']);
        self::assertSame(-$system->galaxy->id, $route['mapLegs'][0]['fromSystemId']);
        self::assertSame($system->id, $route['mapLegs'][0]['toSystemId']);
        self::assertSame($route['transitRanges'][0]['end'], $route['mapLegs'][0]['start']);
        self::assertSame($this->targets()['metal'], $markets->find($world)->stock['metal']);
        self::assertSame($this->targets()['metal'] + 100, $markets->find($world, $remote->id)->stock['metal']);
        $this->clock->sleep($trade->legSeconds);
        $token = $trade->token;
        $convoys->processDue($trade->id, $token);
        $convoys->processDue($trade->id, $token);
        self::assertSame('completed', $trade->status);

        $world->gameSettings['features'][Universe::NAVIGATION] = true;
        $this->em->flush();
        foreach ([900, 1801] as $elapsed) {
            $quote = $convoys->preview($member, $origin, $input + ['station' => $remote->id]);
            $convoys->depart($member, $origin, $quote, bin2hex(random_bytes(16)));
            $id = $traffic->forViewer($member)[0]['id'];
            $this->clock->sleep($elapsed);
            $convoys->recall($member, $id);
            $route = $traffic->forViewer($member)[0];
            if ($elapsed === 900) {
                self::assertSame([], $route['transitRanges']);
                self::assertEquals(0.5, $route['mapLegs'][0]['fromFraction']);
            } else {
                self::assertSame($remote->id, $route['transitRanges'][0]['fromGalaxyId']);
                self::assertEqualsWithDelta(1 - 1 / ($quote['legSeconds'] - 1800), $route['transitRanges'][0]['fromFraction'], 1e-9);
                self::assertEqualsWithDelta(1 / $elapsed, $route['mapLegs'][0]['start'], 1e-9);
            }
            $this->clock->sleep($elapsed);
            $convoys->processDue($id, $this->em->find(MarketTrade::class, $id)->token);
        }
        $world->gameSettings['features'][Universe::NAVIGATION] = false;
        $this->em->flush();

        $this->client->loginUser($player);
        $this->client->request('GET', '/bourse?station='.$remote->id.'&planet='.$origin->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.market-hero', 'B:0:0');
        $this->client->request('GET', '/bourse?station=9999999');
        self::assertResponseStatusCodeSame(404);
        $this->expectException(\DomainException::class);
        $convoys->preview($member, $origin, $input + ['station' => $remote->id]);
    }

    public function testOffersAndGoodsStayAtTheirStationAndCreditsFollowTheEmpire(): void
    {
        [$player] = $this->fixture('RemoteSeller');
        [$buyer] = $this->fixture('RemoteBuyer');
        $seller = $player->currentPlayerUniverse;
        $world = $seller->universe;
        $remote = new \App\Entity\Galaxy();
        $remote->name = 'B';
        $remote->universe = $world;
        $this->em->persist($remote);
        $this->em->flush();
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($player, $world, true, $this->targets());
        $sellerAccount = $this->fundMarketAccount($seller, 1000, 40);
        $sellerAccount->moveGoods('metal', 10, $remote->id);
        $buyerAccount = $this->fundMarketAccount($buyer->currentPlayerUniverse, 5000, 20);
        $orders = self::getContainer()->get(PlayerMarket::class);
        $markets = self::getContainer()->get(ResourceMarketRepository::class);
        $terms = PlayerMarket::listingTerms(10, '2', 2);
        $orders->order($seller, bin2hex(random_bytes(16)), 'list', 'metal', 10, '2', 0,
            $terms + ['days' => \App\Service\Market\StationPolicy::read($world)['days'], 'destination' => 0], $remote->id);
        self::assertSame([], $markets->offers($seller, 'metal', 1));
        [$offer] = $markets->offers($seller, 'metal', 1, $remote->id);
        $orders->order($buyer->currentPlayerUniverse, bin2hex(random_bytes(16)), 'purchase', 'metal', 3, '', $offer->id, station: $remote->id);
        self::assertSame(4400, $buyerAccount->cents);
        self::assertSame(1000 - $terms['fee'] + 600, $sellerAccount->cents);
        self::assertSame(20, $buyerAccount->goodsAt(0)['metal']);
        self::assertSame(3, $buyerAccount->goodsAt($remote->id)['metal']);
        self::assertSame(40, $sellerAccount->goodsAt(0)['metal']);
        self::assertNull($markets->find($world)->lastPlayerPrices);
        self::assertSame(200, $markets->find($world, $remote->id)->lastPlayerPrices['metal']);
        $this->clock->sleep($offer->expiresAt->getTimestamp() - $this->clock->now()->getTimestamp() + 1);
        $expiry = self::getContainer()->get(\App\Service\Market\MarketOfferExpiry::class);
        $expiry->tick();
        $expiry->tick();
        self::assertSame(7, $sellerAccount->goodsAt($remote->id)['metal']);
        $terms = PlayerMarket::listingTerms(4, '2', 2);
        $orders->order($seller, bin2hex(random_bytes(16)), 'list', 'metal', 4, '2', 0,
            $terms + ['days' => \App\Service\Market\StationPolicy::read($world)['days'], 'destination' => 0], $remote->id);
        [$offer] = $markets->offers($seller, 'metal', 1, $remote->id);
        try {
            $orders->order($buyer->currentPlayerUniverse, bin2hex(random_bytes(16)), 'purchase', 'metal', 3, '', $offer->id);
            self::fail('L’identifiant distant ne doit pas permettre un achat dans la station locale.');
        } catch (\DomainException $error) {
            self::assertSame('Offre indisponible.', $error->getMessage());
        }
    }

    public function testTradeCanIncreaseStationStockPastTheMaximumMerchantTarget(): void
    {
        [$player, $planet] = $this->fixture('MarketBeyondTarget');
        $member = $player->currentPlayerUniverse;
        $universe = $member->universe;
        $limit = \App\Service\Market\MarketPricing::MAX_TARGET;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($player, $universe, true, [
            'metal' => $limit, 'nano' => $limit, 'hydrogen' => $limit, 'antimatter' => $limit,
        ]);
        $markets = self::getContainer()->get(ResourceMarketRepository::class);
        $convoys = self::getContainer()->get(MarketConvoys::class);
        $quote = $convoys->preview($member, $planet, [
            'pay' => 'metal', 'receive' => 'nano', 'quantity' => 300, 'rank' => 'basic', 'cargos' => 1,
        ]);
        $convoys->depart($member, $planet, $quote, str_repeat('a', 32));
        $trade = $this->em->getRepository(MarketTrade::class)->findOneBy(['membershipId' => $member->id]);
        self::assertNotNull($trade);
        self::assertSame($limit, $markets->find($universe)->stock['metal'], 'Le stock ne bouge pas avant livraison.');
        $this->clock->sleep(1800);
        $token = $trade->token;
        $convoys->processDue($trade->id, $token);
        $convoys->processDue($trade->id, $token);
        $market = $markets->find($universe);
        self::assertSame($limit + 300, $market->stock['metal']);
        self::assertSame($limit - $quote['received'], $market->stock['nano']);
        self::assertSame(-300, $market->pressure['metal']);
        self::assertSame($quote['received'], $market->pressure['nano']);
    }

    public function testRecallAndOverflowPreserveAssetsWithoutNewTrade(): void
    {
        [$player, $planet, $transport] = $this->fixture('MarketRecall');
        $member = $player->currentPlayerUniverse;
        $admin = self::getContainer()->get(WeeklyMerchantDelivery::class);
        $admin->configure($player, $member->universe, true, $this->targets());
        $convoys = self::getContainer()->get(MarketConvoys::class);
        $before = $this->stock($planet->id, 'metal');
        $quote = $convoys->preview($member, $planet, ['pay' => 'metal', 'receive' => 'nano', 'quantity' => 300, 'rank' => 'basic', 'cargos' => 1]);
        $key = str_repeat('c', 32);
        $convoys->depart($member, $planet, $quote, $key);
        $convoys->depart($member, $planet, $quote, $key);
        $trades = $this->em->getRepository(MarketTrade::class)->findAll();
        self::assertCount(1, $trades);
        $trade = $trades[0];
        $oldToken = $trade->token;
        $this->clock->sleep(300);
        $convoys->recall($member, $trade->id);
        $traffic = self::getContainer()->get(\App\Service\Market\MarketTraffic::class);
        $projection = $traffic->forViewer($member, $planet->solarSystem->galaxy);
        self::assertSame('Rappel', $projection[0]['label']);
        self::assertSame('Position du rappel', $projection[0]['from']);
        self::assertEqualsWithDelta(1 / 6, $projection[0]['returnFraction'], .000001);
        [$other] = $this->fixture('MarketPrivate');
        self::assertSame([], $traffic->forViewer($other->currentPlayerUniverse, $planet->solarSystem->galaxy));
        $this->clock->sleep(300);
        $convoys->processDue($trade->id, $oldToken);
        self::assertSame('returning', $trade->status);
        // Un entrepôt déjà plein envoie tout le fret rappelé dans une seule boîte.
        $metal = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $planet, 'resourceType' => 'metal']);
        $metal->currentStock = $before + 10_000_000;
        $this->em->flush();
        $newToken = $trade->token;
        $convoys->processDue($trade->id, $newToken);
        $convoys->processDue($trade->id, $newToken);
        self::assertSame(2, $transport->quantity);
        self::assertArrayNotHasKey('metal', $transport->fleet->cargo);
        $boxes = $this->em->getRepository(PlayerBoost::class)->findBy(['sourceType' => 'market_overflow']);
        self::assertCount(1, $boxes);
        self::assertSame($member->id, $boxes[0]->playerUniverse->id);
        self::assertTrue($boxes[0]->giftUnread);
        self::assertEquals(['metal' => 300], $boxes[0]->payload['resources']);
        self::assertSame(0.0, $transport->fleet->storedFuel);
        self::assertNull($trade->exchangedAt);
        self::assertSame([], self::getContainer()->get(ResourceMarketRepository::class)->find($member->universe)->pressure);
    }

    public function testPartialUnloadBoxesOnlyTheRemainderAndThePlayerCanRedeemIt(): void
    {
        [$player, $planet, $ship] = $this->fixture('MarketBox');
        $member = $player->currentPlayerUniverse;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($player, $member->universe, true, $this->targets());
        $convoys = self::getContainer()->get(MarketConvoys::class);
        $quote = $convoys->preview($member, $planet, [
            'pay' => 'metal', 'receive' => 'nano', 'quantity' => 300, 'rank' => 'basic', 'cargos' => 1,
        ]);
        $convoys->depart($member, $planet, $quote, str_repeat('b', 32));
        $trade = $this->em->getRepository(MarketTrade::class)->findOneBy(['membershipId' => $member->id]);
        $handler = self::getContainer()->get(MarketConvoyDueHandler::class);
        $outbound = $this->relay($trade->id)['message'];
        $this->clock->sleep(1800);
        $handler($outbound);
        $message = $this->relay($trade->id)['message'];
        $this->clock->sleep(1800);

        // La production fractionnaire a laissé exactement 10,25 unités libres à la livraison.
        $resources = self::getContainer()->get(ResourceService::class);
        $capacity = $resources->capacity($planet, 'nano', []);
        $stock = $resources->materialize($planet)['nano'];
        $stock->currentStock = $capacity - 10.25;
        $idle = $this->em->find(Fleet::class, $ship->fleet->id);
        $idle->cargo = ['metal' => 8];
        $this->em->flush();
        $handler($message);
        $handler($message);
        $this->em->clear();

        $boxes = $this->em->getRepository(PlayerBoost::class)->findBy(['sourceType' => 'market_overflow']);
        self::assertCount(1, $boxes);
        $remainder = $trade->receiveQuantity - 10.25;
        self::assertEquals(['nano' => $remainder], $boxes[0]->payload['resources']);
        self::assertEquals($capacity, $this->stock($planet->id, 'nano'));
        self::assertEquals(['metal' => 8], $this->em->find(Fleet::class, $ship->fleet->id)->cargo);

        // Ouvrir la boîte depuis l’inventaire réel après avoir libéré de la place.
        $stock = $this->em->find(PlanetResource::class, $stock->id);
        $stock->currentStock = 0;
        $this->em->flush();
        $this->client->loginUser($this->em->find(Player::class, $player->id));
        $page = $this->client->request('GET', '/inventaire/boites');
        self::assertResponseIsSuccessful();
        $card = $page->filter('[data-box-id="'.$boxes[0]->id.'"]');
        self::assertSame('Boîte de surplus de la Bourse', $card->filter('h3')->text());
        $this->client->submit($card->selectButton('Ouvrir cette boîte')->form(['planet_id' => $planet->id]));
        self::assertResponseRedirects('/inventaire/boites');
        $this->client->followRedirect();
        self::assertSelectorNotExists('[data-box-id="'.$boxes[0]->id.'"]');
        self::assertEqualsWithDelta($remainder, $this->stock($planet->id, 'nano'), 0.000001);
    }

    public function testMerchantUsesClosedWeekPhysicalStockAndIsIdempotent(): void
    {
        [$player, $planet] = $this->fixture('MarketMerchant');
        $universe = $player->currentPlayerUniverse->universe;
        $delivery = self::getContainer()->get(WeeklyMerchantDelivery::class);
        $marketRepo = self::getContainer()->get(ResourceMarketRepository::class);
        $delivery->configure($player, $universe, true, $this->targets());
        $market = $marketRepo->find($universe);
        $market->stock['nano'] = 49000;
        $market->stock['antimatter'] = 40000;
        $market->pressure = ['nano' => 2000];
        $presentation = self::getContainer()->get(MarketPresentation::class);
        $previousIndex = $presentation->rows($market)['nano']['index'];
        $exchangeTimes = [
            ['2026-11-27T07:59:59Z', 'nano', 20000, 'completed'],
            ['2026-11-27T08:00:00Z', 'antimatter', 6000, 'completed'],
            [null, 'nano', 10000, 'outbound'],
        ];
        foreach ($exchangeTimes as $i => [$at, $resource, $quantity, $status]) {
            $trade = new MarketTrade();
            $trade->universe = $universe;
            $trade->membershipId = $player->currentPlayerUniverse->id;
            $trade->originId = $trade->returnPlanetId = $planet->id;
            $trade->requestKey = str_repeat(dechex($i + 1), 32);
            $trade->status = $status;
            $trade->payResource = 'metal';
            $trade->payQuantity = 1;
            $trade->receiveResource = $resource;
            $trade->receiveQuantity = $quantity;
            $trade->oneWayFuel = $trade->reservedFuel = 1.0;
            $trade->departedAt = new \DateTimeImmutable('2026-11-27T07:00:00Z');
            $trade->exchangedAt = $at ? new \DateTimeImmutable($at) : null;
            $this->em->persist($trade);
        }
        $this->em->flush();
        $now = new \DateTimeImmutable('2026-11-27T08:10:00Z');
        $this->clock->sleep($now->getTimestamp() - $this->clock->now()->getTimestamp());
        $command = (new Application(self::$kernel))->find('app:outbox:relay');
        $tester = new CommandTester($command);
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->clock->sleep(31);
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $universe = $this->em->find(Universe::class, $universe->id);
        $market = $marketRepo->find($universe);
        self::assertSame(50000, $market->stock['nano']);
        self::assertSame(40000, $market->stock['antimatter']);
        self::assertSame(['nano' => 2000], $market->pressure);
        self::assertLessThan($previousIndex, $presentation->rows($market)['nano']['index']);
        self::assertSame(10000, $marketRepo->reserved($universe)['outgoing']['nano']);
        $log = $marketRepo->merchantLog($universe);
        self::assertCount(1, $log);
        self::assertSame(['nano' => 1000], $log[0]->quantities);
        self::assertSame('2026-11-27', $log[0]->occurrence);
    }

    public function testLostOriginDoesNotDeliverToConquerorAndRedirectRequiresTravel(): void
    {
        [$player, $origin] = $this->fixture('MarketOwner');
        [$other] = $this->fixture('MarketConqueror');
        $member = $player->currentPlayerUniverse;
        $universe = $member->universe;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($player, $universe, true, $this->targets());
        $convoys = self::getContainer()->get(MarketConvoys::class);
        $resources = self::getContainer()->get(ResourceService::class);
        $input = ['pay' => 'metal', 'receive' => 'nano', 'quantity' => 1000, 'rank' => 'basic', 'cargos' => 1];
        $quote = $convoys->preview($member, $origin, $input);
        $convoys->depart($member, $origin, $quote, str_repeat('d', 32));
        $trade = $this->em->getRepository(MarketTrade::class)->findOneBy(['membershipId' => $member->id]);
        $this->clock->sleep(1800);
        $convoys->processDue($trade->id, $trade->token);
        $origin->owner = $other->currentPlayerUniverse;
        $this->em->flush();
        $conquerorStock = $this->stock($origin->id, 'nano');
        $this->clock->sleep(1800);
        $prior = $trade->token;
        $convoys->processDue($trade->id, $prior);
        self::assertSame('awaiting_colony', $trade->status);
        self::assertSame($conquerorStock, $this->stock($origin->id, 'nano'));

        // Le départ est aléatoire. Le convoi peut rejoindre toute autre colonie du même univers.
        $fallback = $this->em->getRepository(Planet::class)->createQueryBuilder('planet')
            ->join('planet.solarSystem', 'system')
            ->join('system.galaxy', 'galaxy')
            ->where('galaxy.universe = :universe AND planet.owner IS NULL AND planet.npcPlanet = false')
            ->setParameter('universe', $universe)
            ->orderBy('planet.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        self::assertNotNull($fallback);
        $fallback->owner = $member;
        $resources->initialize($fallback, true);
        $this->em->flush();
        $convoys->reroute($member, $trade->id, $fallback);
        self::assertSame($fallback->id, $trade->returnPlanetId);
        self::assertSame(1800, $trade->dueAt->getTimestamp() - $this->clock->now()->getTimestamp());
        $convoys->processDue($trade->id, $prior);
        self::assertSame('returning', $trade->status);
        $this->clock->sleep(1800);
        $departureStock = $resources->snapshot($fallback)['nano']['stock'];
        $convoys->processDue($trade->id, $trade->token);
        self::assertSame('completed', $trade->status);
        self::assertEqualsWithDelta($departureStock + $quote['received'], $this->stock($fallback->id, 'nano'), .0001);
        self::assertSame($conquerorStock, $this->stock($origin->id, 'nano'));
    }

    public function testCompetingPlayersCannotReserveLastLotTwice(): void
    {
        [$first, $firstPlanet] = $this->fixture('MarketRaceFirst');
        [$second, $secondPlanet] = $this->fixture('MarketRaceSecond');
        $firstMember = $first->currentPlayerUniverse;
        $secondMember = $second->currentPlayerUniverse;
        $universe = $firstMember->universe;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($first, $universe, true, $this->targets());
        $markets = self::getContainer()->get(ResourceMarketRepository::class);
        $convoys = self::getContainer()->get(MarketConvoys::class);
        $input = ['pay' => 'metal', 'receive' => 'nano', 'quantity' => 1000, 'rank' => 'basic', 'cargos' => 1];
        $market = $markets->find($universe);
        // À ce niveau de rareté, 400 unités couvrent un seul des deux convois.
        $market->stock['nano'] = 400;
        $this->em->flush();
        $quotes = [$convoys->preview($firstMember, $firstPlanet, $input), $convoys->preview($secondMember, $secondPlanet, $input)];
        self::assertGreaterThan(200, $quotes[0]['received']);

        $answers = $this->raceMarketOrders([
            ['member' => $firstMember->id, 'planet' => $firstPlanet->id, 'quote' => $quotes[0]],
            ['member' => $secondMember->id, 'planet' => $secondPlanet->id, 'quote' => $quotes[1]],
        ]);
        self::assertSame(['Le stock disponible de la station ne couvre pas ce lot. Réduisez votre échange.', 'accepted'], $answers);
        self::assertCount(1, $this->em->getRepository(MarketTrade::class)->findAll());
        self::assertSame($quotes[0]['received'], $markets->reserved($universe)['outgoing']['nano']);
        $paid = [$this->stock($firstPlanet->id, 'metal'), $this->stock($secondPlanet->id, 'metal')];
        self::assertLessThan(10000, min($paid), 'Un seul acheteur a payé son lot.');
        self::assertSame(10000.0, max($paid), 'L’acheteur refusé garde tout son fret.');
    }

    public function testTwoBuyersCompeteForTheSameLastUnits(): void
    {
        [$seller] = $this->fixture('RaceSeller');
        [$first] = $this->fixture('RaceBuyerOne');
        [$second] = $this->fixture('RaceBuyerTwo');
        $member = $seller->currentPlayerUniverse;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($seller, $member->universe, true, $this->targets());
        $this->fundMarketAccount($member, 100, 5);
        $this->fundMarketAccount($first->currentPlayerUniverse, 1000);
        $this->fundMarketAccount($second->currentPlayerUniverse, 1000);
        self::getContainer()->get(PlayerMarket::class)->order($member, bin2hex(random_bytes(16)), 'list', 'metal', 5, '2.00', 0);
        $offer = $this->em->getRepository(MarketOffer::class)->findOneBy(['seller' => $member]);
        $answers = $this->raceMarketOrders([
            ['member' => $first->currentPlayerUniverse->id, 'offer' => $offer->id],
            ['member' => $second->currentPlayerUniverse->id, 'offer' => $offer->id],
        ]);
        self::assertSame(['Offre indisponible.', 'accepted'], $answers);
        $this->em->clear();
        $firstAccount = $this->em->find(MarketAccount::class, $first->currentPlayerUniverse->id);
        $secondAccount = $this->em->find(MarketAccount::class, $second->currentPlayerUniverse->id);
        self::assertSame(5, $firstAccount->goods['metal'] + $secondAccount->goods['metal']);
        self::assertSame(1000, $firstAccount->cents + $secondAccount->cents);
        self::assertSame(1080, $this->em->find(MarketAccount::class, $member->id)->cents);
    }

    private function raceMarketOrders(array $orders): array
    {
        $barrier = tempnam(sys_get_temp_dir(), 'market-race-');
        unlink($barrier);
        $ready = [$barrier.'.first', $barrier.'.second'];
        $processes = [];
        try {
            foreach ($orders as $i => $order) {
                $process = new Process([
                    PHP_BINARY, dirname(__DIR__).'/Support/concurrent_market_departure.php',
                    json_encode($order + [
                        'key' => str_repeat((string) ($i + 1), 32), 'ready' => $ready[$i], 'barrier' => $barrier,
                        'now' => $this->clock->now()->format(DATE_ATOM),
                    ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                ], timeout: 20);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 12;
            while (!is_file($ready[0]) || !is_file($ready[1])) {
                if (microtime(true) >= $deadline) {
                    self::fail('Les deux connexions concurrentes ne sont pas prêtes.');
                }
                usleep(10000);
            }
            self::assertNotSame(file_get_contents($ready[0]), file_get_contents($ready[1]));
            touch($barrier);
            $answers = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $answers[] = trim($process->getOutput());
            }
            sort($answers);
            return $answers;
        } finally {
            foreach ($processes as $process) {
                $process->stop(0.5);
            }
            foreach ([$barrier, ...$ready] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function testStationCargoSalesPurchasesAndPrivateDepositsUseTheirOwnAssets(): void
    {
        [$seller, $home] = $this->fixture('MarketCredits');
        $member = $seller->currentPlayerUniverse;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($seller, $member->universe, true, $this->targets());
        $playerMarket = self::getContainer()->get(PlayerMarket::class);
        $convoys = self::getContainer()->get(MarketConvoys::class);
        $station = self::getContainer()->get(ResourceMarketRepository::class)->find($member->universe);

        foreach (['sell', 'buy', 'deposit', 'collect'] as $operation) {
            $quantity = match ($operation) {
                'sell' => 200, 'buy' => 30, 'deposit' => 17, 'collect' => 5,
            };
            $input = ['operation' => $operation, 'pay' => 'metal', 'receive' => 'metal', 'quantity' => $quantity, 'rank' => 'basic', 'cargos' => 1];
            $quote = $convoys->preview($member, $home, $input);
            $beforeStock = $station->stock['metal'];
            $beforeCredits = $playerMarket->account($member)?->cents ?? 0;
            $beforeDepot = $playerMarket->account($member)?->goods['metal'] ?? 0;
            $this->clock->sleep(1);
            $key = bin2hex(random_bytes(16));
            $convoys->depart($member, $home, $quote, $key);
            $trade = $this->em->getRepository(MarketTrade::class)->findOneBy(['requestKey' => $key]);
            self::assertSame($beforeStock, $station->stock['metal']);
            self::assertSame($beforeCredits - ($operation === 'buy' ? $quote['creditCents'] : 0), $playerMarket->account($member)?->cents ?? 0);
            $this->clock->sleep(1800);
            $token = $trade->token;
            $convoys->processDue($trade->id, $token);
            $convoys->processDue($trade->id, $token);
            self::assertSame($beforeStock + match ($operation) { 'sell' => $quantity, 'buy' => -$quantity, default => 0 }, $station->stock['metal']);
            self::assertSame($beforeCredits + match ($operation) {
                'sell' => $quote['creditCents'], 'buy' => -$quote['creditCents'], default => 0,
            }, $playerMarket->account($member)->cents);
            self::assertSame($beforeDepot + match ($operation) { 'deposit' => $quantity, 'collect' => -$quantity, default => 0 },
                $playerMarket->account($member)->goods['metal'] ?? 0);
            $this->clock->sleep(1800);
            $convoys->processDue($trade->id, $trade->token);
            self::assertSame('completed', $trade->status);
        }

        foreach (['buy', 'collect'] as $operation) {
            $account = $playerMarket->account($member);
            $balance = $account->cents;
            $goods = $account->goods;
            $quote = $convoys->preview($member, $home, ['operation' => $operation, 'pay' => 'metal', 'receive' => 'metal',
                'quantity' => 1, 'rank' => 'basic', 'cargos' => 1]);
            $key = bin2hex(random_bytes(16));
            $convoys->depart($member, $home, $quote, $key);
            $trade = $this->em->getRepository(MarketTrade::class)->findOneBy(['requestKey' => $key]);
            $convoys->recall($member, $trade->id);
            $this->clock->sleep(2);
            $convoys->processDue($trade->id, $trade->token);
            self::assertSame($balance, $account->cents);
            self::assertSame($goods, $account->goods);
        }
    }

    public function testEscrowReservesSpaceAndAChangedFeeRequiresANewPreview(): void
    {
        [$seller,$home] = $this->fixture('PolicySeller',true);
        $member = $seller->currentPlayerUniverse;
        $policy = ['fee'=>4,'days'=>3,'capacity'=>100,'merchant'=>75];
        $station = self::getContainer()->get(WeeklyMerchantDelivery::class);
        $station->configure($seller,$member->universe,true,$this->targets(),$policy);
        $account = $this->fundMarketAccount($member,2000,100);
        $players = self::getContainer()->get(PlayerMarket::class);
        $draft = ['fee'=>400,'days'=>3,'destination'=>$home->id];
        $players->order($member,bin2hex(random_bytes(16)),'list','metal',100,'1',0,$draft);
        try {
            $players->assertRoom($member,1);
            self::fail('Un lot en vente occupe encore de la place.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Capacité',$e->getMessage());
        }
        $policy['fee'] = 5;
        $station->configure($seller,$member->universe,true,$this->targets(),$policy);
        try {
            $players->order($member,bin2hex(random_bytes(16)),'list','metal',100,'1',0,$draft);
            self::fail('Le tarif affiché doit être confirmé à nouveau.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('conditions ont changé',$e->getMessage());
        }
        self::assertSame(1600,$account->cents);
        self::assertSame(1,$this->em->getRepository(MarketOffer::class)->count(['seller'=>$member]));
    }

    public function testOfferExpiresIntoChosenColonyOnceAndExcessIsLost(): void
    {
        [$seller,$planet] = $this->fixture('ExpirySeller',true);
        $member = $seller->currentPlayerUniverse;
        $world = $member->universe;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($seller,$world,true,$this->targets(),['fee'=>4,'days'=>1,'capacity'=>200,'merchant'=>75]);
        $account = $this->fundMarketAccount($member,2000,100);
        $players = self::getContainer()->get(PlayerMarket::class);
        $draft = ['destination'=>$planet->id,'fee'=>400,'days'=>1];
        $players->order($member,bin2hex(random_bytes(16)),'list','metal',100,'1',0,$draft);
        self::assertSame(1600,$account->cents);
        $repo = self::getContainer()->get(ResourceMarketRepository::class);
        self::assertCount(1,$repo->offers($member,'metal',1));
        $this->clock->sleep(86401);
        $stock = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal']);
        $capacity = self::getContainer()->get(ResourceService::class)->snapshot($planet)['metal']['capacity'];
        $stock->currentStock = $capacity - 30;
        $stock->lastUpdatedAt = $this->clock->now();
        $this->em->flush();
        self::assertCount(0,$repo->offers($member,'metal',1));
        $expiry = self::getContainer()->get(\App\Service\Market\MarketOfferExpiry::class);
        $expiry->tick();
        $expiry->tick();
        $this->em->refresh($stock);
        self::assertEquals($capacity,$stock->currentStock);
        self::assertSame(0,$account->goods['metal']);
        self::assertSame(1600,$account->cents);
        self::assertSame(0,$this->em->getRepository(MarketOffer::class)->count(['seller'=>$member]));
    }

    public function testPublicListingChargesBeforePublicationThenPaysEveryPurchasedUnitInFull(): void
    {
        [$seller] = $this->fixture('MarketListingSeller');
        [$buyer] = $this->fixture('MarketListingBuyer');
        $seller->emailVerifiedAt = $this->clock->now();
        $this->em->flush();
        $member = $seller->currentPlayerUniverse;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($seller, $member->universe, true, $this->targets());
        $sellerAccount = $this->fundMarketAccount($member, 2000, 100);
        $buyerAccount = $this->fundMarketAccount($buyer->currentPlayerUniverse, 50000);
        $this->client->loginUser($seller);
        $page = $this->client->request('GET', '/bourse/joueurs?resource=metal');
        self::assertResponseIsSuccessful();
        $this->client->submit($page->selectButton('Vérifier la taxe et le produit de la vente')->form(['quantity' => 100, 'price' => '3.50']));
        $page = $this->client->followRedirect();
        self::assertSelectorTextContains('main', '350,00 crédits');
        self::assertSelectorTextContains('main', '7,00 crédits');
        self::assertSame(2000, $sellerAccount->cents);
        $this->client->submit($page->selectButton('Payer la taxe et publier')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Retirer les invendus');
        $sellerAccount = $this->em->find(MarketAccount::class, $member->id);
        self::assertSame(1300, $sellerAccount->cents);
        self::assertSame(0, $sellerAccount->goods['metal']);

        $this->client->loginUser($buyer);
        $page = $this->client->request('GET', '/bourse/joueurs?resource=metal');
        $buy = $page->selectButton('Acheter pour mon dépôt')->form(['quantity' => 30]);
        $this->client->submit($buy);
        $this->client->submit($buy);
        $this->client->followRedirect();
        $sellerAccount = $this->em->find(MarketAccount::class, $member->id);
        $buyerAccount = $this->em->find(MarketAccount::class, $buyer->currentPlayerUniverse->id);
        self::assertEquals(1, $this->em->getConnection()->fetchOne("SELECT amount FROM achievement_progress WHERE player_id=? AND track='trade'", [$seller->id]));
        self::assertSame(1300 + 10500, $sellerAccount->cents);
        self::assertSame(39500, $buyerAccount->cents);
        $sales = $this->em->getRepository(MarketPlayerSale::class)->findAll();
        self::assertCount(1, $sales);
        self::assertSame(30, $sales[0]->quantity);
        self::assertSame(350, $sales[0]->unitCents);
        self::assertSame(30, $buyerAccount->goods['metal']);
        $this->client->loginUser($seller);
        $page = $this->client->request('GET', '/bourse/joueurs?resource=metal');
        $this->client->submit($page->selectButton('Retirer les invendus')->form());
        $this->client->followRedirect();
        $sellerAccount = $this->em->find(MarketAccount::class, $member->id);
        self::assertSame(70, $sellerAccount->goods['metal']);
        self::assertSame(11800, $sellerAccount->cents);
        self::assertSame(0, $this->em->getRepository(MarketOffer::class)->count([]));
        $this->clock->sleep(6 * 3600);
        $this->client->loginUser($seller);
        $this->client->request('GET', '/classement?category=credits');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.ranking-table--players tbody tr:first-child', 'MarketListingBuyer');
        self::assertSelectorTextContains('[data-category="credits"]', '395,00');
    }

    public function testHistoryUsesPastTargetsSettledVolumesAndOnlySalesOfTheCurrentUniverse(): void
    {
        $this->clock->modify('2026-10-10 18:40 UTC');
        [$admin] = $this->fixture('HistoryAdmin', true);
        $world = $admin->currentPlayerUniverse->universe;
        $other = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'turbo-1']);
        $station = self::getContainer()->get(WeeklyMerchantDelivery::class);
        $targets = $this->targets();
        $station->configure($admin, $world, true, $targets);
        $this->clock->modify('+23 days');
        $station->configure($admin, $world, false, $targets);
        $this->clock->modify('+2 days');
        $station->configure($admin, $world, true, $targets);
        $this->clock->modify('+5 days +1 second');
        $station->configure($admin, $world, true, ['metal' => 100000, 'nano' => 25000] + $targets);
        $this->clock->modify('+1 day -1 second');
        $now = $this->clock->now();

        // Un apport réellement appliqué change le stock et le cours d’hydrogène de la dernière tranche.
        $market = self::getContainer()->get(ResourceMarketRepository::class)->find($world);
        $market->stock['hydrogen'] += 5000;
        $this->em->getConnection()->insert('market_merchant_delivery', [
            'universe_id' => $world->id, 'occurrence' => '2026-11-06',
            'applied_at' => $now->format('Y-m-d H:i:s'), 'quantities' => '{"hydrogen":5000}',
        ]);
        foreach ([
            [$world, 'metal', 30, 350, 'now'], [$world, 'metal', 10, 150, '-24 hours +1 second'],
            [$world, 'metal', 1, 700, '-24 hours'], [$world, 'metal', 1, 900, '-30 days'],
            [$world, 'nano', 1, 800, 'now'], [$other, 'metal', 100, 900, 'now'],
        ] as [$universe, $resource, $quantity, $unit, $date]) {
            $this->em->persist(new MarketPlayerSale($universe, $resource, $quantity, $unit, $now->modify($date)));
        }
        $this->em->flush();
        $this->client->loginUser($admin);
        $page = $this->client->request('GET', '/bourse');
        self::assertResponseIsSuccessful();
        $trends = $page->filter('.market-trend');
        self::assertStringContainsString('↗ Hausse de 25,0 %', $trends->eq(0)->text());
        self::assertStringContainsString('↘ Baisse de 50,0 %', $trends->eq(1)->text());
        self::assertStringContainsString('↘ Baisse de 5,0 %', $trends->eq(2)->text());
        self::assertStringContainsString('= Stable 0,0 %', $trends->eq(3)->text());

        self::assertCount(0, $page->filter('.market-series'));
        $url = $page->selectLink('Afficher les cours détaillés')->link()->getUri();
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('details.market-history[open]'));
        self::assertSame($trends->each(static fn ($cell) => $cell->text()), $page->filter('.market-trend')->each(static fn ($cell) => $cell->text()));
        $fragment = $this->client->request('GET', $url, server: ['HTTP_X_GENESIS_HISTORY' => '1']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Genesis-Membership', (string) $admin->currentPlayerUniverse->id);
        self::assertCount(0, $fragment->filter('#market-prices'));
        self::assertCount(8, $fragment->filter('svg'));
        self::assertSame($page->filter('.market-series')->each(static fn ($row) => $row->html()), $fragment->filter('.market-series')->each(static fn ($row) => $row->html()));
        $this->client->request('GET', '/bourse?historique=1&participation=0', server: ['HTTP_X_GENESIS_HISTORY' => '1']);
        self::assertResponseStatusCodeSame(404);
        $metal = $page->filter('.market-series[data-resource="metal"]');
        $rows = $metal->filter('tbody tr');
        self::assertCount(30, $rows);
        self::assertSame('3,0000', $rows->eq(0)->filter('td')->eq(1)->text());
        self::assertSame('7,0000', $rows->eq(1)->filter('td')->eq(1)->text());
        self::assertSame('Aucune vente enregistrée', $rows->eq(2)->filter('td')->eq(1)->text());
        self::assertSame('Indisponible', $rows->eq(8)->filter('td')->first()->text());
        self::assertSame('2,0000', $rows->eq(29)->filter('td')->first()->text());
        self::assertSame('Aucune vente enregistrée', $rows->eq(29)->filter('td')->eq(1)->text());
        self::assertStringContainsString('19:40', $rows->first()->filter('time')->text());
        self::assertStringContainsString('20:40', $rows->last()->filter('time')->text());

        $admin = $this->em->find(Player::class, $admin->id);
        $world = $this->em->find(Universe::class, $world->id);
        $station->configure($admin, $world, false, $targets);
        $this->client->request('GET', $url, server: ['HTTP_X_GENESIS_HISTORY' => '1']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testHistoryTreatsTheExact24HourBoundaryLikeThePublishedCharts(): void
    {
        [$player] = $this->fixture('HistoryBoundary', true);
        $member = $player->currentPlayerUniverse;
        $station = self::getContainer()->get(WeeklyMerchantDelivery::class);
        $targets = $this->targets();
        $station->configure($player, $member->universe, true, $targets);
        $this->clock->sleep(86400);
        $station->configure($player, $member->universe, false, $targets);
        $this->clock->sleep(1);
        $station->configure($player, $member->universe, true, $targets);
        $this->clock->sleep(86399);
        $this->client->loginUser($player);
        foreach (['—', '='] as $label) {
            $page = $this->client->request('GET', '/bourse');
            $compact = $page->filter('.market-trend')->each(static fn ($cell) => $cell->text());
            self::assertCount(4, $compact);
            self::assertStringContainsString($label, $compact[0]);
            $details = $this->client->click($page->selectLink('Afficher les cours détaillés')->link());
            self::assertSame($compact, $details->filter('.market-trend')->each(static fn ($cell) => $cell->text()));
            $this->clock->sleep(1);
        }
    }

    public function testInsufficientListingCreditsLeaveGoodsAndOrdersIntact(): void
    {
        [$seller] = $this->fixture('MarketListingRefused');
        $member = $seller->currentPlayerUniverse;
        self::getContainer()->get(WeeklyMerchantDelivery::class)->configure($seller, $member->universe, true, $this->targets());
        $this->fundMarketAccount($member, 699, 100);
        $db = $this->em->getConnection();
        try {
            self::getContainer()->get(PlayerMarket::class)->order($member, bin2hex(random_bytes(16)), 'list', 'metal', 100, '3.50', 0);
            self::fail('Le paiement des frais doit précéder la publication.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('crédits', $error->getMessage());
        }
        self::assertSame(699, (int) $db->fetchOne('SELECT cents FROM market_account WHERE membership_id = ?', [$member->id]));
        self::assertSame(100, json_decode($db->fetchOne('SELECT goods FROM market_account WHERE membership_id = ?', [$member->id]), true)['metal']);
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM market_offer'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('forbiddenOrders')]
    public function testOfferOwnershipAndUniverseAreChecked(string $action, bool $foreignUniverse): void
    {
        [$seller] = $this->fixture('OrderSeller');
        [$other] = $this->fixture('OrderVisitor');
        $member = $seller->currentPlayerUniverse;
        $stations = self::getContainer()->get(WeeklyMerchantDelivery::class);
        $stations->configure($seller, $member->universe, true, $this->targets());
        $this->fundMarketAccount($member, 100, 5);
        $players = self::getContainer()->get(PlayerMarket::class);
        $players->order($member, bin2hex(random_bytes(16)), 'list', 'metal', 5, '2.00', 0);
        $markets = self::getContainer()->get(ResourceMarketRepository::class);
        $offer = $markets->offers($member, 'metal', 1)[0];
        if ($foreignUniverse) {
            $world = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'turbo-1']);
            $world->startsAt = $world->endsAt = null;
            $this->em->flush();
            self::getContainer()->get(UniverseService::class)->select($other, $world->id);
            $stations->configure($other, $world, true, $this->targets());
            self::assertSame([], $markets->offers($other->currentPlayerUniverse, 'metal', 1));
        }
        $visitor = $other->currentPlayerUniverse;
        $this->fundMarketAccount($visitor, 1000);
        $db = $this->em->getConnection();
        try {
            $players->order($visitor, bin2hex(random_bytes(16)), $action, 'metal', 1, '', $offer->id);
            self::fail('L’ordre aurait dû être refusé.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('indisponible', $error->getMessage());
        }
        self::assertSame(5, (int) $db->fetchOne('SELECT remaining FROM market_offer WHERE id = ?', [$offer->id]));
        self::assertSame(1000, (int) $db->fetchOne('SELECT cents FROM market_account WHERE membership_id = ?', [$visitor->id]));
    }

    public static function forbiddenOrders(): array
    {
        return [['cancel', false], ['purchase', true]];
    }

    private function fundMarketAccount(PlayerUniverse $member, int $cents, int $metal = 0): MarketAccount
    {
        $account = new MarketAccount();
        $account->membership = $member;
        $account->cents = $cents;
        $account->goods = ['metal' => $metal];
        $this->em->persist($account);
        $this->em->flush();
        return $account;
    }

    private function targets(): array
    {
        return array_fill_keys(array_keys(MarketPricing::WEIGHTS), 50_000);
    }

    private function fixture(string $name, bool $admin = false): array
    {
        $registration = new RegistrationData();
        $registration->username = $name;
        $registration->email = strtolower($name).'@example.test';
        $registration->plainPassword = bin2hex(random_bytes(16)).'Aa!';
        $player = self::getContainer()->get(RegistrationService::class)->register($registration);
        if ($admin) {
            $player->roles = ['ROLE_ADMIN'];
            $this->em->flush();
        }
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        self::getContainer()->get(UniverseService::class)->select($player, $universe->id);
        $member = $player->currentPlayerUniverse;
        $planet = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $member]);
        $idle = new Fleet();
        $idle->playerUniverse = $member;
        $idle->homePlanet = $planet;
        $this->em->persist($idle);
        $ship = new FleetShip();
        $ship->fleet = $idle;
        $ship->slug = 'transport';
        $ship->quantity = 2;
        $this->em->persist($ship);
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $planet]) as $resource) {
            if (in_array($resource->resourceType, ['metal', 'hydrogen'], true)) {
                $resource->currentStock = 10000;
            } elseif ($resource->resourceType === 'nano') {
                $resource->currentStock = 1000;
            }
            $resource->lastUpdatedAt = $this->clock->now();
        }
        $this->em->flush();

        return [$player, $planet, $ship];
    }

    private function stock(int $planet, string $resource): float
    {
        return (float) $this->em->getConnection()->fetchOne('SELECT current_stock FROM planet_resource WHERE planet_id = ? AND resource_type = ?', [$planet, $resource]);
    }

    /** Le relais public doit vraiment produire le message dans le transport async livré. */
    private function relay(int $tradeId): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        $transport->reset();
        self::getContainer()->get(OutboxRelay::class)->run();
        $messages = array_filter($transport->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof MarketConvoyDue
            && $envelope->getMessage()->tradeId === $tradeId);
        self::assertCount(1, $messages);
        $envelope = reset($messages);
        return ['message' => $envelope->getMessage(), 'delay' => $envelope->last(DelayStamp::class)->getDelay()];
    }
}
