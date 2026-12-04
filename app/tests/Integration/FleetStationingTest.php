<?php
namespace App\Tests\Integration;

use App\Entity\{Fleet,FleetFuelExpense,FleetShip,Notification,Planet,PlanetResource,Player,PlayerBoost,PlayerDiscovery,Universe};
use App\Message\FleetArrived;
use App\MessageHandler\FleetArrivedHandler;
use App\Service\Colony\ResourceService;
use App\Service\Boost\{TimedBoostEffects, TimedBoostUseService};
use App\Service\Fleet\{FleetHold,FleetRecallService,FleetService,FleetStationing};
use App\Service\Notification\OutboxRelay;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter,UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class FleetStationingTest extends WebTestCase
{
    private $client;
    private EntityManagerInterface $em;
    private MockClock $clock;
    private Player $player;
    private Player $peer;
    private Planet $home;
    private Planet $target;
    private Planet $fallback;
    private Fleet $idle;

    protected function setUp(): void
    {
        $this->client=self::createClient([],['HTTP_HOST'=>'genesis-reborn.localhost']);$this->client->disableReboot();
        $this->em=self::getContainer()->get(EntityManagerInterface::class);$params=$this->em->getConnection()->getParams();
        if(($params['host']??'')!=='database-test' || ($params['dbname']??'')!=='genesis_v2_test') throw new \RuntimeException('Base non isolée.');
        $tool=new SchemaTool($this->em);$metadata=$this->em->getMetadataFactory()->getAllMetadata();$tool->dropSchema($metadata);$tool->createSchema($metadata);
        self::getContainer()->get(UniverseImporter::class)->import();$this->clock=new MockClock('2026-11-14T12:00:00Z');self::getContainer()->set('clock',$this->clock);
        $this->player=$this->player('StationOwner');$this->peer=$this->player('StationPeer');$m=$this->player->currentPlayerUniverse;
        $this->home=$this->em->getRepository(Planet::class)->findOneBy(['owner'=>$m]);
        $others=array_values(array_filter($this->em->getRepository(Planet::class)->findBy(['solarSystem'=>$this->home->solarSystem],['position'=>'ASC']),fn($planet)=>$planet->id!==$this->home->id));
        $this->target=$others[0];$this->fallback=$others[1];
        foreach([$this->target,$this->fallback] as $planet) {$planet->owner=$m;$planet->npcPlanet=false;self::getContainer()->get(ResourceService::class)->initialize($planet);}
        $this->idle=$this->em->getRepository(Fleet::class)->findOneBy(['homePlanet'=>$this->home,'playerUniverse'=>$m,'status'=>'idle'])??new Fleet();
        $this->idle->homePlanet=$this->home;$this->idle->playerUniverse=$m;$this->em->persist($this->idle);
        $ship=new FleetShip();$ship->fleet=$this->idle;$ship->slug='transport';$ship->quantity=4;$this->em->persist($ship);
        $this->em->flush();$this->client->loginUser($this->player);
    }

    private function player(string $name): Player
    {
        $data=new RegistrationData();$data->email=strtolower($name).'@example.test';$data->username=$name;$data->plainPassword=bin2hex(random_bytes(16)).'aA1!';
        $player=self::getContainer()->get(RegistrationService::class)->register($data);
        $universe=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'omega-1']);self::getContainer()->get(UniverseService::class)->select($player,$universe->id);return $player;
    }

    private function send(array $cargo=[]): Fleet
    {
        self::getContainer()->get(FleetService::class)->send($this->player->currentPlayerUniverse,$this->home,'station',$this->target->id,['transport'=>2],1,$cargo,str_repeat('a',32));
        return $this->em->getRepository(Fleet::class)->findOneBy(['playerUniverse'=>$this->player->currentPlayerUniverse,'status'=>'traveling']);
    }
    private function arrive(Fleet $fleet): void
    {
        $this->clock->sleep(max(0,$fleet->arrivalAt->getTimestamp()-$this->clock->now()->getTimestamp())+1);
        self::getContainer()->get(FleetService::class)->arrive($fleet->id,$fleet->dispatchToken);
    }
    private function stock(Planet $planet): ?Fleet {return $this->em->getRepository(Fleet::class)->findOneBy(['homePlanet'=>$planet,'playerUniverse'=>$this->player->currentPlayerUniverse,'status'=>'idle']);}

    public function testTimedCivilFuelQuoteAndArrivalKeepTheDepartureRate(): void
    {
        $membership = $this->player->currentPlayerUniverse;
        $fleets = self::getContainer()->get(FleetService::class);
        $preview = fn (): array => $fleets->preview($membership, $this->home, 'station', $this->target->id, ['transport' => 2], 1);
        $baseline = $preview();
        $this->activateTimedBoost(TimedBoostEffects::CIVIL_FUEL);
        $discount = $preview();
        self::assertEqualsWithDelta($baseline['total_fuel'] * 0.8, $discount['total_fuel'], 1e-8);
        self::assertSame($baseline['seconds'], $discount['seconds']);
        $fleet = $this->send();
        self::assertEqualsWithDelta($discount['total_fuel'], $fleet->reservedFuel, 1e-8);
        $this->clock->sleep(TimedBoostEffects::ACTIVE_SECONDS);
        self::assertEqualsWithDelta($baseline['total_fuel'], $preview()['total_fuel'], 1e-8);
        $this->arrive($fleet);
        self::assertEqualsWithDelta(0, $this->stock($this->target)->storedFuel, 1e-8);
    }

    public function testTimedCivilFreightIsLoadedAndUnloadedWithoutAffectingFuel(): void
    {
        $membership = $this->player->currentPlayerUniverse;
        $fleets = self::getContainer()->get(FleetService::class);
        $preview = fn (): array => $fleets->preview($membership, $this->home, 'station', $this->target->id, ['transport' => 2], 1);
        $baseline = $preview();
        $this->activateTimedBoost(TimedBoostEffects::CIVIL_FREIGHT);
        $larger = $preview();
        self::assertEqualsWithDelta($baseline['total_fuel'], $larger['total_fuel'], 1e-8);
        self::assertEqualsWithDelta($baseline['cargo_capacity'] * 1.2, $larger['cargo_capacity'], 1e-8);
        $amount = (int) floor($baseline['freight_capacity']) + 1;
        $stock = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $this->home, 'resourceType' => 'metal']);
        $stock->currentStock = $amount + 10;
        $targetStock = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $this->target, 'resourceType' => 'metal']);
        $targetStock->currentStock = 1e8;
        $this->em->flush();
        $fleet = $this->send(['metal' => $amount]);
        self::assertSame($amount, (int) $fleet->cargo['metal']);
        $this->clock->sleep(TimedBoostEffects::ACTIVE_SECONDS);
        $this->arrive($fleet);
        $full = $this->stock($this->target);
        // La colonie cible et sa soute à quai conservent la totalité après l’expiration.
        self::assertSame($amount, (int) $full->cargo['metal']);
    }

    private function activateTimedBoost(string $effect): void
    {
        $item = new PlayerBoost();
        $item->playerUniverse = $this->player->currentPlayerUniverse;
        $item->sourceType = 'daily_reward';
        $item->sourceKey = 'fixture-'.$effect;
        $item->kind = TimedBoostEffects::KIND;
        $item->payload = ['effect' => $effect];
        $item->earnedAt = $this->clock->now();
        $this->em->persist($item);
        $this->em->flush();
        self::getContainer()->get(TimedBoostUseService::class)->activate($item->playerUniverse, $item->id, str_repeat('f', 32));
    }

    public function testArrivalMovesBaseOnceAndKeepsOnlyFreightOverflow(): void
    {
        $fleet=$this->send(['metal'=>100,'hydrogen'=>50]);$token=$fleet->dispatchToken;
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$this->target]) as $row) {$row->currentStock=1e8;$row->lastUpdatedAt=$this->clock->now();}
        $this->em->flush();self::assertNull($this->stock($this->target));$this->arrive($fleet);
        self::assertSame('completed',$fleet->status);self::assertNull($fleet->arrivalAt);$idle=$this->stock($this->target);
        self::assertNotNull($idle);self::assertEqualsWithDelta(0,$idle->storedFuel,1e-8);
        self::assertEqualsWithDelta(100,$idle->cargo['metal'],1e-8);self::assertEqualsWithDelta(50,$idle->cargo['hydrogen'],1e-8);
        self::assertSame(2,$this->em->getRepository(FleetShip::class)->findOneBy(['fleet'=>$idle,'slug'=>'transport'])->quantity);
        self::getContainer()->get(FleetService::class)->arrive($fleet->id,$token);
        self::assertEqualsWithDelta(0,$idle->storedFuel,1e-8);self::assertSame(4,(int)$this->em->getConnection()->fetchOne('SELECT SUM(quantity) FROM fleet_ship'));
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM transport_report'));
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM player_boost'));
    }

    public function testWorkerInstallsAtDeadlineWhenSilosAreFullAndKeepsFreightAtDock(): void
    {
        $container = self::getContainer();
        $destination = $this->target;
        $idle = new Fleet();
        $idle->homePlanet = $destination;
        $idle->playerUniverse = $this->player->currentPlayerUniverse;
        $idle->cargo = ['metal' => 25];
        $ship = new FleetShip();
        $ship->fleet = $idle;
        $ship->slug = 'transport';
        $ship->quantity = 1;
        $this->em->persist($idle);
        $this->em->persist($ship);
        $this->em->flush();

        $flight = $this->send(['metal' => 100, 'nano' => 75, 'hydrogen' => 50]);
        $fleetId = $flight->id;
        $idleId = $idle->id;
        $token = $flight->dispatchToken;
        $arrivalAt = $flight->arrivalAt;
        $arrivalDelay = $arrivalAt->getTimestamp() - $this->clock->now()->getTimestamp();
        $capacities = $container->get(ResourceService::class)->snapshot($destination);
        $stocks = [];
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $destination]) as $resource) {
            $resource->lastUpdatedAt = $arrivalAt;
            $slug = $resource->resourceType;
            if (!in_array($slug, ['metal', 'nano', 'hydrogen'], true)) {
                continue;
            }
            // Le dépôt est rempli entre le départ et l’arrivée, pas seulement au moment du devis.
            $resource->currentStock = $capacities[$slug]['capacity'] - ($slug === 'nano' ? 30 : 0);
            $stocks[$slug] = $resource->id;
        }
        $this->em->flush();

        $container->get(OutboxRelay::class)->run();
        $messages = array_filter(
            array_map(static fn ($envelope) => $envelope->getMessage(), $container->get('messenger.transport.async')->getSent()),
            static fn ($message): bool => $message instanceof FleetArrived && $message->fleetId === $fleetId,
        );
        self::assertCount(1, $messages);
        $message = reset($messages);
        self::assertSame($token, $message->dispatchToken);
        $handler = $container->get(FleetArrivedHandler::class);
        $handler($message);
        self::assertSame('traveling', $this->em->find(Fleet::class, $fleetId)->status);
        $this->clock->sleep($arrivalDelay);
        $handler($message);
        $this->em->clear();
        $handler($message);
        $this->em->clear();

        self::assertSame('completed', $this->em->find(Fleet::class, $fleetId)->status);
        $idle = $this->em->find(Fleet::class, $idleId);
        self::assertSame(3, $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $idle, 'slug' => 'transport'])->quantity);
        self::assertEqualsWithDelta(125, $idle->cargo['metal'], 1e-8);
        self::assertEqualsWithDelta(45, $idle->cargo['nano'], 1e-8);
        self::assertEqualsWithDelta(50, $idle->cargo['hydrogen'], 1e-8);
        self::assertEqualsWithDelta(0, $idle->storedFuel, 1e-8);
        foreach ($stocks as $slug => $id) {
            self::assertEqualsWithDelta($capacities[$slug]['capacity'], $this->em->find(PlanetResource::class, $id)->currentStock, 1e-8);
        }
        self::assertSame(1, $this->em->getRepository(FleetFuelExpense::class)->count(['fleetId' => $fleetId]));
        $notices = $this->em->getRepository(Notification::class)->findBy(['recipient' => $idle->playerUniverse]);
        $arrivals = array_values(array_filter($notices, static fn (Notification $notice): bool =>
            str_starts_with($notice->message, 'Votre flotte est désormais basée')));
        self::assertCount(1, $arrivals);
        self::assertStringContainsString('Le surplus est conservé dans « Fret à quai »', $arrivals[0]->message);
        self::assertStringNotContainsString('réserve', $arrivals[0]->message);
    }

    public function testLegacyFuelCannotReducePlanetaryDepartureCost(): void
    {
        $this->idle->storedFuel=10;$this->em->flush();$service=self::getContainer()->get(FleetService::class);
        $q=$service->quote($this->player->currentPlayerUniverse,$this->home,'station',$this->target->id,['transport'=>2],1);
        self::assertEqualsWithDelta(0,$q['stored_fuel_used'],1e-8);
        self::assertEqualsWithDelta($q['total_fuel'],$q['planet_fuel'],1e-8);
        $fleet=$this->send();self::assertEqualsWithDelta($q['total_fuel'],$fleet->cargo['hydrogen'],1e-8);
        self::assertEqualsWithDelta(0,$this->idle->storedFuel,1e-8);
    }

    public function testStationedFleetPaysAgainOnItsNewColony(): void
    {
        $member = $this->player->currentPlayerUniverse;
        $fleets = self::getContainer()->get(FleetService::class);
        $stock = $this->em->getRepository(PlanetResource::class)->findOneBy([
            'planet' => $this->target, 'resourceType' => 'hydrogen',
        ]);
        $stock->currentStock = 100;
        $this->em->flush();
        $fleet = $this->send(['hydrogen' => 50]);
        $this->arrive($fleet);
        self::assertEqualsWithDelta(150, $stock->currentStock, 1e-8);
        $notices = $this->em->getRepository(Notification::class)->findBy(['recipient' => $member]);
        self::assertContains('Votre flotte est désormais basée sur '.$this->target->name.'.', array_map(
            static fn (Notification $notice): string => $notice->message,
            $notices,
        ));
        $composition = ['transport' => 2];
        $quote = $fleets->preview($member, $this->target, 'station', $this->home->id, $composition, 1);
        $before = $stock->currentStock;
        self::assertGreaterThan(0, $quote['total_fuel']);
        self::assertSame($quote['total_fuel'], $quote['planet_fuel']);
        $fleets->send($member, $this->target, 'station', $this->home->id, $composition, 1, [], str_repeat('d',32));
        self::assertEqualsWithDelta($before - $quote['total_fuel'], $stock->currentStock, 1e-8);
    }

    public function testArrivalRoundingCannotCreateOnboardFuel(): void
    {
        $fleet=$this->send();$hydrogen=$fleet->cargo['hydrogen'];
        $fleet->reservedFuel=$hydrogen+5e-10;$this->em->flush();$this->arrive($fleet);
        self::assertSame('completed',$fleet->status);
        self::assertEqualsWithDelta(0,$this->stock($this->target)->storedFuel,1e-12);
    }

    public function testRepeatedWaitingMessagesCannotNotifyOrConsumeAgain(): void
    {
        $fleet=$this->send();$token=$fleet->dispatchToken;
        foreach([$this->home,$this->target,$this->fallback] as $planet) $planet->owner=$this->peer->currentPlayerUniverse;
        $this->em->flush();$this->arrive($fleet);$before=$fleet->cargo;$reserve=$fleet->reservedFuel;
        for($i=0;$i<3;$i++) self::getContainer()->get(FleetService::class)->arrive($fleet->id,$token);
        self::assertSame('station_waiting',$fleet->status);self::assertSame($before,$fleet->cargo);self::assertSame($reserve,$fleet->reservedFuel);
        $rows=self::getContainer()->get(\App\Service\Fleet\FleetVisibility::class)->forMap($this->player->currentPlayerUniverse,$this->target->solarSystem->galaxy)['flights'];
        self::assertCount(1,$rows);self::assertSame($fleet->id,$rows[0]['id']);self::assertSame('Stationnement en attente',$rows[0]['statusLabel']);
        self::assertNull($rows[0]['arrivalAt']);self::assertNotNull($rows[0]['ships']);
        $notices=$this->em->getRepository(\App\Entity\Notification::class)->findBy(['recipient'=>$this->player->currentPlayerUniverse]);
        self::assertCount(1,array_filter($notices,static fn($notice)=>str_starts_with($notice->message,'Stationnement en attente')));
    }

    public function testRecallPreservesUnusedReserveAndNeverInstallsAtOriginalDestination(): void
    {
        $fleet=$this->send(['hydrogen'=>30]);$this->clock->sleep(1);$service=self::getContainer()->get(FleetRecallService::class);$member=$this->player->currentPlayerUniverse;
        $q=$service->preview($member,$fleet);$original=$fleet->reservedFuel;
        $service->recall($member,$fleet->id,null,$q['version'],str_repeat('b',32));
        self::assertEqualsWithDelta($original-$q['spent_now'],$fleet->reservedFuel,1e-8);$this->arrive($fleet);
        self::assertNull($this->stock($this->target));self::assertSame('completed',$fleet->status);
        self::assertEqualsWithDelta(0,$this->idle->storedFuel,1e-8);
    }

    public function testLostTargetFallsBackToOriginalHomeAndRechecksOwnershipOnReturn(): void
    {
        $fleet=$this->send();$old=$fleet->dispatchToken;$this->target->owner=$this->peer->currentPlayerUniverse;$this->em->flush();$this->arrive($fleet);
        self::assertSame('returning',$fleet->status);self::assertSame($this->home->id,$fleet->returnPlanet->id);
        $this->home->owner=$this->peer->currentPlayerUniverse;$this->fallback->owner=$this->peer->currentPlayerUniverse;$this->em->flush();$this->arrive($fleet);
        self::assertSame('station_waiting',$fleet->status);self::assertNull($fleet->arrivalAt);
        $cargo=$fleet->cargo;self::getContainer()->get(FleetService::class)->arrive($fleet->id,$old);self::assertSame($cargo,$fleet->cargo);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fuelSnapshots')]
    public function testStationingFallbackKeepsItsOriginalFuelRates(bool $legacy): void
    {
        $universe=$this->player->currentPlayerUniverse->universe;$original=$universe->gameSettings;
        $settings=$original;$settings['catalog_overrides']['ships']['transport']=[
            'fuel_travel_system'=>.5,'fuel_travel_galaxy'=>2,'fuel_orbit'=>.3,
        ];
        $universe->gameSettings=$settings;$this->em->flush();$fleet=$this->send();
        $oneWay=$fleet->navigation['station']['leg_fuel'];
        if ($legacy) unset($fleet->navigation['fuel_profiles']);
        $universe->gameSettings=$original;$this->target->owner=$this->peer->currentPlayerUniverse;$this->em->flush();
        $this->arrive($fleet);
        self::assertSame('returning',$fleet->status);self::assertSame($this->home->id,$fleet->returnPlanet->id);
        self::assertEqualsWithDelta($oneWay,$fleet->navigation['station']['leg_fuel'],1e-8);
        self::assertEqualsWithDelta($oneWay,$fleet->reservedFuel,1e-8);
        $this->arrive($fleet);self::assertSame('completed',$fleet->status);
        self::assertEqualsWithDelta(0,$this->stock($this->home)->storedFuel,1e-8);
    }

    public static function fuelSnapshots(): array
    {
        return ['historical'=>[true],'frozen'=>[false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stationingDirections')]
    public function testNoHomeUsesShortestReachableOwnedColony(bool $reverse): void
    {
        $planets = $this->em->getRepository(Planet::class)->findBy(['solarSystem'=>$this->home->solarSystem], ['position'=>'ASC']);
        $first = $planets[0];
        $last = $planets[count($planets)-1];

        // Un départ et une arrivée aux extrémités rendent les deux replis atteignables,
        // même si le système tiré au sort contient des positions sans planète.
        $this->home = $reverse ? $last : $first;
        $this->idle->homePlanet = $this->home;
        $this->target = $reverse ? $first : $last;
        $refuges = array_values(array_filter($planets, fn(Planet $planet): bool => !in_array($planet->id, [$this->home->id, $this->target->id], true)));
        usort($refuges, fn(Planet $a, Planet $b): int => abs($a->position-$this->target->position) <=> abs($b->position-$this->target->position));
        $this->fallback = $refuges[0];
        $farther = $refuges[1];
        self::assertLessThan(abs($farther->position-$this->target->position), abs($this->fallback->position-$this->target->position));
        self::assertLessThanOrEqual(abs($this->home->position-$this->target->position), abs($farther->position-$this->target->position));

        // Garder uniquement les deux replis à comparer après la perte du départ et de la destination.
        foreach($planets as $planet) {
            $owned = in_array($planet->id, [$this->home->id, $this->target->id, $this->fallback->id, $farther->id], true);
            $planet->owner = $owned ? $this->player->currentPlayerUniverse : $this->peer->currentPlayerUniverse;
            if($owned) {
                $planet->npcPlanet = false;
                self::getContainer()->get(ResourceService::class)->initialize($planet);
            }
        }
        $this->em->flush();
        $fleet = $this->send();
        $this->home->owner = $this->peer->currentPlayerUniverse;
        $this->target->owner = $this->peer->currentPlayerUniverse;
        $this->em->flush();$this->arrive($fleet);
        self::assertSame('returning',$fleet->status);self::assertSame($this->fallback->id,$fleet->returnPlanet->id);$this->arrive($fleet);
        self::assertSame('completed',$fleet->status);self::assertNotNull($this->stock($this->fallback));
    }

    public static function stationingDirections(): array
    {
        return ['ascending'=>[false], 'descending'=>[true]];
    }

    private function wait(): Fleet
    {
        $fleet=$this->send(['hydrogen'=>100]);$this->home->owner=$this->peer->currentPlayerUniverse;$this->target->owner=$this->peer->currentPlayerUniverse;$this->fallback->owner=$this->peer->currentPlayerUniverse;
        $this->em->flush();$this->arrive($fleet);self::assertSame('station_waiting',$fleet->status);return $fleet;
    }

    public function testWaitingCanResumeOnceWithoutLosingOrUsingFreightFuel(): void
    {
        $fleet=$this->wait();$cargo=$fleet->cargo;
        $this->target->owner=$this->player->currentPlayerUniverse;$this->em->flush();$service=self::getContainer()->get(FleetStationing::class);$member=$this->player->currentPlayerUniverse;
        $q=$service->preview($member,$fleet->id,$this->target->id);self::assertSame(0,$q['seconds']);
        $service->resume($member,$fleet->id,$this->target->id,$q['version'],str_repeat('b',32));
        self::assertSame('completed',$fleet->status);self::assertEqualsWithDelta(0,$this->stock($this->target)->storedFuel,1e-8);
        $service->resume($member,$fleet->id,$this->target->id,$q['version'],str_repeat('b',32));
        self::assertEqualsWithDelta(0,$this->stock($this->target)->storedFuel,1e-8);
        self::assertGreaterThanOrEqual(100,$cargo['hydrogen']);
    }

    public function testManualUnloadingPreservesOverflowAndIsIdempotent(): void
    {
        $this->idle->storedFuel=100;$this->idle->cargo=['metal'=>500];$this->em->flush();$service=self::getContainer()->get(FleetHold::class);$member=$this->player->currentPlayerUniverse;
        $delivered=$service->unload($member,$this->home->id,'cargo',str_repeat('c',32));
        self::assertEqualsWithDelta(500,($delivered['metal']??0)+($this->idle->cargo['metal']??0),1e-8);
        self::assertSame([],$service->unload($member,$this->home->id,'cargo',str_repeat('c',32)));
    }

    public function testLegacyFuelCannotBeUnloaded(): void
    {
        $this->idle->storedFuel = 100;
        $this->em->flush();
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Déchargement invalide.');
        self::getContainer()->get(FleetHold::class)->unload(
            $this->player->currentPlayerUniverse, $this->home->id, 'fuel', str_repeat('b',32)
        );
    }

    public function testDepartureCannotStrandFreightWithoutShips(): void
    {
        $this->idle->cargo=['metal'=>1];$this->em->flush();$this->expectException(\DomainException::class);
        self::getContainer()->get(FleetService::class)->quote($this->player->currentPlayerUniverse,$this->home,'station',$this->target->id,['transport'=>4],1);
    }

    public function testOwnOrbitIsAutomaticallyAcceptedAndReturnsNormally(): void
    {
        $member=$this->player->currentPlayerUniverse;self::getContainer()->get(FleetService::class)->send($member,$this->home,'orbit',$this->target->id,['transport'=>1],1,[],str_repeat('a',32),1);
        $fleet=$this->em->getRepository(Fleet::class)->findOneBy(['status'=>'traveling']);$this->arrive($fleet);self::assertSame('orbiting',$fleet->status);
        $this->arrive($fleet);self::assertSame('returning',$fleet->status);$this->arrive($fleet);self::assertSame('completed',$fleet->status);
    }

    public function testWaitingPageSurvivesLostOriginAndIsPrivateAndCsrfProtected(): void
    {
        $fleet=$this->wait();$url='/flottes/'.$fleet->id.'/reprendre';$this->client->request('GET','/flottes/quai');self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="'.$url.'"]');$this->client->request('GET',$url);self::assertResponseIsSuccessful();
        $this->client->request('POST',$url,['_token'=>'invalid']);self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->peer);$this->client->request('GET',$url);self::assertResponseStatusCodeSame(404);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('resumeRefusals')]
    public function testResumeRefusalsLeaveFleetResourcesAndReceiptsUntouched(string $scenario): void
    {
        $fleet=$this->wait();$member=$this->player->currentPlayerUniverse;$target=$this->home;
        $target->owner=$member;
        if($scenario==='foreign_owner') $target->owner=$this->peer->currentPlayerUniverse;
        if($scenario==='foreign_member') $member=$this->peer->currentPlayerUniverse;
        if($scenario==='fuel') {$fleet->cargo['hydrogen']=100;$fleet->reservedFuel=0;}
        if($scenario==='unexplored') foreach($this->em->getRepository(PlayerDiscovery::class)->findBy(['playerUniverse'=>$member,'solarSystem'=>$target->solarSystem]) as $row) $this->em->remove($row);
        if($scenario==='universe') {
            $universe=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'turbo-1']);
            self::getContainer()->get(UniverseService::class)->select($this->peer,$universe->id);$member=$this->peer->currentPlayerUniverse;
        }
        if($scenario==='locked') $member->player->lockedAt=$this->clock->now();
        $this->em->flush();$connection=$this->em->getConnection();
        $before=$connection->fetchAssociative('SELECT status,cargo,reserved_fuel,dispatch_token,navigation FROM fleet WHERE id=?',[$fleet->id]);
        $stocks=$connection->fetchAllAssociative('SELECT planet_id,resource_type,current_stock FROM planet_resource ORDER BY planet_id,resource_type');
        $service=self::getContainer()->get(FleetStationing::class);
        $this->expectException(\DomainException::class);
        try {$service->resume($member,$fleet->id,$target->id,'obsolete',str_repeat('c',32));}
        finally {
            self::assertSame($before,$connection->fetchAssociative('SELECT status,cargo,reserved_fuel,dispatch_token,navigation FROM fleet WHERE id=?',[$fleet->id]));
            self::assertSame($stocks,$connection->fetchAllAssociative('SELECT planet_id,resource_type,current_stock FROM planet_resource ORDER BY planet_id,resource_type'));
            self::assertSame(0,(int)$connection->fetchOne('SELECT COUNT(*) FROM action_receipt WHERE request_key=?',[str_repeat('c',32)]));
        }
    }

    public static function resumeRefusals(): array {return array_map(static fn($scenario)=>[$scenario],['foreign_owner','foreign_member','universe','unexplored','fuel','locked','version']);}

    public function testForeignUnloadingNeverMovesResourceStocks(): void
    {
        $this->idle->storedFuel=100;$this->em->flush();$connection=$this->em->getConnection();
        $before=$connection->fetchAllAssociative('SELECT resource_type,current_stock FROM planet_resource WHERE planet_id=?',[$this->home->id]);
        $this->expectException(\DomainException::class);
        try {self::getContainer()->get(FleetHold::class)->unload($this->peer->currentPlayerUniverse,$this->home->id,'fuel',str_repeat('b',32));}
        finally {
            self::assertSame($before,$connection->fetchAllAssociative('SELECT resource_type,current_stock FROM planet_resource WHERE planet_id=?',[$this->home->id]));
            self::assertEqualsWithDelta(100,(float)$connection->fetchOne('SELECT stored_fuel FROM fleet WHERE id=?',[$this->idle->id]),1e-8);
        }
    }
}
