<?php
namespace App\Tests\Integration;
use App\Entity\{Player,PlayerUniverse,Universe,Planet,QueueItem,PlanetBuilding,PlanetResource,OutboxMessage,PlayerTechnology,Fleet,FleetShip,PlanetDefense,Notification};
use App\Service\Universe\{UniverseImporter,UniverseService,UniverseLifecycleService};
use App\Service\Notification\OutboxRelay;
use App\Message\{QueueItemFinished, UniverseClosureDue};
use App\MessageHandler\UniverseClosureDueHandler;
use App\Service\Player\RegistrationService;
use App\Service\Player\LeaderboardService;
use App\Service\Catalog\GameCatalog;
use App\Service\Queue\QueueService;
use App\Service\Colony\ResourceService;
use App\Validator\DTO\RegistrationData;
use App\Entity\LeaderboardSnapshot;
use Doctrine\ORM\{EntityManagerInterface, Events, Event\OnFlushEventArgs};
use PHPUnit\Framework\Attributes\DataProvider;
use App\Service\Fleet\EspionageMissionRandom;
use App\Tests\Support\FixedEspionageRandom;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\{Envelope, MessageBusInterface, Worker};
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
final class GamePersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    protected function setUp(): void
    {
        self::bootKernel();$this->em=self::getContainer()->get(EntityManagerInterface::class);
        $params=$this->em->getConnection()->getParams();
        if(($params['host']??'')!=='database-test' || ($params['dbname']??'')!=='genesis_v2_test') throw new \RuntimeException('Base de test non isolée : test refusé.');
        $tool=new SchemaTool($this->em);$meta=$this->em->getMetadataFactory()->getAllMetadata();$tool->dropSchema($meta);$tool->createSchema($meta);
        self::getContainer()->get(UniverseImporter::class)->import();
    }
    private function player(string $name='Commandant'): Player
    {
        $d=new RegistrationData();$d->email=strtolower($name).'@example.test';$d->username=$name;$d->plainPassword='A-test-password-2026';
        return self::getContainer()->get(RegistrationService::class)->register($d);
    }
    private function join(Player $p,string $slug='turbo-1'): Planet
    {
        $u=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>$slug]);self::getContainer()->get(UniverseService::class)->select($p,$u->id);
        return $this->em->getRepository(Planet::class)->findOneBy(['owner'=>$p->currentPlayerUniverse]);
    }
    public function testImportIsIdempotentAndPreservesOwnership(): void
    {
        $p=$this->player();$planet=$this->join($p);$count=$this->em->getRepository(Planet::class)->count();
        self::assertSame(0,self::getContainer()->get(UniverseImporter::class)->import());
        self::assertSame($count,$this->em->getRepository(Planet::class)->count());self::assertSame($p->currentPlayerUniverse->id,$planet->owner->id);
    }
    public function testTemporaryUniverseClosesAsynchronouslyAndKeepsItsState(): void
    {
        $clock = $this->clock();
        $player = $this->player();
        $planet = $this->join($player);
        $membershipId = $player->currentPlayerUniverse->id;
        $universeId = $player->currentPlayerUniverse->universe->id;
        $planetId = $planet->id;
        $stock = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $planet, 'resourceType' => 'metal'])->currentStock;
        $lifecycle = self::getContainer()->get(UniverseLifecycleService::class);
        $relay = self::getContainer()->get(OutboxRelay::class);
        $transport = self::getContainer()->get('messenger.transport.async');
        $handler = self::getContainer()->get(UniverseClosureDueHandler::class);
        $pending = fn () => $this->em->getRepository(OutboxMessage::class)->findOneBy(['kind' => 'universe', 'targetId' => $universeId]);

        $longDate = $clock->now()->modify('+1 year');
        $lifecycle->setEndDate($universeId, $longDate);
        self::assertNotNull($pending());
        self::assertSame(0, $relay->run());
        self::assertSame([], $transport->getSent());
        self::assertNotNull($pending());

        // Simuler un ancien message déjà publié et reçu après annulation.
        $stale = new UniverseClosureDue($universeId, UniverseLifecycleService::closureToken($universeId, $longDate));
        $lifecycle->setEndDate($universeId, null);
        $handler($stale);
        self::assertNull($pending());
        $open = $this->em->find(Universe::class, $universeId);
        self::assertNull($open->endsAt);
        self::assertSame('active', $open->status);

        $lifecycle->setEndDate($universeId, $clock->now()->modify('+1 hour'));
        $clock->sleep(3600);
        $handler($stale);
        self::assertSame('active', $this->em->find(Universe::class, $universeId)->status);
        self::assertSame(1, $relay->run());
        $sent = $transport->getSent();
        self::assertCount(1, $sent);
        $due = $sent[0]->getMessage();
        self::assertInstanceOf(UniverseClosureDue::class, $due);
        $handler($due);
        $handler($due);
        $this->em->clear();

        $closed = $this->em->find(Universe::class, $universeId);
        self::assertSame('closed', $closed->status);
        $preserved = $this->em->find(Planet::class, $planetId);
        self::assertSame($membershipId, $preserved->owner->id);
        self::assertEqualsWithDelta($stock, $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $preserved, 'resourceType' => 'metal'])->currentStock, .000001);
    }
    public function testElectricityIsPaidOnceAndCancellationPreviewMatchesDependentRefunds(): void
    {
        $clock=$this->clock();$player=$this->player('Electricity');$planet=$this->join($player);$member=$player->currentPlayerUniverse;
        $service=self::getContainer()->get(QueueService::class);
        $lab=new PlanetBuilding();$lab->planet=$planet;$lab->slug='lab';$lab->level=1;$this->em->persist($lab);$this->em->flush();
        $firstKey=str_repeat('c',32);$secondKey=str_repeat('d',32);
        $service->add($member,$planet,'technologies','engineering_foundations',1,$firstKey);
        $service->add($member,$planet,'technologies','engineering_foundations',1,$secondKey);
        $items=$this->em->getRepository(QueueItem::class)->findBy(['playerUniverse'=>$member,'queueType'=>'research'],['id'=>'ASC']);
        self::assertCount(2,$items);
        foreach($items as $item) self::assertSame(100*(int)ceil($item->durationSeconds/60),$item->paidCosts['electricity']);
        $electricity=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'electricity']);
        $paid=array_sum(array_map(fn($item)=>$item->paidCosts['electricity'],$items));
        self::assertEqualsWithDelta(10000-$paid,$electricity->currentStock,1e-7);
        $service->add($member,$planet,'technologies','engineering_foundations',1,$firstKey);
        self::assertEqualsWithDelta(10000-$paid,$electricity->currentStock,1e-7);
        $first=$items[0];$before=$first->paidCosts;
        $service->boost($member,$first->id,2,str_repeat('e',32));
        self::assertSame($before,$first->paidCosts);
        $preview=$service->cancellationPreview($member,$first->id);
        self::assertCount(2,$preview['rows']);
        self::assertEqualsWithDelta($paid*.25,array_sum(array_map(fn($row)=>$row['refund']['electricity'],$preview['rows'])),1e-7);
        $itemId=$first->id;
        $service->cancel($member,$itemId,str_repeat('f',32));
        self::assertEqualsWithDelta(10000-$paid*.75,$electricity->currentStock,1e-7);
        $service->cancel($member,$itemId,str_repeat('f',32));
        self::assertEqualsWithDelta(10000-$paid*.75,$electricity->currentStock,1e-7);
    }

    public function testElectricityIncreaseRefusesResearchWithoutSpendingOtherResources(): void
    {
        $this->clock();$player=$this->player('ElectricityLimit');$planet=$this->join($player,'omega-1');
        $lab=new PlanetBuilding();$lab->planet=$planet;$lab->slug='lab';$lab->level=1;$this->em->persist($lab);
        $electricity=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'electricity']);
        $electricity->currentStock=999;$this->em->flush();
        $metal=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal']);$before=$metal->currentStock;
        try {
            self::getContainer()->get(QueueService::class)->add($player->currentPlayerUniverse,$planet,'technologies','engineering_foundations',1,str_repeat('9',32));
            self::fail('Le coût de 1 000 E doit être refusé avec 999 E.');
        } catch(\DomainException $error) {
            self::assertStringContainsString('Ressources insuffisantes',$error->getMessage());
        }
        self::assertSame(0,$this->em->getRepository(QueueItem::class)->count());
        self::assertEqualsWithDelta($before,$metal->currentStock,1e-7);
        self::assertEqualsWithDelta(999,$electricity->currentStock,1e-7);
    }

    public function testCancellationPreviewRefusesAnotherEmpire(): void
    {
        [$clock,$player,$one,$two,$service]=$this->researchColonies();
        $service->add($player->currentPlayerUniverse,$one,'technologies','engineering_foundations',1,str_repeat('1',32));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy(['playerUniverse'=>$player->currentPlayerUniverse]);
        $other=$this->player('ForeignPreview');$this->join($other);
        $this->expectException(\DomainException::class);
        $service->cancellationPreview($other->currentPlayerUniverse,$item->id);
    }

    public function testQueuedLevelDependenciesCancellationAndDuplicateRequest(): void
    {
        $p=$this->player();$planet=$this->join($p);$s=self::getContainer()->get(QueueService::class);$m=$p->currentPlayerUniverse;
        $s->add($m,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        $stock=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal'])->currentStock;
        $s->add($m,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        self::assertSame(1,$this->em->getRepository(QueueItem::class)->count());
        self::assertSame($stock,$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal'])->currentStock);
        $s->add($m,$planet,'buildings','mine_metal',1,str_repeat('b',32));
        $s->add($m,$planet,'buildings','mine_nano',1,str_repeat('c',32));
        $items=$this->em->getRepository(QueueItem::class)->findBy([],['id'=>'ASC']);
        self::assertSame(2,$items[1]->itemLevel);self::assertSame($items[0],$items[1]->dependsOn);
        $s->cancel($m,$items[0]->id,str_repeat('d',32));
        $left=$this->em->getRepository(QueueItem::class)->findAll();self::assertCount(1,$left);self::assertSame('mine_nano',$left[0]->itemSlug);self::assertNotNull($left[0]->startedAt);
    }
    public function testCompletionIsIdempotentAndRejectsStaleOrEarlyMessages(): void
    {
        $p=$this->player();$planet=$this->join($p);$s=self::getContainer()->get(QueueService::class);
        $s->add($p->currentPlayerUniverse,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy([]);$id=$item->id;$token=$item->dispatchToken;
        $s->complete($id,'stale-token');$s->complete($id,$token);self::assertSame(1,$this->em->getRepository(QueueItem::class)->count());
        $item->startedAt=new \DateTimeImmutable('-1 hour');$this->em->flush();$s->complete($id,$token);$s->complete($id,$token);
        self::assertSame(0,$this->em->getRepository(QueueItem::class)->count());
        $b=$this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet'=>$planet,'slug'=>'mine_metal']);self::assertSame(1,$b->level);
        self::assertGreaterThan(0,$this->em->getRepository(OutboxMessage::class)->count());
    }
    public function testForeignPlanetRejectedBeforeResourceConsumption(): void
    {
        $a=$this->player('Alpha');$planet=$this->join($a);$b=$this->player('Beta');$this->join($b);
        $this->expectException(\DomainException::class);
        self::getContainer()->get(QueueService::class)->add($b->currentPlayerUniverse,$planet,'buildings','mine_metal',1,str_repeat('a',32));
    }
    public function testDirectQueueRequestCannotBuildLockedShip(): void
    {
        $player=$this->player();$planet=$this->join($player);$queue=self::getContainer()->get(QueueService::class);
        try {
            $queue->add($player->currentPlayerUniverse,$planet,'ships','cruiser',1,str_repeat('e',32));
            self::fail('Un vaisseau verrouillé ne doit pas pouvoir être commandé directement.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Déblocage initial',$exception->getMessage());
        }
        self::assertSame(0,$this->em->getRepository(QueueItem::class)->count());
    }
    public function testCrossUniverseOwnershipRejected(): void
    {
        $a=$this->player();$planet=$this->join($a,'omega-1');$this->join($a,'turbo-1');
        $this->expectException(\DomainException::class);
        self::getContainer()->get(QueueService::class)->add($a->currentPlayerUniverse,$planet,'buildings','mine_metal',1,str_repeat('a',32));
    }
    public function testInsufficientResourcesRollBackQueueAndReceipt(): void
    {
        $p=$this->player();$planet=$this->join($p);
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$planet]) as $r) { $r->currentStock=0;$r->productionRate=0; }$this->em->flush();
        try { self::getContainer()->get(QueueService::class)->add($p->currentPlayerUniverse,$planet,'buildings','lab',1,str_repeat('a',32));self::fail('Ressources insuffisantes attendues.'); }
        catch(\DomainException $e) { self::assertStringContainsString('Ressources insuffisantes',$e->getMessage()); }
        $connection=$this->em->getConnection();self::assertSame(0,(int)$connection->fetchOne('SELECT COUNT(*) FROM queue_item'));self::assertSame(0,(int)$connection->fetchOne('SELECT COUNT(*) FROM action_receipt'));
    }
    private function ships(Planet $planet,array $composition): \App\Entity\Fleet
    {
        $f=new \App\Entity\Fleet();$f->homePlanet=$planet;$f->playerUniverse=$planet->owner;$this->em->persist($f);
        foreach($composition as $slug=>$quantity) { $s=new \App\Entity\FleetShip();$s->fleet=$f;$s->slug=$slug;$s->quantity=$quantity;$this->em->persist($s); }
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$planet]) as $r) $r->productionRate=0;
        $this->em->flush();return $f;
    }
    private function land(\App\Entity\Fleet $fleet,\App\Service\Fleet\FleetService $service): void
    {
        // Même horloge que la mission : l'arrivée reste échue quelle que soit la date réelle.
        $fleet->arrivalAt=self::getContainer()->get('clock')->now()->modify('-1 second');$this->em->flush();$service->arrive($fleet->id,$fleet->dispatchToken);
    }
    public function testExplorationsAlreadyInFlightCompleteEvenAfterTheFirstDiscovery(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-11-02T00:00:00Z');
        self::getContainer()->set('clock', $clock);
        $player = $this->player();
        $origin = $this->join($player);
        $this->ships($origin, ['probe' => 2]);
        $membership = $player->currentPlayerUniverse;
        $discoveries = $this->em->getRepository(\App\Entity\PlayerDiscovery::class);
        $systems = $this->em->getRepository(\App\Entity\SolarSystem::class)->findBy(['galaxy' => $origin->solarSystem->galaxy], ['id' => 'ASC']);
        $system = array_values(array_filter($systems, fn ($system) => !$discoveries->count([
            'playerUniverse' => $membership, 'solarSystem' => $system,
        ])))[0];
        $fleets = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        foreach (['a', 'b'] as $receipt) {
            $fleets->send($membership, $origin, 'explore', $system->id, ['probe' => 1], .5, [], str_repeat($receipt, 32));
        }
        $traveling = $this->em->getRepository(\App\Entity\Fleet::class)->findBy(['status' => 'traveling'], ['id' => 'ASC']);
        self::assertCount(2, $traveling);
        $clock->sleep(max($traveling[0]->travelSeconds, $traveling[1]->travelSeconds) + 1);

        foreach ($traveling as $fleet) {
            $fleets->arrive($fleet->id, $fleet->dispatchToken);
            self::assertSame('completed', $fleet->status);
            self::assertEquals(1, $this->em->getConnection()->fetchOne("SELECT amount FROM achievement_progress WHERE player_id=? AND track='exploration'", [$player->id]));
            self::assertSame(1, $discoveries->count(['playerUniverse' => $membership, 'solarSystem' => $system]));
        }
        self::assertSame(1, $this->em->getRepository(\App\Entity\PlayerBoost::class)->count([
            'playerUniverse' => $membership, 'sourceType' => 'risk_mission',
        ]));
    }

    public function testSoloProbeReservesFuelAndDiscoversWholeSystemExactlyOnce(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-11-02T00:00:00Z');self::getContainer()->set('clock',$clock);
        $p=$this->player();$planet=$this->join($p);$this->ships($planet,['probe'=>1]);$m=$p->currentPlayerUniverse;
        $systems=$this->em->getRepository(\App\Entity\SolarSystem::class)->findBy(['galaxy'=>$planet->solarSystem->galaxy],['id'=>'ASC']);
        $unknownSystems=array_values(array_filter($systems,fn($system)=>!$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->count(['playerUniverse'=>$m,'solarSystem'=>$system])));
        self::assertNotEmpty($unknownSystems);$target=$unknownSystems[0];
        $eventService=self::getContainer()->get(\App\Service\Boost\BoostEventService::class);$eventService->tick();
        $service=self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $quote=$service->quote($m,$planet,'explore',$target->id,['probe'=>1],.5);
        self::assertLessThanOrEqual($quote['fuel_capacity'],$quote['total_fuel']);self::assertSame(0,$quote['cargo_capacity']);
        $hydrogen=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'hydrogen']);$before=$hydrogen->currentStock;
        $service->send($m,$planet,'explore',$target->id,['probe'=>1],.5,[],str_repeat('e',32));
        $service->send($m,$planet,'explore',$target->id,['probe'=>1],.5,[],str_repeat('e',32));
        self::assertEqualsWithDelta($before-$quote['total_fuel'],$hydrogen->currentStock,.000001);
        $fleet=$this->em->getRepository(\App\Entity\Fleet::class)->findOneBy(['status'=>'traveling']);$old=$fleet->dispatchToken;
        $arrival=$this->em->getRepository(OutboxMessage::class)->findOneBy(['kind'=>'fleet','targetId'=>$fleet->id,'token'=>$fleet->dispatchToken]);
        self::assertNotNull($arrival,'Le départ doit programmer son arrivée.');
        self::assertNotSame('',$fleet->dispatchToken);
        self::assertEquals($fleet->arrivalAt,$arrival->dueAt);
        $clock->sleep($fleet->travelSeconds + 1);$service->arrive($fleet->id,$fleet->dispatchToken);self::assertSame('completed',$fleet->status);
        $service->arrive($fleet->id,$old);
        self::assertSame(1,$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->count(['playerUniverse'=>$m,'solarSystem'=>$target]));
        self::assertSame(1,$this->em->getRepository(\App\Entity\PlayerBoost::class)->count(['playerUniverse'=>$m,'sourceType'=>'risk_mission']));
        $explorationEvent=$this->em->getRepository(\App\Entity\BoostEvent::class)->findOneBy(['universe'=>$m->universe,'templateKey'=>'exploration','status'=>'active']);
        self::assertSame(1,$this->em->getRepository(\App\Entity\BoostEventContribution::class)->count(['event'=>$explorationEvent,'playerUniverse'=>$m]));
        self::assertSame(0,$this->em->getRepository(\App\Entity\FleetShip::class)->findOneBy(['fleet'=>$fleet,'slug'=>'probe'])->quantity);
        self::assertNull($fleet->arrivalAt);
    }
    public function testTransportDeliversFreightWithoutSpendingReservedReturnFuelTwice(): void
    {
        $clock=new \Symfony\Component\Clock\MockClock('2026-11-16T00:00:00Z');self::getContainer()->set('clock',$clock);
        $p=$this->player();$origin=$this->join($p);$this->ships($origin,['transport'=>1]);$m=$p->currentPlayerUniverse;
        $target=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$origin->solarSystem,'owner'=>null]);$target->owner=$m;
        self::getContainer()->get(ResourceService::class)->initialize($target);$this->em->flush();
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$target]) as $r) $r->productionRate=0;$this->em->flush();
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$target]) as $r)$r->currentStock=1000;
        $this->em->flush();
        $resource=fn($planet,$slug)=>$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>$slug]);
        $targetMetal=$resource($target,'metal')->currentStock;$targetHydrogen=$resource($target,'hydrogen')->currentStock;
        $sourceHydrogen=$resource($origin,'hydrogen')->currentStock;
        self::getContainer()->get(\App\Service\Boost\BoostEventService::class)->tick();
        $service=self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $q=$service->quote($m,$origin,'transport',$target->id,['transport'=>1],.5,['metal'=>123,'hydrogen'=>67]);
        $service->send($m,$origin,'transport',$target->id,['transport'=>1],.5,['metal'=>123,'hydrogen'=>67],str_repeat('f',32));
        self::assertEqualsWithDelta($sourceHydrogen-$q['total_fuel']-67,$resource($origin,'hydrogen')->currentStock,.000001);
        $fleet=$this->em->getRepository(\App\Entity\Fleet::class)->findOneBy(['status'=>'traveling']);$old=$fleet->dispatchToken;
        $clock->sleep($fleet->travelSeconds + 1);$targetMetalBeforeArrival=self::getContainer()->get(ResourceService::class)->snapshot($target)['metal']['stock'];$targetHydrogenBeforeArrival=self::getContainer()->get(ResourceService::class)->snapshot($target)['hydrogen']['stock'];$service->arrive($fleet->id,$old);
        $transportEvent=$this->em->getRepository(\App\Entity\BoostEvent::class)->findOneBy(['universe'=>$m->universe,'templateKey'=>'transport','status'=>'active']);
        self::assertSame(1,$this->em->getRepository(\App\Entity\BoostEventContribution::class)->count(['event'=>$transportEvent,'playerUniverse'=>$m]));
        self::assertEqualsWithDelta($targetMetalBeforeArrival+123,$resource($target,'metal')->currentStock,.000001);
        self::assertEqualsWithDelta($targetHydrogenBeforeArrival+67,$resource($target,'hydrogen')->currentStock,.000001);
        self::assertEqualsWithDelta(190.0,$this->em->getRepository(\App\Entity\BoostEventContribution::class)->findOneBy(['event'=>$transportEvent,'playerUniverse'=>$m])->value,.000001);
        self::assertEqualsWithDelta($q['one_way_fuel'],$fleet->reservedFuel,.000001);
        self::assertEquals(190, $this->em->getConnection()->fetchOne("SELECT amount FROM achievement_progress WHERE player_id=? AND track='freight'", [$p->id]));
        $sourceBeforeLanding=self::getContainer()->get(ResourceService::class)->snapshot($origin)['hydrogen']['stock'];$returnHydrogen=max(0.0,($fleet->cargo['hydrogen']??0)-$fleet->reservedFuel);$this->land($fleet,$service);self::assertSame('completed',$fleet->status);
        self::assertEqualsWithDelta($sourceBeforeLanding+$returnHydrogen,$resource($origin,'hydrogen')->currentStock,.000001);
    }
    public function testExactSavedCompositionRejectsLostAvailabilityWithoutEffects(): void
    {
        $p=$this->player();$origin=$this->join($p);$idle=$this->ships($origin,['transport'=>2]);$m=$p->currentPlayerUniverse;
        $target=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$origin->solarSystem,'owner'=>null]);$target->owner=$m;
        self::getContainer()->get(ResourceService::class)->initialize($target);$this->em->flush();
        $before=$this->em->getConnection()->fetchAllAssociative('SELECT * FROM planet_resource ORDER BY id');
        try {
            self::getContainer()->get(\App\Service\Fleet\FleetService::class)->send($m,$origin,'transport',$target->id,['transport'=>3],.5,[],str_repeat('d',32),0,true);
            self::fail('Une composition périmée ne doit pas être réduite silencieusement.');
        } catch(\DomainException $e) {self::assertStringContainsString('plus disponible exactement',$e->getMessage());}
        self::assertSame($before,$this->em->getConnection()->fetchAllAssociative('SELECT * FROM planet_resource ORDER BY id'));
        self::assertSame(2,(int)$this->em->getConnection()->fetchOne('SELECT quantity FROM fleet_ship WHERE fleet_id=?',[$idle->id]));
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM fleet WHERE status='traveling'"));
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM action_receipt'));
    }
    public function testDedicatedFuelTankDoesNotProvideFreightCapacity(): void
    {
        $p=$this->player();$origin=$this->join($p);$this->ships($origin,['probe'=>1]);$m=$p->currentPlayerUniverse;
        $target=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$origin->solarSystem,'owner'=>null]);$target->owner=$m;$this->em->flush();
        $quote=self::getContainer()->get(\App\Service\Fleet\FleetService::class)->quote($m,$origin,'transport',$target->id,['probe'=>1],1,['metal'=>1]);
        self::assertSame(0.0, (float) $quote['freight_capacity']);
        self::assertSame([], $quote['freight']);
        self::assertTrue($quote['adjusted']);
        self::assertFalse($quote['ship_adjusted'],'Un fret ajusté ne doit pas être confondu avec des vaisseaux manquants.');
    }
    public static function colonyShipKits(): array
    {
        return [
            'basic'=>[['basic'=>1],1.0,'basic'],
            'intermediate'=>[['intermediate'=>1],1.25,'intermediate'],
            'superior'=>[['superior'=>1],1.5625,'superior'],
            'mixed'=>[['basic'=>1,'superior'=>1],1.0,'basic'],
        ];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('colonyShipKits')]
    public function testSoloColonyShipCanColonizeKnownPlanet(array $ranks,float $factor,string $consumedTier): void
    {
        $p=$this->player();$origin=$this->join($p);$idle=$this->ships($origin,[]);foreach($ranks as $tier=>$quantity){$ship=new FleetShip();$ship->fleet=$idle;$ship->slug='colony_ship';$ship->tier=$tier;$ship->quantity=$quantity;$this->em->persist($ship);}$m=$p->currentPlayerUniverse;$colonial_expansion=new PlayerTechnology();$colonial_expansion->playerUniverse=$m;$colonial_expansion->slug='colonial_expansion';$colonial_expansion->level=1;$this->em->persist($colonial_expansion);$this->em->flush();
        $target=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$origin->solarSystem,'owner'=>null]);$target->npcPlanet=false;
        $service=self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $service->send($m,$origin,'colonize',$target->id,['colony_ship'=>$ranks],1,[],str_repeat('a',32));
        $fleet=$this->em->getRepository(\App\Entity\Fleet::class)->findOneBy(['status'=>'traveling']);$this->land($fleet,$service);
        self::assertSame($m->id,$target->owner->id);self::assertNotNull($target->acquiredAt);
        $kit=self::getContainer()->get(\App\Service\Catalog\GameCatalog::class)->rules()['colony_initial_stock'];
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$target]) as $resource) self::assertEquals($kit[$resource->resourceType]*$factor,$resource->currentStock);
        if(isset($ranks['superior']) && $consumedTier!=='superior') self::assertSame(1,$this->em->getRepository(FleetShip::class)->findOneBy(['fleet'=>$fleet,'slug'=>'colony_ship','tier'=>'superior'])->quantity);
        self::assertSame(5,$this->em->getRepository(PlanetResource::class)->count(['planet'=>$target]));
        self::assertSame(0,$this->em->getRepository(\App\Entity\FleetShip::class)->findOneBy(['fleet'=>$fleet,'slug'=>'colony_ship','tier'=>$consumedTier])->quantity);
    }

    private function clock(): \Symfony\Component\Clock\MockClock
    {
        $clock=new \Symfony\Component\Clock\MockClock('2026-10-21T12:00:00Z');
        self::getContainer()->set('clock',$clock);return $clock;
    }
    private function secondPlanet(Player $player): Planet
    {
        $origin=$this->em->getRepository(Planet::class)->findOneBy(['owner'=>$player->currentPlayerUniverse]);
        $planet=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$origin->solarSystem,'owner'=>null]);$planet->owner=$player->currentPlayerUniverse;
        self::getContainer()->get(ResourceService::class)->initialize($planet);$this->em->flush();return $planet;
    }
    public function testDelayedMineCompletionAndSpendingUseActualEventChronology(): void
    {
        $clock=$this->clock();$p=$this->player();$planet=$this->join($p);$q=self::getContainer()->get(QueueService::class);$r=self::getContainer()->get(ResourceService::class);
        $q->add($p->currentPlayerUniverse,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy(['planet'=>$planet]);$duration=$item->durationSeconds;$completedId=$item->id;$completedToken=$item->dispatchToken;
        $metal=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal']);$metal->currentStock=10000;$old=$metal->productionRate;$this->em->flush();
        $clock->sleep(3600);
        // A spend before the worker returns must first catch up the already-completed mine.
        $q->add($p->currentPlayerUniverse,$planet,'buildings','mine_nano',1,str_repeat('b',32));
        $afterSpend=$r->snapshot($planet)['metal']['stock'];
        self::assertGreaterThan(9200,$afterSpend);
        self::assertSame(1,$this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet'=>$planet,'slug'=>'mine_metal'])->level);
        $before=$r->snapshot($planet)['metal']['stock'];$q->complete($completedId,$completedToken);
        self::assertEqualsWithDelta($before,$r->snapshot($planet)['metal']['stock'],.000001);
    }
    public function testCatchupRespectsStorageCapBeforeStorageUpgrade(): void
    {
        $clock=$this->clock();$p=$this->player();$planet=$this->join($p);$q=self::getContainer()->get(QueueService::class);$r=self::getContainer()->get(ResourceService::class);
        $mine=new PlanetBuilding();$mine->planet=$planet;$mine->slug='mine_metal';$mine->level=5;$this->em->persist($mine);$this->em->flush();
        $r->refreshProduction($planet);
        $q->add($p->currentPlayerUniverse,$planet,'buildings','storage_metal',1,str_repeat('a',32));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy(['planet'=>$planet]);$duration=$item->durationSeconds;
        $metal=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal']);$metal->currentStock=10000;$rate=$metal->productionRate;$this->em->flush();
        $clock->sleep(3600);$q->synchronize($p->currentPlayerUniverse);
        self::assertEqualsWithDelta(10000+$rate*(3600-$duration),$r->snapshot($planet)['metal']['stock'],.000001);
        self::assertSame(110250.0,$r->snapshot($planet)['metal']['capacity']);
    }
    public function testResearchLevelsAndCancellationAreSharedAcrossColonies(): void
    {
        [$clock,$player,$one,$two,$service]=$this->researchColonies();$membership=$player->currentPlayerUniverse;
        $service->add($membership,$one,'technologies','engineering_foundations',1,str_repeat('a',32));
        $service->add($membership,$two,'technologies','engineering_foundations',1,str_repeat('b',32));
        $service->add($membership,$two,'technologies','tactical_intelligence',1,str_repeat('c',32));
        [$first,$dependent,$next]=$this->em->getRepository(QueueItem::class)->findBy(['playerUniverse'=>$membership],['id'=>'ASC']);
        self::assertSame(2,$dependent->itemLevel);self::assertSame($first,$dependent->dependsOn);self::assertNull($dependent->startedAt);self::assertNull($next->startedAt);
        $resources=self::getContainer()->get(ResourceService::class);
        $beforeOne=$resources->snapshot($one)['metal']['stock'];$beforeTwo=$resources->snapshot($two)['metal']['stock'];
        $refundOne=$first->paidCosts['metal']*.25;$refundTwo=$dependent->paidCosts['metal']*.25;$id=$first->id;$token=$first->dispatchToken;
        $service->cancel($membership,$id,str_repeat('d',32));
        self::assertSame(1,$this->em->getRepository(QueueItem::class)->count(['playerUniverse'=>$membership]));
        self::assertEquals($clock->now(),$next->startedAt);self::assertNull($one->researchQueueStartedAt);self::assertEquals($clock->now(),$two->researchQueueStartedAt);
        self::assertEqualsWithDelta($beforeOne+$refundOne,$resources->snapshot($one)['metal']['stock'],.000001);
        self::assertEqualsWithDelta($beforeTwo+$refundTwo,$resources->snapshot($two)['metal']['stock'],.000001);
        $service->complete($id,$token);
        self::assertSame(1,$this->em->getRepository(QueueItem::class)->count(['playerUniverse'=>$membership]));
    }

    public function testResearchFromTwoColoniesRunsSuccessively(): void
    {
        [$clock,$player,$one,$two,$service]=$this->researchColonies();$membership=$player->currentPlayerUniverse;
        $service->add($membership,$one,'technologies','engineering_foundations',1,str_repeat('a',32));
        $service->add($membership,$two,'technologies','tactical_intelligence',1,str_repeat('b',32));
        [$first,$second]=$this->em->getRepository(QueueItem::class)->findBy(['playerUniverse'=>$membership],['id'=>'ASC']);
        self::assertNotNull($first->startedAt);self::assertNull($second->startedAt);$finish=$first->finishAt();
        $clock->sleep($first->durationSeconds);$service->synchronize($membership);
        self::assertEquals($finish,$second->startedAt);self::assertSame(1,$this->em->getRepository(PlayerTechnology::class)->count(['playerUniverse'=>$membership]));
        $clock->sleep(60);$service->synchronize($membership);
        self::assertSame(2,$this->em->getRepository(PlayerTechnology::class)->count(['playerUniverse'=>$membership]));
        self::assertSame(0,$this->em->getRepository(QueueItem::class)->count());
    }

    public function testShipyardAndDefensesAreDeliveredExactlyOnce(): void
    {
        $clock=$this->clock();$p=$this->player();$planet=$this->join($p);
        foreach(['shipyard','fortress'] as $slug) { $b=new PlanetBuilding();$b->planet=$planet;$b->slug=$slug;$b->level=1;$this->em->persist($b); }$this->em->flush();
        $q=self::getContainer()->get(QueueService::class);$q->add($p->currentPlayerUniverse,$planet,'ships','fighter',2,str_repeat('a',32));$q->add($p->currentPlayerUniverse,$planet,'defenses','ground_turret_anti_light',3,str_repeat('b',32));
        $clock->sleep(3600);$q->synchronize($p->currentPlayerUniverse);$q->synchronize($p->currentPlayerUniverse);
        self::assertSame(2,$this->em->getRepository(\App\Entity\FleetShip::class)->findOneBy(['slug'=>'fighter'])->quantity);
        self::assertSame(3,$this->em->getRepository(\App\Entity\PlanetDefense::class)->findOneBy(['planet'=>$planet])->quantity);
    }
    public function testDefenseRanksPersistAndCompleteIndependently(): void
    {
        $clock=$this->clock();$p=$this->player();$planet=$this->join($p);
        $fortress=new PlanetBuilding();$fortress->planet=$planet;$fortress->slug='fortress';$fortress->level=1;$this->em->persist($fortress);
        $advancedFortress=new PlanetBuilding();$advancedFortress->planet=$planet;$advancedFortress->slug='fortress';$advancedFortress->tier='superior';$advancedFortress->level=1;$this->em->persist($advancedFortress);
        $technology=new PlayerTechnology();$technology->playerUniverse=$p->currentPlayerUniverse;$technology->slug='weapon_calibration';$technology->tier='intermediate';$technology->level=10;$this->em->persist($technology);$this->em->flush();
        $queue=self::getContainer()->get(QueueService::class);$queue->add($p->currentPlayerUniverse,$planet,'defenses','ground_turret_anti_light',2,str_repeat('a',32),'basic');$queue->add($p->currentPlayerUniverse,$planet,'defenses','ground_turret_anti_light',3,str_repeat('b',32),'superior');
        $clock->sleep(3600);$queue->synchronize($p->currentPlayerUniverse);
        $rows=$this->em->getRepository(\App\Entity\PlanetDefense::class)->findBy(['planet'=>$planet,'slug'=>'ground_turret_anti_light'],['tier'=>'ASC']);
        self::assertCount(2,$rows);self::assertSame('basic',$rows[0]->tier);self::assertSame(2,$rows[0]->quantity);self::assertSame('superior',$rows[1]->tier);self::assertSame(3,$rows[1]->quantity);
    }

    public function testBoostRedispatchesOnlyHeadAndIgnoresOldMessage(): void
    {
        $clock=$this->clock();$p=$this->player();$planet=$this->join($p,'omega-1');$q=self::getContainer()->get(QueueService::class);
        $q->add($p->currentPlayerUniverse,$planet,'buildings','mine_metal',1,str_repeat('a',32));$q->add($p->currentPlayerUniverse,$planet,'buildings','mine_nano',1,str_repeat('b',32));
        $items=$this->em->getRepository(QueueItem::class)->findBy([],['id'=>'ASC']);$head=$items[0];$next=$items[1];$token=$head->dispatchToken;$nextDuration=$next->durationSeconds;
        // Simuler des commandes historiques : leurs secondes restent la source du boost.
        // Les ordres modernes et leurs checkpoints sont exercés dans LiveQueueBonusTest.
        $head->liveTiming=null;$next->liveTiming=null;
        $head->durationSeconds=120;$next->durationSeconds=120;$nextDuration=120;$this->em->flush();
        $clock->sleep(30);$q->boost($p->currentPlayerUniverse,$head->id,2,str_repeat('c',32));$newToken=$head->dispatchToken;
        self::assertSame(75,$head->durationSeconds);self::assertNotSame($token,$newToken);self::assertSame($nextDuration,$next->durationSeconds);
        $q->boost($p->currentPlayerUniverse,$head->id,2,str_repeat('c',32));self::assertSame(75,$head->durationSeconds);
        $clock->sleep(70);$q->complete($head->id,$token);self::assertSame(2,$this->em->getRepository(QueueItem::class)->count());
        $q->complete($head->id,$newToken);self::assertSame(1,$this->em->getRepository(QueueItem::class)->count());self::assertSame($nextDuration,$next->durationSeconds);
    }
    public function testSilentReportStillRefreshesWithoutHidingOtherNotifications(): void
    {
        $player = $this->player();
        $this->join($player);
        $member = $player->currentPlayerUniverse;
        $notifications = self::getContainer()->get(\App\Service\Notification\NotificationService::class);
        $notifications->enqueue($member, 'Rapport de transport reçu', 'transport', reportCategory: 'transport_incoming');
        $notifications->enqueue($member, 'Une flotte hostile approche', 'combat');
        // Une préférence changée avant l’envoi Mercure est prise en compte.
        $player->preferences['reportReception'] = ['transport_incoming' => 'silent', 'attack' => 'filed'];
        $this->em->flush();
        $publisher = new class implements \App\Integration\Mercure\PublisherInterface {
            public array $messages = [];
            public function publish(string $topic, array $data, string $id): void
            {
                $this->messages[] = [$topic, $data, $id];
            }
        };
        $relay = new OutboxRelay(
            self::getContainer()->get(\App\Manager\GameManager::class),
            self::getContainer()->get(\App\Repository\GameRepository::class),
            self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class),
            $publisher,
            self::getContainer()->get(\Psr\Clock\ClockInterface::class),
        );
        self::assertSame(2, $relay->run(true));
        [[$reportTopic, $reportPayload, $deliveryId], [$alertTopic, $alertPayload]] = $publisher->messages;
        self::assertSame($alertTopic, $reportTopic);
        self::assertTrue($reportPayload['silent']);
        self::assertSame('', $reportPayload['message']);
        self::assertFalse($reportPayload['urgent']);
        self::assertSame('notification-'.$reportPayload['id'], $deliveryId);
        self::assertSame('Une flotte hostile approche', $alertPayload['message']);
        self::assertTrue($alertPayload['urgent']);
        self::assertSame('Rapport de transport reçu', $this->em->find(\App\Entity\Notification::class, $reportPayload['id'])->message);
    }

    public function testMercureFailureDoesNotBlockGameplayOutbox(): void
    {
        $p=$this->player();$planet=$this->join($p);$m=$p->currentPlayerUniverse;
        self::getContainer()->get(\App\Service\Notification\NotificationService::class)->enqueue($m,'Test privé');
        $q=self::getContainer()->get(QueueService::class);$q->add($m,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        $publisher=new class implements \App\Integration\Mercure\PublisherInterface { public function publish(string $topic,array $data,string $id):void { throw new \RuntimeException('Hub indisponible'); } };
        $relay=new \App\Service\Notification\OutboxRelay(self::getContainer()->get(\App\Manager\GameManager::class),self::getContainer()->get(\App\Repository\GameRepository::class),self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class),$publisher,self::getContainer()->get(\Psr\Clock\ClockInterface::class));
        self::assertSame(1,$relay->run(false));
        self::assertCount(1,self::getContainer()->get('messenger.transport.async')->getSent());
        try { $relay->run(true);self::fail('Panne attendue'); }catch(\RuntimeException $e){self::assertSame('Hub indisponible',$e->getMessage());}
        self::assertSame(1,(int)$this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM outbox_message WHERE kind='notification'"));
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM outbox_message WHERE kind='queue'"));
    }

    public function testCombatRelayPublishesDelayedEventInsteadOfHandlingItImmediately(): void
    {
        $clock=$this->clock();$message=new OutboxMessage();$message->kind='combat';$message->targetId=987654;
        $message->token=str_repeat('b',32);$message->dueAt=$clock->now()->modify('+60 seconds');
        $this->em->persist($message);$this->em->flush();
        self::assertSame(1,self::getContainer()->get(OutboxRelay::class)->run());
        $sent=self::getContainer()->get('messenger.transport.async')->getSent();
        self::assertCount(1,$sent);
        self::assertInstanceOf(\App\Message\CombatEventDue::class,$sent[0]->getMessage());
        self::assertSame(987654,$sent[0]->getMessage()->combatEventId);
        self::assertSame(60000,$sent[0]->last(\Symfony\Component\Messenger\Stamp\DelayStamp::class)->getDelay());
    }

    public function testAdminListsTwentyOldestDeadlinesIncludingUnsupportedKinds(): void
    {
        $clock=$this->clock();$ids=[];
        for($index=0;$index<21;++$index) {
            $message=new OutboxMessage();$message->kind='diagnostic_test';$message->targetId=900000+$index;
            $message->token=bin2hex(random_bytes(16));$message->dueAt=new \DateTimeImmutable('2020-01-01T00:00:00Z');
            $this->em->persist($message);$this->em->flush();$ids[]=$message->id;
        }
        $snapshot=self::getContainer()->get(\App\Service\Admin\AdminOperationsService::class)->snapshot();
        self::assertTrue($snapshot['outbox_available']);
        self::assertSame(21,$snapshot['outbox']['other']);
        self::assertSame(array_slice($ids,0,20),array_column($snapshot['outbox_pending'],'id'));
        self::assertSame('UTC',$snapshot['outbox_pending'][0]['due_at']->getTimezone()->getName());
        self::assertSame($clock->now()->getTimestamp()-(new \DateTimeImmutable('2020-01-01T00:00:00Z'))->getTimestamp(),$snapshot['outbox_pending'][0]['overdue_seconds']);
    }

    public function testRelayContinuesAfterOneNonConfirmedPublicationAndWorkerCreditsOnce(): void
    {
        $clock = $this->clock();
        self::getContainer()->set('messenger.transport.async', new InMemoryTransport(clock: $clock));
        $slow = $this->prepareRelayQueue('RetryRelay');
        $fast = $this->prepareRelayQueue('HealthyRelay');
        $container = self::getContainer();
        // Le classement quotidien rattrape lui-même les files avant son relevé.
        // Le préparer avant l’échéance isole ici la fin qui doit venir du worker.
        self::assertGreaterThan(0, $container->get(\App\Service\Player\DailyLeaderboard::class)->tick());
        $clock->sleep(max($slow['duration'], $fast['duration']) + 1);
        $bus = $container->get(MessageBusInterface::class);
        $transport = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $flakyBus = new class ($bus, $slow['item']) implements MessageBusInterface {
            private bool $failed = false;
            public function __construct(private MessageBusInterface $inner, private int $target) {}
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if (!$this->failed && $message instanceof QueueItemFinished && $message->queueItemId === $this->target) {
                    $this->failed = true;
                    throw new TransportException('Détail de transport synthétique à ne pas exposer.');
                }
                return $this->inner->dispatch($message, $stamps);
            }
        };
        $container->set(OutboxRelay::class, new OutboxRelay(
            $container->get(\App\Manager\GameManager::class),
            $container->get(\App\Repository\GameRepository::class),
            $flakyBus,
            $container->get(\App\Integration\Mercure\PublisherInterface::class),
            $clock,
        ));

        $command = $this->relayCommand();
        self::assertSame(1, $command->execute([]));
        self::assertStringContainsString('1 non confirmée(s) conservée(s) : queue#'.$slow['outbox'], $command->getDisplay());
        self::assertStringNotContainsString('Détail de transport synthétique', $command->getDisplay());
        self::assertTrue($this->em->isOpen());
        self::assertNotNull($this->em->find(OutboxMessage::class, $slow['outbox']));
        self::assertNull($this->em->find(OutboxMessage::class, $fast['outbox']));
        $firstPass = $this->sentQueueMessages($transport);
        self::assertSame([$fast['item']], array_map(static fn (QueueItemFinished $message): int => $message->queueItemId, $firstPass));

        $clock->sleep(1);
        $this->consumeRelayQueue($transport, $bus);
        self::assertNotNull($this->em->find(QueueItem::class, $slow['item']));
        self::assertNull($this->em->find(QueueItem::class, $fast['item']));
        self::assertSame([$fast['item']], $this->acknowledgedQueueIds($transport));

        self::assertSame(0, $command->execute([]));
        self::assertNull($this->em->find(OutboxMessage::class, $slow['outbox']));
        $secondPass = $this->sentQueueMessages($transport);
        self::assertCount(2, $secondPass);
        self::assertSame($slow['item'], $secondPass[1]->queueItemId);
        self::assertSame($slow['token'], $secondPass[1]->dispatchToken);
        // La remise peut être répétée si le broker avait accepté un premier envoi avant de répondre.
        $transport->send(new Envelope($secondPass[1]));
        $clock->sleep(1);
        $this->consumeRelayQueue($transport, $bus);
        self::assertNull($this->em->find(QueueItem::class, $slow['item']));
        self::assertSame([$fast['item'], $slow['item'], $slow['item']], $this->acknowledgedQueueIds($transport));
        foreach ([$slow, $fast] as $finished) {
            self::assertSame(1, $this->em->getRepository(PlanetBuilding::class)->findOneBy([
                'planet' => $finished['planet'],
                'slug' => 'mine_metal',
            ])->level);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function failingRelayCycles(): iterable
    {
        yield 'boost' => ['boost'];
        yield 'classement' => ['classement'];
    }

    #[DataProvider('failingRelayCycles')]
    public function testRelayContinuesAfterCycleRollsBackAndClosesDoctrine(string $phase): void
    {
        $clock = $this->clock();
        // Faire publier une commande future évite que le classement ne la termine
        // avant le worker. Le transport de test et le jeu partagent la même horloge.
        self::getContainer()->set('messenger.transport.async', new InMemoryTransport(clock: $clock));
        $job = $this->prepareRelayQueue('CycleRelay');
        $listener = new class ($phase) {
            public bool $failed = false;
            public function __construct(private string $phase) {}
            public function onFlush(OnFlushEventArgs $event): void
            {
                if ($this->failed) {
                    return;
                }
                $em = $event->getObjectManager();
                $writesLeaderboard = array_any(
                    $em->getUnitOfWork()->getScheduledEntityInsertions(),
                    static fn (object $entity): bool => $entity instanceof LeaderboardSnapshot,
                );
                if ($this->phase === 'classement' && !$writesLeaderboard) {
                    return;
                }
                $this->failed = true;
                throw new \RuntimeException('Échec de cycle synthétique.');
            }
        };
        $this->em->getEventManager()->addEventListener([Events::onFlush], $listener);
        try {
            $command = $this->relayCommand();
            self::assertSame(1, $command->execute([]));
        } finally {
            $this->em->getEventManager()->removeEventListener([Events::onFlush], $listener);
        }
        self::assertTrue($listener->failed);
        self::assertStringContainsString('Cycle '.$phase.' en échec', $command->getDisplay());
        self::assertStringNotContainsString('Échec de cycle synthétique', $command->getDisplay());
        self::assertTrue($this->em->isOpen());
        self::assertNull($this->em->find(OutboxMessage::class, $job['outbox']));
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertSame([$job['item']], array_map(
            static fn (QueueItemFinished $message): int => $message->queueItemId,
            $this->sentQueueMessages($transport),
        ));
        self::assertNotNull($this->em->find(QueueItem::class, $job['item']));
        $clock->sleep($job['duration'] + 1);
        $this->consumeRelayQueue($transport, self::getContainer()->get(MessageBusInterface::class));
        self::assertNull($this->em->find(QueueItem::class, $job['item']));
        self::assertSame(1, $this->em->getRepository(PlanetBuilding::class)->findOneBy([
            'planet' => $job['planet'],
            'slug' => 'mine_metal',
        ])->level);
    }

    /** @return array{item: int, planet: int, outbox: int, duration: int, token: string} */
    private function prepareRelayQueue(string $name): array
    {
        $player = $this->player($name);
        $planet = $this->join($player);
        self::getContainer()->get(QueueService::class)->add(
            $player->currentPlayerUniverse, $planet, 'buildings', 'mine_metal', 1, md5($name),
        );
        $item = $this->em->getRepository(QueueItem::class)->findOneBy(['planet' => $planet]);
        self::assertInstanceOf(QueueItem::class, $item);
        $outbox = $this->em->getRepository(OutboxMessage::class)->findOneBy(['kind' => 'queue', 'targetId' => $item->id]);
        self::assertInstanceOf(OutboxMessage::class, $outbox);
        return ['item' => $item->id, 'planet' => $planet->id, 'outbox' => $outbox->id,
            'duration' => $item->durationSeconds, 'token' => $outbox->token];
    }

    /** @return list<QueueItemFinished> */
    private function sentQueueMessages(InMemoryTransport $transport): array
    {
        return array_values(array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof QueueItemFinished,
        ));
    }

    /** @return list<int> */
    private function acknowledgedQueueIds(InMemoryTransport $transport): array
    {
        $ids = [];
        foreach ($transport->getAcknowledged() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof QueueItemFinished) {
                $ids[] = $message->queueItemId;
            }
        }
        return $ids;
    }

    private function relayCommand(): CommandTester
    {
        $application = new Application(self::$kernel);
        return new CommandTester($application->find('app:outbox:relay'));
    }

    private function consumeRelayQueue(InMemoryTransport $transport, MessageBusInterface $bus): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        (new Worker(['async' => $transport], $bus, $dispatcher))->run(['sleep' => 0]);
    }

    public function testOutboxRestartsAfterPublishFailureAndDuplicateDeliveryIsHarmless(): void
    {
        $clock=$this->clock();$player=$this->player('RelayRestart');$planet=$this->join($player);
        self::getContainer()->get(QueueService::class)->add($player->currentPlayerUniverse,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy([]);$itemId=$item->id;$planetId=$planet->id;
        $clock->sleep($item->durationSeconds+1);$restartAt=$clock->now();
        $bus=self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $crashingBus=new class($bus) implements \Symfony\Component\Messenger\MessageBusInterface {
            public function __construct(private \Symfony\Component\Messenger\MessageBusInterface $inner) {}
            public function dispatch(object $message,array $stamps=[]): \Symfony\Component\Messenger\Envelope
            {
                $this->inner->dispatch($message,$stamps);
                throw new \RuntimeException('Interruption après publication');
            }
        };
        $relay=new OutboxRelay(self::getContainer()->get(\App\Manager\GameManager::class),self::getContainer()->get(\App\Repository\GameRepository::class),$crashingBus,self::getContainer()->get(\App\Integration\Mercure\PublisherInterface::class),$clock);
        try { $relay->run();self::fail('Interruption attendue'); } catch(\RuntimeException $error) { self::assertSame('Interruption après publication',$error->getMessage()); }
        self::assertFalse($this->em->isOpen());
        self::assertSame(1,(int)$this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM outbox_message WHERE kind='queue'"));
        $sent=self::getContainer()->get('messenger.transport.async')->getSent();self::assertCount(1,$sent);$first=$sent[0]->getMessage();
        self::ensureKernelShutdown();self::bootKernel();
        self::getContainer()->set('clock',new \Symfony\Component\Clock\MockClock($restartAt));
        $this->em=self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(1,self::getContainer()->get(OutboxRelay::class)->run());
        $replayed=self::getContainer()->get('messenger.transport.async')->getSent();self::assertCount(1,$replayed);
        self::assertEquals($first,$replayed[0]->getMessage());
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM outbox_message WHERE kind='queue'"));
        $handler=self::getContainer()->get(\App\MessageHandler\QueueItemFinishedHandler::class);
        $handler($first);$handler($replayed[0]->getMessage());
        self::assertNull($this->em->find(QueueItem::class,$itemId));
        self::assertSame(1,$this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet'=>$planetId,'slug'=>'mine_metal'])->level);
    }

    public function testPrivateMessagesStayInUniverseAndBecomeReadForRecipient(): void
    {
        $sender = $this->player('PrivateSender');
        $this->join($sender, 'omega-1');
        $recipient = $this->player('PrivateRecipient');
        $this->join($recipient, 'omega-1');
        $outsider = $this->player('PrivateOutsider');
        $this->join($outsider, 'turbo-1');

        $service = self::getContainer()->get(\App\Service\Player\SocialMessageService::class);
        $service->sendPrivate($sender->currentPlayerUniverse, $recipient->currentPlayerUniverse->id, 'Message de test');
        self::assertSame(1, $service->unreadPrivateCount($recipient->currentPlayerUniverse));
        self::assertSame(0, $service->unreadPrivateCount($sender->currentPlayerUniverse));

        $thread = $service->privateConversation($recipient->currentPlayerUniverse, $sender->currentPlayerUniverse->id);
        self::assertCount(1, $thread);
        self::assertSame('Message de test', $thread[0]->content);
        self::assertNotNull($thread[0]->readAt);
        self::assertSame(0, $service->unreadPrivateCount($recipient->currentPlayerUniverse));

        $this->expectException(\DomainException::class);
        $service->sendPrivate($sender->currentPlayerUniverse, $outsider->currentPlayerUniverse->id, 'Inter-univers interdit');
    }

    public function testGuildChatRequiresMembershipAndNotifiesOtherMembers(): void
    {
        $leader = $this->player('ChatLeader');
        $this->join($leader, 'omega-1');
        $member = $this->player('ChatMember');
        $this->join($member, 'omega-1');
        $outsider = $this->player('ChatOutsider');
        $this->join($outsider, 'omega-1');
        $diplomacy = self::getContainer()->get(\App\Service\Player\DiplomacyService::class);
        $relations = self::getContainer()->get(\App\Service\Player\RelationResolver::class);
        $diplomacy->create($leader->currentPlayerUniverse, 'Canal privé', 'PRIV');
        $guild = $relations->guild($leader->currentPlayerUniverse);
        \App\Tests\Support\GuildRecruitmentFixture::enrol($diplomacy, self::getContainer()->get(\App\Repository\GameRepository::class), $member->currentPlayerUniverse, $guild->id);

        $messages = self::getContainer()->get(\App\Service\Player\SocialMessageService::class);
        $messages->sendGuild($member->currentPlayerUniverse, 'Message réservé aux membres');
        self::assertSame(1, $messages->unreadGuildCount($leader->currentPlayerUniverse));
        self::assertSame(0, $messages->unreadGuildCount($member->currentPlayerUniverse));
        $thread = $messages->guildConversation($leader->currentPlayerUniverse, $guild);
        self::assertSame(0, $messages->unreadGuildCount($leader->currentPlayerUniverse));
        self::assertCount(1, $thread);
        self::assertSame($member->currentPlayerUniverse->id, $thread[0]->sender->id);
        self::assertNotEmpty($this->em->getRepository(\App\Entity\Notification::class)->findBy(['recipient' => $leader->currentPlayerUniverse]));
        self::getContainer()->get(\App\Service\Admin\AdminService::class)->reportMessage($leader->currentPlayerUniverse, $thread[0]->id, 'Propos inappropriés');
        self::assertSame(1, $this->em->getRepository(\App\Entity\MessageReport::class)->count());

        $this->expectException(\DomainException::class);
        $messages->guildConversation($outsider->currentPlayerUniverse, $guild);
    }


    public function testPrivateMessageModerationRequiresReportAndAuditsRedaction(): void
    {
        $sender = $this->player('ReportSender');
        $this->join($sender, 'omega-1');
        $recipient = $this->player('ReportRecipient');
        $this->join($recipient, 'omega-1');
        $admin = $this->player('ReportAdmin');
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();

        $messages = self::getContainer()->get(\App\Service\Player\SocialMessageService::class);
        $messages->sendPrivate($sender->currentPlayerUniverse, $recipient->currentPlayerUniverse->id, 'Contenu signalé');
        $message = $this->em->getRepository(\App\Entity\SocialMessage::class)->findOneBy([]);
        $moderation = self::getContainer()->get(\App\Service\Admin\AdminService::class);
        $moderation->reportMessage($recipient->currentPlayerUniverse, $message->id, 'Propos abusifs');
        $report = $this->em->getRepository(\App\Entity\MessageReport::class)->findOneBy([]);
        self::assertSame('open', $report->status);
        $moderation->recordReportViews($admin, [$report]);
        self::assertSame('message_report_view', $this->em->getRepository(\App\Entity\AdminAuditLog::class)->findOneBy(['action' => 'message_report_view'])->action);
        $moderation->reviewReport($admin, $report->id, 'redact');
        self::assertSame('[Message masqué après modération]', $message->content);
        self::assertNotNull($message->moderatedAt);
        self::assertSame('actioned', $report->status);
        self::assertSame(2, $this->em->getRepository(\App\Entity\AdminAuditLog::class)->count());
    }

    public function testAdministrationSuspensionAndUniverseScheduleAreAudited(): void
    {
        $admin = $this->player('ControlAdmin');
        $admin->roles = ['ROLE_ADMIN'];
        $target = $this->player('SuspendedPlayer');
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        $this->em->flush();
        $service = self::getContainer()->get(\App\Service\Admin\AdminService::class);
        $service->setPlayerSuspended($admin, $target->id, true);
        self::assertNotNull($target->lockedAt);
        try {
            self::getContainer()->get(\App\Security\PlayerUserChecker::class)->checkPreAuth($target);
            self::fail('Un compte suspendu doit refuser l’authentification.');
        } catch (\Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException) {
            self::assertTrue(true);
        }
        $service->setPlayerSuspended($admin, $target->id, false);
        self::assertNull($target->lockedAt);
        $openAt = new \DateTimeImmutable('+2 hours');
        $service->setUniverseSchedule($admin, $universe->id, $openAt, new \DateTimeImmutable('+1 day'));
        self::assertEquals($openAt, $universe->startsAt);
        self::assertNotNull($universe->endsAt);
        self::assertSame(3, $this->em->getRepository(\App\Entity\AdminAuditLog::class)->count());
        $service->setUniverseSettings($admin, $universe->id, ['multipliers' => ['building_time' => '1.5', 'research_time' => '1', 'ship_build_time' => '1', 'resource_production' => '2', 'travel_time' => '1'], 'limits' => ['max_planets' => '8', 'max_fleet_size' => '150'], 'features' => ['guilds_enabled' => '1', 'planet_conquest' => '0']]);
        $effective = self::getContainer()->get(GameCatalog::class)->forUniverse($universe);
        self::assertEqualsWithDelta(1 / 1.5, $effective['multipliers']['building_time'], 0.000001);
        self::assertSame(8, $effective['limits']['max_planets']);
        self::assertFalse($effective['features']['planet_conquest']);
        self::assertSame(4, $this->em->getRepository(\App\Entity\AdminAuditLog::class)->count());
    }

    public function testUniverseSettingsSuspendOnlyThisCampaignAndKeepUnrelatedFlags(): void
    {
        $admin = $this->player('CampaignAdmin');
        $admin->roles = ['ROLE_ADMIN'];
        $worlds = $this->em->getRepository(Universe::class);
        $universe = $worlds->findOneBy(['slug' => 'omega-1']);
        $other = $worlds->findOneBy(['slug' => 'turbo-1']);
        $this->em->flush();
        self::assertTrue($universe->pirateCampaignEnabled());
        self::assertTrue($other->pirateCampaignEnabled());
        $catalogue = self::getContainer()->get(GameCatalog::class);
        self::assertTrue($catalogue->forUniverse($other)['features']['guilds_enabled']);
        $other->gameSettings['features']['guilds_enabled'] = false;
        $this->em->flush();
        self::assertFalse($catalogue->forUniverse($other)['features']['guilds_enabled']);
        $service = self::getContainer()->get(\App\Service\Admin\AdminService::class);
        $settings = [
            'multipliers' => array_fill_keys(['building_time', 'research_time', 'ship_build_time', 'resource_production', 'travel_time'], '1'),
            'limits' => ['max_planets' => 8, 'max_fleet_size' => 150],
            'features' => ['guilds_enabled' => '0', 'planet_conquest' => '1', Universe::PIRATE_CAMPAIGN_FEATURE => '0'],
        ];
        $service->setUniverseSettings($admin, $universe->id, $settings);
        self::assertFalse($universe->pirateCampaignEnabled());
        self::assertTrue($other->pirateCampaignEnabled());
        self::assertFalse($catalogue->forUniverse($universe)['features']['guilds_enabled']);
        unset($settings['features'][Universe::PIRATE_CAMPAIGN_FEATURE], $settings['features']['guilds_enabled'], $settings['features']['planet_conquest']);
        $service->setUniverseSettings($admin, $universe->id, $settings);
        self::assertFalse($universe->pirateCampaignEnabled(), 'Un formulaire ancien ne réactive pas la campagne.');
        self::assertFalse($catalogue->forUniverse($universe)['features']['guilds_enabled']);
        self::assertTrue($catalogue->forUniverse($universe)['features']['planet_conquest']);
        $settings['features'][Universe::PIRATE_CAMPAIGN_FEATURE] = '1';
        $settings['features']['planet_conquest'] = '0';
        $service->setUniverseSettings($admin, $universe->id, $settings);
        self::assertTrue($universe->pirateCampaignEnabled());
        self::assertFalse($catalogue->forUniverse($universe)['features']['planet_conquest']);
        $audit = $this->em->getRepository(\App\Entity\AdminAuditLog::class)->findOneBy(['action' => 'universe_settings_change'], ['id' => 'DESC']);
        self::assertTrue($audit->details['features'][Universe::PIRATE_CAMPAIGN_FEATURE]);
        self::assertSame((string) $universe->id, (string) $audit->targetId);
    }

    public function testDirectAllianceRequiresMutualConsentAndIsSymmetric(): void
    {
        $a=$this->player('Alpha');$this->join($a);$b=$this->player('Beta');$this->join($b);
        $service=self::getContainer()->get(\App\Service\Player\DiplomacyService::class);$relations=self::getContainer()->get(\App\Service\Player\RelationResolver::class);
        $ma=$a->currentPlayerUniverse;$mb=$b->currentPlayerUniverse;
        $service->alliance($ma,$mb->id,'propose');self::assertFalse($relations->allied($ma,$mb));
        $service->alliance($mb,$ma->id,'accept');self::assertTrue($relations->allied($ma,$mb));self::assertTrue($relations->allied($mb,$ma));
        $service->alliance($mb,$ma->id,'break');self::assertFalse($relations->allied($ma,$mb));
    }
    public function testGuildEnemiesBreakDirectContractsAndAllianceNeedsTwoLeaders(): void
    {
        $a=$this->player('Alpha');$this->join($a,'omega-1');$b=$this->player('Beta');$this->join($b,'omega-1');$c=$this->player('Gamma');$this->join($c,'omega-1');$d=$this->player('Delta');$this->join($d,'omega-1');
        $service=self::getContainer()->get(\App\Service\Player\DiplomacyService::class);$relations=self::getContainer()->get(\App\Service\Player\RelationResolver::class);
        $ma=$a->currentPlayerUniverse;$mb=$b->currentPlayerUniverse;$mc=$c->currentPlayerUniverse;$md=$d->currentPlayerUniverse;
        $service->create($ma,'Guilde Alpha', 'ALPHA');$service->create($mb,'Guilde Beta', 'BETA');$ga=$relations->guild($ma);$gb=$relations->guild($mb);\App\Tests\Support\GuildRecruitmentFixture::enrol($service, self::getContainer()->get(\App\Repository\GameRepository::class), $mc,$ga->id);\App\Tests\Support\GuildRecruitmentFixture::enrol($service, self::getContainer()->get(\App\Repository\GameRepository::class), $md,$gb->id);
        $service->relation($ma,$gb->id,'allies');self::assertFalse($relations->allied($mc,$md));
        $service->relation($mb,$ga->id,'allies');self::assertTrue($relations->allied($mc,$md));
        $service->alliance($ma,$mb->id,'propose');$service->alliance($mb,$ma->id,'accept');
        $service->relation($ma,$gb->id,'enemies');self::assertFalse($relations->allied($ma,$mb));self::assertNull($relations->contract($ma,$mb));self::assertSame('enemies',$relations->guildStatus($gb,$ga));self::assertTrue($relations->allied($ma,$mc));
    }
    public function testGuildLeadershipCanTransferThenGuildCanBeDissolved(): void
    {
        $a=$this->player('Alpha');$this->join($a,'omega-1');$b=$this->player('Beta');$this->join($b,'omega-1');
        $service=self::getContainer()->get(\App\Service\Player\DiplomacyService::class);$relations=self::getContainer()->get(\App\Service\Player\RelationResolver::class);
        $ma=$a->currentPlayerUniverse;$mb=$b->currentPlayerUniverse;$service->create($ma,'Guilde Alpha', 'ALPHA');$g=$relations->guild($ma);\App\Tests\Support\GuildRecruitmentFixture::enrol($service, self::getContainer()->get(\App\Repository\GameRepository::class), $mb,$g->id);
        $service->transfer($ma,$mb->id);self::assertSame($mb->id,$g->leader->id);$service->leave($ma);self::assertNull($relations->guild($ma));
        $service->disband($mb);self::assertSame(0,$this->em->getRepository(\App\Entity\Guild::class)->count());self::assertSame(0,$this->em->getRepository(\App\Entity\GuildMember::class)->count());
    }
    public function testProposerCannotAcceptOwnAlliance(): void
    {
        $a=$this->player('Alpha');$this->join($a);$b=$this->player('Beta');$this->join($b);$service=self::getContainer()->get(\App\Service\Player\DiplomacyService::class);
        $service->alliance($a->currentPlayerUniverse,$b->currentPlayerUniverse->id,'propose');$this->expectException(\DomainException::class);$service->alliance($a->currentPlayerUniverse,$b->currentPlayerUniverse->id,'accept');
    }
    public function testAllianceCannotCrossUniverses(): void
    {
        $a=$this->player('Alpha');$this->join($a);$b=$this->player('Beta');$this->join($b,'omega-1');$this->expectException(\DomainException::class);
        self::getContainer()->get(\App\Service\Player\DiplomacyService::class)->alliance($a->currentPlayerUniverse,$b->currentPlayerUniverse->id,'propose');
    }
    public function testExplicitlyDisabledGuildsCannotBeCreated(): void
    {
        $player = $this->player('Alpha');
        $this->join($player, 'turbo-1');
        $membership = $player->currentPlayerUniverse;
        $membership->universe->gameSettings['features']['guilds_enabled'] = false;
        $this->em->flush();
        $service = self::getContainer()->get(\App\Service\Player\DiplomacyService::class);
        $connection = $this->em->getConnection();
        $universeId = $membership->universe->id;

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Les guildes sont désactivées dans cet univers.');
        try {
            $service->create($membership, 'Pas de guilde', 'NON');
        } finally {
            // Doctrine ferme son gestionnaire après le refus transactionnel.
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM guild WHERE universe_id = ?', [$universeId]));
        }
    }
    public function testNonLeaderCannotDeclareGuildEnemy(): void
    {
        $a=$this->player('Alpha');$this->join($a,'omega-1');$b=$this->player('Beta');$this->join($b,'omega-1');$c=$this->player('Gamma');$this->join($c,'omega-1');
        $service=self::getContainer()->get(\App\Service\Player\DiplomacyService::class);$relations=self::getContainer()->get(\App\Service\Player\RelationResolver::class);
        $service->create($a->currentPlayerUniverse,'Guilde Alpha', 'ALPHA');$service->create($b->currentPlayerUniverse,'Guilde Beta', 'BETA');\App\Tests\Support\GuildRecruitmentFixture::enrol($service, self::getContainer()->get(\App\Repository\GameRepository::class), $c->currentPlayerUniverse,$relations->guild($a->currentPlayerUniverse)->id);
        $this->expectException(\DomainException::class);$service->relation($c->currentPlayerUniverse,$relations->guild($b->currentPlayerUniverse)->id,'enemies');
    }
    public function testLeaderboardCountsOwnedAssetsAndRemovesPointsAfterFleetLoss(): void
    {
        $player = $this->player('Ranked');
        $planet = $this->join($player);
        $noScore = $this->player('NoScore');
        $this->join($noScore);
        $building = new PlanetBuilding();
        $building->planet = $planet;
        $building->slug = 'mine_metal';
        $building->level = 2;
        $this->em->persist($building);
        $technology = new PlayerTechnology();
        $technology->playerUniverse = $player->currentPlayerUniverse;
        $technology->slug = 'weapon_calibration';
        $technology->level = 1;
        $this->em->persist($technology);

        $fleet = new Fleet();
        $fleet->playerUniverse = $player->currentPlayerUniverse;
        $fleet->homePlanet = $planet;
        $fleet->status = 'idle';
        $fleet->mission = 'idle';
        $this->em->persist($fleet);
        $ship = new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'fighter';
        $ship->quantity = 3;
        $this->em->persist($ship);
        $defense = new PlanetDefense();
        $defense->planet = $planet;
        $defense->slug = 'ground_turret_anti_light';
        $defense->quantity = 2;
        $this->em->persist($defense);
        $this->em->flush();

        $catalog = self::getContainer()->get(GameCatalog::class);
        // Calcul indépendant pour vérifier le barème et l’absence de taxe électrique.
        $materialValue = static fn (array $costs): int => ($costs['hydrogen'] ?? 0)
            + 2 * ($costs['metal'] ?? 0) + 4 * ($costs['nano'] ?? 0) + 8 * ($costs['antimatter'] ?? 0);
        $buildingCost = $materialValue($catalog->costs($catalog->get('buildings', 'mine_metal'), 1, 1, 'buildings'))
            + $materialValue($catalog->costs($catalog->get('buildings', 'mine_metal'), 2, 1, 'buildings'));
        $researchCost = $materialValue($catalog->costs($catalog->get('technologies', 'weapon_calibration'), 1, 1, 'technologies'));
        $fleetCost = $materialValue($catalog->costs($catalog->get('ships', 'fighter'), 1, 3, 'ships'))
            + $materialValue($catalog->costs($catalog->get('defenses', 'ground_turret_anti_light'), 1, 2, 'defenses'));
        $leaderboard = self::getContainer()->get(LeaderboardService::class);
        $rows = $leaderboard->forUniverse($player->currentPlayerUniverse);
        $own = array_values(array_filter($rows, static fn (array $row): bool => $row['membership']->id === $player->currentPlayerUniverse->id))[0];

        self::assertSame(intdiv($buildingCost, 200), $own['building_points']);
        self::assertSame(intdiv($researchCost, 200), $own['research_points']);
        self::assertSame(intdiv($fleetCost, 200), $own['fleet_points']);
        self::assertSame($own['building_points'] + $own['research_points'] + $own['fleet_points'], $own['total_points']);
        self::assertSame(5, $own['fleet_units']);
        self::assertSame(1, $own['planets']);
        self::assertSame(1, $own['ranks']['points']);

        $targeted = $leaderboard->scoreFor($player->currentPlayerUniverse);
        self::assertSame($own['total_points'], $targeted['total_points']);
        self::assertSame($own['protection']['active'], $targeted['protection']['active']);
        self::assertSame(0, $leaderboard->scoreFor($noScore->currentPlayerUniverse)['total_points']);
        $ship->quantity = 1;
        $this->em->flush();
        $afterLoss = array_values(array_filter($leaderboard->forUniverse($player->currentPlayerUniverse), static fn (array $row): bool => $row['membership']->id === $player->currentPlayerUniverse->id))[0];
        self::assertLessThan($own['fleet_points'], $afterLoss['fleet_points']);
        self::assertSame($afterLoss['total_points'], $leaderboard->scoreFor($player->currentPlayerUniverse)['total_points']);
    }

    public function testPowerPlantActuallyIncreasesEnergyProduction(): void
    {
        $clock=$this->clock();$a=$this->player();$planet=$this->join($a);$resources=self::getContainer()->get(ResourceService::class);$resources->consume($planet,['electricity'=>1000]);$before=$resources->snapshot($planet)['electricity']['rate'];
        $q=self::getContainer()->get(QueueService::class);$q->add($a->currentPlayerUniverse,$planet,'buildings','power_plant',1,str_repeat('a',32));$clock->sleep(60);$q->synchronize($a->currentPlayerUniverse);
        self::assertGreaterThan($before,$resources->snapshot($planet)['electricity']['rate']);
    }
    public function testShellColonyLimitFollowsResearchAndUniverseCap(): void
    {
        $player = $this->player('ColonyCounter');
        $planet = $this->join($player, 'omega-1');
        $shell = self::getContainer()->get(\App\Service\Colony\GameShell::class);
        self::assertSame(1, $shell->get($player, $planet)['colonyLimit']);
        $technology = new PlayerTechnology();
        $technology->playerUniverse = $player->currentPlayerUniverse;
        $technology->slug = 'colonial_expansion';
        $technology->level = 2;
        $this->em->persist($technology);
        $this->em->flush();
        self::assertSame(3, $shell->get($player, $planet)['colonyLimit']);
        $player->currentPlayerUniverse->universe->gameSettings['limits']['max_planets'] = 2;
        $this->em->flush();
        self::assertSame(2, $shell->get($player, $planet)['colonyLimit']);
    }

    public function testGuildLeaderboardAggregatesMembersAndComputesMedian(): void
    {
        $viewer = null;
        $rows = [];
        foreach (['Alpha' => [10, 40, 90], 'Beta' => [7, 10]] as $name => $totals) {
            $guild = new \App\Entity\Guild();
            $guild->name = $name;
            foreach ($totals as $index => $total) {
                $player = $this->player('GuildScore' . $name . $index);
                $this->join($player, 'omega-1');
                $membership = $player->currentPlayerUniverse;
                $viewer ??= $membership;
                if ($index === 0) {
                    $guild->leader = $membership;
                    $guild->universe = $membership->universe;
                    $this->em->persist($guild);
                }
                $member = new \App\Entity\GuildMember();
                $member->guild = $guild;
                $member->playerUniverse = $membership;
                $this->em->persist($member);
                $rows[] = ['membership' => $membership, 'building_points' => $total - 3, 'research_points' => 1, 'fleet_points' => 2, 'total_points' => $total];
            }
        }
        $this->em->flush();
        $standings = self::getContainer()->get(LeaderboardService::class)->guildsForUniverse($viewer, $rows);
        self::assertCount(2, $standings);
        self::assertSame('Alpha', $standings[0]['guild']->name);
        self::assertSame(1, $standings[0]['rank']);
        self::assertSame(3, $standings[0]['members']);
        self::assertSame(131, $standings[0]['building_points']);
        self::assertSame(3, $standings[0]['research_points']);
        self::assertSame(6, $standings[0]['fleet_points']);
        self::assertSame(140, $standings[0]['total_points']);
        self::assertEquals(40, $standings[0]['median_points']);
        self::assertSame(17, $standings[1]['total_points']);
        self::assertEquals(8.5, $standings[1]['median_points']);
    }

    public function testProfileUpdateHashesPasswordAndPreservesMembership(): void
    {
        $a=$this->player();$this->join($a);$membership=$a->currentPlayerUniverse->id;$data=new \App\Validator\DTO\ProfileData();$data->email='new@example.test';$data->username='Nouveau Commandant';$data->currentPassword='A-test-password-2026';$data->newPassword='New-test-password-2026';
        self::getContainer()->get(\App\Service\Player\ProfileService::class)->update($a,$data);
        self::assertSame($membership,$a->currentPlayerUniverse->id);self::assertSame('new@example.test',$a->email);self::assertNotSame($data->newPassword,$a->password);self::assertTrue(self::getContainer()->get(\Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface::class)->isPasswordValid($a,$data->newPassword));
    }

    private function concurrentProcesses(Player $p,Planet $planet,array $keys): array
    {
        $processes=[];
        // Les processus restent concurrents, mais leur temps métier n'avance pas pendant leur démarrage.
        $instant=(new \DateTimeImmutable())->format('Y-m-d H:i:s.uP');
        foreach($keys as $key) { $process=new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/Support/concurrent_action.php',(string)$p->currentPlayerUniverse->id,(string)$planet->id,$key,$instant]);$process->setTimeout(30);$process->start();$processes[]=$process; }
        return array_map(fn($process)=>$process->wait(),$processes);
    }
    public function testConcurrentDoubleSubmissionChargesAndCreatesOnlyOnce(): void
    {
        $p=$this->player();$planet=$this->join($p);$key=str_repeat('a',32);
        self::assertSame([0,0],$this->concurrentProcesses($p,$planet,[$key,$key]));
        self::assertSame(1,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM queue_item'));
        self::assertSame(1,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM action_receipt'));
    }
    public function testConcurrentSpendingCannotOverdrawResourceStock(): void
    {
        $p=$this->player();$planet=$this->join($p);$universe=$p->currentPlayerUniverse->universe;
        $catalog=self::getContainer()->get(GameCatalog::class);$price=$catalog->costs($catalog->getTierForUniverse($universe,'buildings','mine_metal','basic'),1,1,'buildings')['metal'];
        $available=$price+intdiv($price,2);$expectedRemaining=$available-$price;
        $universe->gameSettings['multipliers']['resource_production']=.01;
        $metal=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal']);$metal->currentStock=$available;$metal->productionRate=0;$this->em->flush();
        $codes=$this->concurrentProcesses($p,$planet,[str_repeat('a',32),str_repeat('b',32)]);sort($codes);self::assertSame([0,10],$codes);
        self::assertSame(1,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM queue_item'));
        $remaining=(float)$this->em->getConnection()->fetchOne('SELECT current_stock FROM planet_resource WHERE id=?',[$metal->id]);self::assertGreaterThanOrEqual($expectedRemaining,$remaining);self::assertLessThan($expectedRemaining+1,$remaining);
    }

    public function testCancellationRefundsPaidCostsAndDependentsExactlyOnce():void
    {
        $this->clock();$p=$this->player();$planet=$this->join($p,'omega-1');$m=$p->currentPlayerUniverse;$q=self::getContainer()->get(QueueService::class);
        $q->add($m,$planet,'buildings','mine_metal',1,str_repeat('a',32));$q->add($m,$planet,'buildings','mine_metal',1,str_repeat('b',32));
        $items=$this->em->getRepository(QueueItem::class)->findBy([],['id'=>'ASC']);$id=$items[0]->id;
        self::assertSame(['metal'=>384,'nano'=>208,'antimatter'=>0,'hydrogen'=>0],$items[0]->paidCosts);
        $paid=['metal'=>0,'nano'=>0,'antimatter'=>0,'hydrogen'=>0];foreach($items as $item)foreach($item->paidCosts as $resource=>$amount)$paid[$resource]+=$amount;
        $resources=[];$before=[];foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$planet]) as $resource){$resources[$resource->resourceType]=$resource;$before[$resource->resourceType]=$resource->currentStock;}
        // Modifier les nouveaux prix ne doit pas changer les coûts déjà payés.
        $catalog=self::getContainer()->get(GameCatalog::class);$field=new \ReflectionProperty($catalog,'data');$data=$field->getValue($catalog);$data['buildings']['mine_metal']['cost_profiles']['basic']['metal']=99999;$field->setValue($catalog,$data);
        $q->cancel($m,$id,str_repeat('c',32));foreach($paid as $resource=>$amount)self::assertEqualsWithDelta($before[$resource]+$amount*.25,$resources[$resource]->currentStock,.000001,$resource);
        $q->cancel($m,$id,str_repeat('d',32));foreach($paid as $resource=>$amount)self::assertEqualsWithDelta($before[$resource]+$amount*.25,$resources[$resource]->currentStock,.000001,$resource);self::assertSame(0,$this->em->getRepository(QueueItem::class)->count());
    }
    public function testPriceRedistributionKeepsHistoricalPaymentsAndRefundsExactlyOnce(): void
    {
        $this->clock();$player=$this->player();$planet=$this->join($player,'omega-1');
        $membership=$player->currentPlayerUniverse;$universe=$membership->universe;
        $queue=self::getContainer()->get(QueueService::class);$catalog=self::getContainer()->get(GameCatalog::class);
        $old=['metal'=>320,'nano'=>240,'antimatter'=>0,'hydrogen'=>0];
        $universe->gameSettings['catalog_overrides']['buildings']['mine_metal']['cost_profiles']['basic']=$old;
        $this->em->flush();
        $queue->add($membership,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy([]);$finish=$item->finishAt();$id=$item->id;
        self::assertSame($old,$item->paidCosts);

        // Représenter la bascule après paiement : seul le prochain devis hérite de la nouvelle grille.
        unset($universe->gameSettings['catalog_overrides']['buildings']['mine_metal']['cost_profiles']);
        $this->em->flush();
        $definition=$catalog->getTierForUniverse($universe,'buildings','mine_metal','basic');
        self::assertSame(['metal'=>384,'nano'=>208,'antimatter'=>0,'hydrogen'=>0],$catalog->costs($definition,1,1,'buildings'));
        self::assertSame($old,$item->paidCosts);self::assertEquals($finish,$item->finishAt());
        $stocks=[];$before=[];
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$planet]) as $resource){
            $stocks[$resource->resourceType]=$resource;$before[$resource->resourceType]=$resource->currentStock;
        }
        $queue->cancel($membership,$id,str_repeat('b',32));
        foreach($old as $resource=>$amount)self::assertEqualsWithDelta($before[$resource]+.25*$amount,$stocks[$resource]->currentStock,1e-6);
        $queue->cancel($membership,$id,str_repeat('c',32));
        foreach($old as $resource=>$amount)self::assertEqualsWithDelta($before[$resource]+.25*$amount,$stocks[$resource]->currentStock,1e-6);
    }

    public function testFleetPointsUseWeightedCurrentCataloguePrices(): void
    {
        $player=$this->player();$this->join($player,'omega-1');
        $fleet=new Fleet();$fleet->playerUniverse=$player->currentPlayerUniverse;
        $ship=new FleetShip();$ship->fleet=$fleet;$ship->slug='fighter';$ship->tier='basic';$ship->quantity=1;
        // Le panneau de flotte utilise la valeur pondérée du catalogue courant.
        $scores=self::getContainer()->get(\App\Service\Player\LeaderboardService::class);
        self::assertSame(30,$scores->fleetPoints($fleet,[$ship]));
        $ship->quantity=100;
        self::assertSame(3000,$scores->fleetPoints($fleet,[$ship]));
    }

    public function testCancellationRefundRespectsStorageCapacity():void
    {
        $this->clock();$p=$this->player();$planet=$this->join($p,'omega-1');$q=self::getContainer()->get(QueueService::class);$q->add($p->currentPlayerUniverse,$planet,'buildings','mine_metal',1,str_repeat('a',32));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy([]);$metal=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'metal']);$metal->currentStock=9999;$this->em->flush();
        $q->cancel($p->currentPlayerUniverse,$item->id,str_repeat('b',32));self::assertSame(10000.0,$metal->currentStock);
    }
    public function testCatalogueSheetsUseDiscountedCostsAndSeparateDefenseStocksByRank():void
    {
        $player=$this->player();$planet=$this->join($player);
        foreach(['nanomaterial_synthesis','naval_engineering'] as $slug)foreach(GameCatalog::TIERS as $tier){
            $tech=new PlayerTechnology();$tech->playerUniverse=$player->currentPlayerUniverse;$tech->slug=$slug;$tech->tier=$tier;$tech->level=25;$this->em->persist($tech);
        }
        foreach(['basic'=>3,'intermediate'=>7] as $tier=>$quantity){
            $defense=new PlanetDefense();$defense->planet=$planet;$defense->slug='ground_turret_anti_light';$defense->tier=$tier;$defense->quantity=$quantity;$this->em->persist($defense);
        }
        $this->em->flush();$data=self::getContainer()->get(\App\Service\Colony\ColonyView::class)->data($player->currentPlayerUniverse,$planet,section:'buildings');
        $catalog=self::getContainer()->get(GameCatalog::class);
        foreach($data['cards']['buildings'] as $card)if($card['definition']['slug']==='mine_metal'&&$card['tier']==='basic'){
            $base=$catalog->costs($card['definition'],1,1,'buildings');
            self::assertSame((int)ceil($base['metal']*.6),$card['costs']['metal']);
        }
        // These ranks can be locked: enable the catalogue preference before reading them.
        $player->preferences['showLockedItems']=true;$this->em->flush();$data=self::getContainer()->get(\App\Service\Colony\ColonyView::class)->data($player->currentPlayerUniverse,$planet,section:'defenses');
        $quantities=[];foreach($data['cards']['defenses'] as $card)if($card['definition']['slug']==='ground_turret_anti_light')$quantities[$card['tier']]=$card['quantity'];
        self::assertSame(['basic'=>3,'intermediate'=>7,'superior'=>0],$quantities);
    }

    public function testResourceStripMetadataReflectsProtectionAndActualFactoryProductivity():void
    {
        $this->clock();$player=$this->player();$planet=$this->join($player);
        foreach(['mine_metal'=>100,'mine_nano'=>2,'mine_hydrogen'=>2,'mine_antimatter'=>10,'storage_metal'=>1] as $slug=>$level){
            $building=new PlanetBuilding();$building->planet=$planet;$building->slug=$slug;$building->level=$level;$this->em->persist($building);
        }
        $storage=new PlanetBuilding();$storage->planet=$planet;$storage->slug='storage_metal';$storage->tier='intermediate';$storage->level=2;$this->em->persist($storage);
        $antimatter=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'antimatter']);$antimatter->currentStock=1000;
        $this->em->flush();$service=self::getContainer()->get(ResourceService::class);
        $snapshot=$service->snapshot($planet);
        self::assertEqualsWithDelta(36275.625,$snapshot['metal']['protectedCapacity'],.000001);
        self::assertSame(100.0,$snapshot['metal']['productivity']);
        self::assertSame(100.0,$snapshot['antimatter']['productivity']);
        self::assertNull($snapshot['electricity']['productivity']);
        $electricity=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'electricity']);
        $electricity->currentStock=0;$this->em->flush();$snapshot=$service->snapshot($planet);
        self::assertLessThan(100,$snapshot['metal']['productivity']);
        self::assertEqualsWithDelta($snapshot['metal']['productivity'],$snapshot['nano']['productivity'],.000001);
        self::assertLessThan($service->rate($planet,'metal',0,['mine_metal'=>['basic'=>100]]),$snapshot['metal']['rate']);
        $power=new PlanetBuilding();$power->planet=$planet;$power->slug='power_plant';$power->level=100;$this->em->persist($power);
        $hydrogen=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$planet,'resourceType'=>'hydrogen']);$hydrogen->currentStock=0;
        $this->em->flush();$snapshot=$service->snapshot($planet);
        self::assertSame(100.0,$snapshot['metal']['productivity']);
        self::assertLessThan(100,$snapshot['antimatter']['productivity']);
    }

    public function testCatalogueBenefitsMatchActualProductionAndResearchDependencies():void
    {
        $p=$this->player();$planet=$this->join($p);$insights=self::getContainer()->get(\App\Service\Colony\CatalogueInsights::class);$catalog=self::getContainer()->get(\App\Service\Catalog\GameCatalog::class);
        self::assertArrayNotHasKey('mine_energy',$catalog->all('buildings'));
        $benefit=$insights->benefits($catalog->get('buildings','power_plant'),'buildings',1,$planet,[],[])[0];
        $resources=self::getContainer()->get(ResourceService::class);self::assertEqualsWithDelta($resources->rate($planet,'electricity',0,['power_plant'=>1])*3600,$benefit['after'],.000001);self::assertGreaterThan($benefit['before'],$benefit['after']);
        $unlocks=$insights->unlocks('technologies','naval_engineering',3);self::assertContains('vector_propulsion',array_column($unlocks,'slug'));
        $tree=$insights->tree(['lab'=>4],['engineering_foundations'=>5,'naval_engineering'=>5]);$nodes=array_merge(...array_values($tree));$propulsion=array_values(array_filter($nodes,fn($n)=>$n['definition']['slug']==='vector_propulsion'))[0];self::assertTrue($propulsion['available']);
        $tree=$insights->tree([],['engineering_foundations'=>5,'naval_engineering'=>5]);$nodes=array_merge(...array_values($tree));$propulsion=array_values(array_filter($nodes,fn($n)=>$n['definition']['slug']==='vector_propulsion'))[0];self::assertFalse($propulsion['available']);
    }

    public function testTechnologyTreeIncludesEveryCategoryAndOrdersAllPrerequisites():void
    {
        $insights=self::getContainer()->get(\App\Service\Colony\CatalogueInsights::class);
        $tree=$insights->tree([],[]);$nodes=array_merge(...array_values($tree));
        $byKey=array_column($nodes,null,'key');
        self::assertEqualsCanonicalizing(['buildings','technologies','ships','defenses'],array_values(array_unique(array_column($nodes,'group'))));
        self::assertContains('buildings:lab-basic',$byKey['technologies:vector_propulsion-basic']['parents']);
        self::assertContains('buildings:shipyard-basic',$byKey['ships:cruiser-basic']['parents']);
        self::assertContains('buildings:shipyard-basic',$byKey['ships:fighter-basic']['parents']);
        foreach($byKey as $node)foreach($node['parents'] as $parent){
            self::assertArrayHasKey($parent,$byKey);
            self::assertLessThan($node['depth'],$byKey[$parent]['depth']);
        }
    }

    public function testSpyMissionConsumesAllProbesAndKeepsReportPrivate(): void
    {
        $clock = $this->clock();
        $sender = $this->player('SpySender');
        $origin = $this->join($sender);
        $targetOwner = $this->player('SpyTarget');
        $this->join($targetOwner);
        $target = null;
        foreach ($this->em->getRepository(\App\Entity\Planet::class)->findBy(['owner' => null, 'npcPlanet' => false]) as $candidate) {
            if ($candidate->solarSystem->galaxy->universe->id === $sender->currentPlayerUniverse->universe->id) { $target = $candidate; break; }
        }
        self::assertNotNull($target);
        $fleetStock = $this->ships($origin, ['probe' => 1]);
        $discovery = $this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $sender->currentPlayerUniverse, 'solarSystem' => $target->solarSystem]);
        if (!$discovery) { $discovery = new \App\Entity\PlayerDiscovery(); $discovery->playerUniverse = $sender->currentPlayerUniverse; $discovery->solarSystem = $target->solarSystem; $this->em->persist($discovery); }
        foreach ([['tactical_intelligence', 2], ['signature_masking', 5]] as [$slug, $level]) {
            $technology = new PlayerTechnology();
            $technology->playerUniverse = $sender->currentPlayerUniverse;
            $technology->slug = $slug;
            $technology->level = $level;
            $this->em->persist($technology);
        }
        foreach ($this->em->getRepository(\App\Entity\Fleet::class)->findBy(['homePlanet' => $target, 'status' => 'idle']) as $localFleet) {
            $localProbe = $this->em->getRepository(\App\Entity\FleetShip::class)->findOneBy(['fleet' => $localFleet, 'slug' => 'probe']);
            if ($localProbe) $localProbe->quantity = 0;
        }
        $this->em->flush();
        $hydrogen=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$origin,'resourceType'=>'hydrogen']);$hydrogen->currentStock=1000000;$this->em->flush();
        // Le tirage dépasse le risque de 25 % puis donne la composition exacte.
        self::getContainer()->set(EspionageMissionRandom::class, new FixedEspionageRandom(0));
        $service = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $service->send($sender->currentPlayerUniverse, $origin, 'spy', $target->id, ['probe' => 1], 1, [], str_repeat('e', 32));
        $spyFleet = $this->em->getRepository(\App\Entity\Fleet::class)->findOneBy(['playerUniverse' => $sender->currentPlayerUniverse, 'status' => 'traveling', 'mission' => 'spy']);
        self::assertNotNull($spyFleet);
        $arrival=$this->em->getRepository(OutboxMessage::class)->findOneBy(['kind'=>'fleet','targetId'=>$spyFleet->id,'token'=>$spyFleet->dispatchToken]);
        self::assertNotNull($arrival,'Le départ doit programmer son arrivée.');
        self::assertNotSame('',$spyFleet->dispatchToken);
        self::assertEquals($spyFleet->arrivalAt,$arrival->dueAt);
        $clock->sleep($spyFleet->travelSeconds + 1);
        $service->arrive($spyFleet->id, $spyFleet->dispatchToken);

        $report = $this->em->getRepository(\App\Entity\EspionageReport::class)->findOneBy(['sender' => $sender->currentPlayerUniverse]);
        self::assertNotNull($report);
        self::assertSame('success', $report->result);
        self::assertSame('Planète libre', $report->targetOwnerName);
        self::assertSame(1, $this->em->getRepository(\App\Entity\PlayerBoost::class)->count(['playerUniverse' => $sender->currentPlayerUniverse, 'sourceType' => 'risk_mission']));
        self::assertSame(25, $report->detectionChance);
        self::assertSame(1, $report->probesSent);
        self::assertSame(3, $report->intelCategories);
        self::assertSame('exact', $report->snapshot['detail']);
        self::assertSame(['detail', 'resources', 'fleets', 'defenses'], array_keys($report->snapshot));
        self::assertSame(0, $this->em->getRepository(\App\Entity\FleetShip::class)->findOneBy(['fleet' => $spyFleet, 'slug' => 'probe'])->quantity);
        self::assertSame('completed', $spyFleet->status);
        $reader = self::getContainer()->get(\App\Service\Fleet\EspionageReportReader::class);
        self::assertSame($report->id, $reader->findVisible($sender->currentPlayerUniverse, $report->id)?->id);
        self::assertNull($reader->findVisible($targetOwner->currentPlayerUniverse, $report->id));
        self::assertSame('idle', $fleetStock->status);
    }

    /** Deux commandants du même univers, une cible découverte et assez de carburant pour les deux vols. */
    private function prepareSpyFlights(int $probeCount): array
    {
        $clock = $this->clock();
        $sender = $this->player('SortieSonde');
        $origin = $this->join($sender);
        $defender = $this->player('CibleSonde');
        $target = $this->join($defender);
        $member = $sender->currentPlayerUniverse;
        $this->ships($origin, ['probe' => $probeCount]);
        $this->ships($target, ['fighter' => 7]);
        if (!$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $member, 'solarSystem' => $target->solarSystem])) {
            $discovery = new \App\Entity\PlayerDiscovery();
            $discovery->playerUniverse = $member;
            $discovery->solarSystem = $target->solarSystem;
            $this->em->persist($discovery);
        }
        $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $origin, 'resourceType' => 'hydrogen'])->currentStock = 100000;
        $this->em->flush();
        return [$clock, $member, $origin, $target, $defender->currentPlayerUniverse];
    }

    public function testSpyArrivalRetryAfterRollbackKeepsItsPrivateDraws(): void
    {
        [$clock, $member, $origin, $target] = $this->prepareSpyFlights(1);
        $service = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $service->send($member, $origin, 'spy', $target->id, ['probe' => 1], 1, [], str_repeat('c', 32));
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['playerUniverse' => $member, 'mission' => 'spy']);
        $id = $fleet->id;
        $token = $fleet->dispatchToken;
        $clock->sleep($fleet->travelSeconds + 1);
        $reports = $this->em->getRepository(\App\Entity\EspionageReport::class);
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $service->arrive($id, $token);
            $first = $reports->findOneBy(['sender' => $member]);
            $expected = [$first->result, $first->snapshot];
        } finally {
            // Le worker perd toute la première tentative après production du rapport.
            $connection->rollBack();
            $this->em->clear();
        }
        self::assertSame(0, $reports->count(['sender' => $member]));
        self::assertSame(1, $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $id, 'slug' => 'probe'])->quantity);
        $service->arrive($id, $token);
        $report = $reports->findOneBy(['sender' => $member]);
        self::assertEquals($expected, [$report->result, $report->snapshot]);
        $service->arrive($id, $token);
        self::assertSame(1, $reports->count(['sender' => $member]));
        self::assertSame(0, $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $id, 'slug' => 'probe'])->quantity);
    }

    public function testConcurrentSpyMissionsAndDuplicateArrivalAreIndependent(): void
    {
        [$clock, $member, $origin, $target, $defender] = $this->prepareSpyFlights(2);
        $service = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        foreach (['a', 'b'] as $key) {
            $service->send($member, $origin, 'spy', $target->id, ['probe' => 1], 1, [], str_repeat($key, 32));
        }
        $flights = $this->em->getRepository(Fleet::class)->findBy(['playerUniverse' => $member, 'mission' => 'spy'], ['id' => 'ASC']);
        self::assertCount(2, $flights);
        $clock->sleep(max($flights[0]->travelSeconds, $flights[1]->travelSeconds) + 1);
        $barrier = sys_get_temp_dir().'/spy-'.bin2hex(random_bytes(12));
        $workers = [];
        try {
            foreach ([[$flights[0], 50], [$flights[0], 50], [$flights[1], 30]] as [$fleet, $seed]) {
                $worker = new \Symfony\Component\Process\Process([
                    PHP_BINARY, dirname(__DIR__).'/Support/concurrent_spy_arrival.php', (string) $fleet->id,
                    $fleet->dispatchToken, $clock->now()->format(DATE_ATOM), (string) $seed, $barrier,
                ]);
                $worker->start();
                $workers[] = $worker;
            }
            foreach ($workers as $worker) {
                self::assertTrue($worker->waitUntil(static fn ($type, $output) => str_contains($output, 'ready')), $worker->getErrorOutput());
            }
            touch($barrier);
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            }
            $draws = static fn ($worker) => (int) substr(trim($worker->getOutput()), strlen("ready\n"));
            self::assertEqualsCanonicalizing([0, 1], [$draws($workers[0]), $draws($workers[1])]);
            self::assertSame(1, $draws($workers[2]));
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
            if (is_file($barrier)) {
                unlink($barrier);
            }
        }
        $this->em->clear();
        $reports = $this->em->getRepository(\App\Entity\EspionageReport::class)->findBy(['sender' => $member]);
        self::assertCount(2, $reports);
        self::assertEqualsCanonicalizing(['detected', 'success'], array_column($reports, 'result'));
        $alerts = $this->em->getRepository(Notification::class)->findBy(['recipient' => $defender]);
        self::assertCount(1, array_filter($alerts, static fn ($item) => str_contains($item->message, 'Sondes d’espionnage détectées')));
        foreach ($flights as $fleet) {
            self::assertSame('completed', $this->em->find(Fleet::class, $fleet->id)->status);
            self::assertSame(0, $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => 'probe'])->quantity);
        }
        $exact = array_values(array_filter($reports, static fn ($report) => $report->result === 'success'))[0];
        $simulation = self::getContainer()->get(\App\Service\Combat\PlayerCombatSimulation::class);
        self::assertSame(['ships' => ['fighter' => ['basic' => 7]], 'defenses' => []], $simulation->intel($member, $exact->id)['forces']);
    }

    public function testMixedSpyArrivalUsesWeightedBaseConsumesEveryRankAndIsIdempotent(): void
    {
        $clock=$this->clock();$sender=$this->player('RankedSpy');$origin=$this->join($sender);
        $defender=$this->player('RankedTarget');$target=$this->join($defender);
        $stock=$this->ships($origin,['probe'=>4]);$superior=new FleetShip();$superior->fleet=$stock;$superior->slug='probe';$superior->tier='superior';$superior->quantity=1;$this->em->persist($superior);
        $discovery=new \App\Entity\PlayerDiscovery();$discovery->playerUniverse=$sender->currentPlayerUniverse;$discovery->solarSystem=$target->solarSystem;
        if(!$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse'=>$sender->currentPlayerUniverse,'solarSystem'=>$target->solarSystem])) $this->em->persist($discovery);
        $hydrogen=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$origin,'resourceType'=>'hydrogen']);$hydrogen->currentStock=1000000;$this->em->flush();
        self::getContainer()->set(EspionageMissionRandom::class, new FixedEspionageRandom(30));
        $service=self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $service->send($sender->currentPlayerUniverse,$origin,'spy',$target->id,['probe'=>['basic'=>4,'superior'=>1]],1,[],str_repeat('c',32));
        $fleet=$this->em->getRepository(Fleet::class)->findOneBy(['playerUniverse'=>$sender->currentPlayerUniverse,'mission'=>'spy','status'=>'traveling']);
        $token=$fleet->dispatchToken;$clock->sleep($fleet->travelSeconds+1);$service->arrive($fleet->id,$token);
        $report=$this->em->getRepository(\App\Entity\EspionageReport::class)->findOneBy(['sender'=>$sender->currentPlayerUniverse]);
        self::assertSame(50,$report->detectionChance);self::assertSame('success',$report->result);self::assertSame(5,$report->probesSent);
        self::assertSame(3,$report->intelCategories);self::assertSame(['detail','resources','fleets','defenses'],array_keys($report->snapshot));
        foreach($this->em->getRepository(FleetShip::class)->findBy(['fleet'=>$fleet]) as $probe) self::assertSame(0,$probe->quantity);
        self::assertSame('completed',$fleet->status);
        $service->arrive($fleet->id,$token);
        self::assertSame(1,$this->em->getRepository(\App\Entity\EspionageReport::class)->count(['sender'=>$sender->currentPlayerUniverse]));
        self::assertSame(1,$this->em->getRepository(\App\Entity\PlayerBoost::class)->count(['playerUniverse'=>$sender->currentPlayerUniverse,'sourceType'=>'risk_mission']));
    }

    public function testSpyDefensiveProbesCountEveryRankInDefenseAndOrbitWithExistingTechnologyWeights(): void
    {
        $sender=$this->player('ProtectedSpy');$origin=$this->join($sender);
        $defender=$this->player('ProtectedTarget');$target=$this->join($defender);
        $ally=$this->player('ProtectedAlly');$allyHome=$this->join($ally);
        $this->ships($target,['probe'=>4]);
        foreach([['orbiting','superior',93],['defending','intermediate',3],['returning','basic',10000],['traveling','basic',10000]] as [$status,$tier,$quantity]) {
            $support=new Fleet();$support->playerUniverse=$ally->currentPlayerUniverse;$support->homePlanet=$allyHome;$support->destination=$target;$support->status=$status;$this->em->persist($support);
            $probe=new FleetShip();$probe->fleet=$support;$probe->slug='probe';$probe->tier=$tier;$probe->quantity=$quantity;$this->em->persist($probe);
        }
        $fleet=new Fleet();$fleet->playerUniverse=$sender->currentPlayerUniverse;$fleet->homePlanet=$origin;$fleet->destination=$target;$fleet->mission='spy';$this->em->persist($fleet);
        $sent=new FleetShip();$sent->fleet=$fleet;$sent->slug='probe';$sent->tier='superior';$sent->quantity=1;$this->em->persist($sent);$this->em->flush();
        self::getContainer()->set(EspionageMissionRandom::class, new FixedEspionageRandom(30));
        $service=self::getContainer()->get(\App\Service\Fleet\EspionageService::class);
        self::assertSame(100,self::getContainer()->get(\App\Repository\GameRepository::class)->espionageLocalProbeCount($target));
        $report=$service->resolve($fleet,1);self::assertSame(50,$report->detectionChance);self::assertSame(50,100-$report->detectionChance);
        self::assertSame('success',$report->result);self::assertSame(5,$report->intelCategories);self::assertSame('complete',$report->snapshot['detail']);
        foreach([[$defender,'intelligence_countermeasures','basic'],[$defender,'intelligence_countermeasures','intermediate'],[$defender,'intelligence_countermeasures','superior'],[$sender,'signature_masking','intermediate'],[$sender,'signature_masking','superior']] as [$player,$slug,$tier]) {
            $technology=new PlayerTechnology();$technology->playerUniverse=$player->currentPlayerUniverse;$technology->slug=$slug;$technology->tier=$tier;$technology->level=1;$this->em->persist($technology);
        }
        $this->em->flush();$weighted=$service->resolve($fleet,1);
        self::assertSame(4,$weighted->targetCounterEspionageLevel);self::assertSame(55,$weighted->detectionChance);
        self::assertSame(0,$weighted->senderEspionageLevel);self::assertSame(0,$weighted->targetEspionageLevel);
    }

    public function testSuperiorSpyAtResearchCapsAndWithAnEffectiveLead(): void
    {
        $sender = $this->player('MaxSpy');
        $origin = $this->join($sender);
        $defender = $this->player('MaxCounter');
        $target = $this->join($defender);
        $fleet = new Fleet();
        $fleet->playerUniverse = $sender->currentPlayerUniverse;
        $fleet->homePlanet = $origin;
        $fleet->destination = $target;
        $fleet->mission = 'spy';
        $this->em->persist($fleet);
        $probe = new FleetShip();
        $probe->fleet = $fleet;
        $probe->slug = 'probe';
        $probe->tier = 'superior';
        $probe->quantity = 1;
        $this->em->persist($probe);
        $defenderBasic = [];
        foreach ([[$sender, 'signature_masking'], [$defender, 'intelligence_countermeasures'], [$sender, 'tactical_intelligence'], [$defender, 'tactical_intelligence']] as [$player, $slug]) {
            foreach (GameCatalog::TIERS as $tier) {
                $technology = new PlayerTechnology();
                $technology->playerUniverse = $player->currentPlayerUniverse;
                $technology->slug = $slug;
                $technology->tier = $tier;
                $technology->level = 5;
                $this->em->persist($technology);
                if ($player === $defender && $tier === 'basic') {
                    $defenderBasic[] = $technology;
                }
            }
        }
        $this->em->flush();
        self::getContainer()->set(EspionageMissionRandom::class, new FixedEspionageRandom(30));
        $spy = self::getContainer()->get(\App\Service\Fleet\EspionageService::class);
        $report = $spy->resolve($fleet, 1);
        self::assertSame(19, $report->senderEspionageLevel);
        self::assertSame(19, $report->targetEspionageLevel);
        self::assertSame(30, $report->detectionChance);
        self::assertSame('complete', $report->snapshot['detail']);
        foreach ($defenderBasic as $research) {
            $research->level -= 2;
        }
        $this->em->flush();
        $report = $spy->resolve($fleet, 1);
        self::assertSame(17, $report->targetEspionageLevel);
        self::assertSame(20, $report->detectionChance);
    }

    public function testSpySnapshotUsesTheTargetUniverseCatalogueForEveryCategory(): void
    {
        $player = $this->player('SpySnapshot');
        $planet = $this->join($player);
        $universe = $planet->solarSystem->galaxy->universe;
        $entries = [
            'buildings' => 'mine_metal',
            'technologies' => 'tactical_intelligence',
            'ships' => 'fighter',
            'defenses' => 'ground_turret_anti_light',
        ];
        foreach ($entries as $group => $slug) {
            $universe->gameSettings['catalog_overrides'][$group][$slug]['tier_labels']['basic'] = 'Rapport ' . $group;
        }
        $building = new PlanetBuilding();
        $building->planet = $planet;
        $building->slug = 'mine_metal';
        $building->level = 1;
        $this->em->persist($building);
        $technology = new PlayerTechnology();
        $technology->playerUniverse = $player->currentPlayerUniverse;
        $technology->slug = 'tactical_intelligence';
        $technology->level = 1;
        $this->em->persist($technology);
        $this->ships($planet, ['fighter' => 2]);
        $defense = new PlanetDefense();
        $defense->planet = $planet;
        $defense->slug = 'ground_turret_anti_light';
        $defense->quantity = 3;
        $this->em->persist($defense);
        $this->em->flush();

        // Vérifie toutes les catégories sans dépendre du tirage de détection.
        $service = self::getContainer()->get(\App\Service\Fleet\EspionageService::class);
        $snapshot = new \ReflectionMethod($service, 'snapshot')->invoke($service, $planet, 'complete');
        self::assertSame('Rapport buildings', $snapshot['buildings']['mine_metal']['basic']['label']);
        self::assertSame('Rapport technologies', $snapshot['research']['tactical_intelligence']['basic']['label']);
        self::assertSame('Rapport ships', $snapshot['fleets']['fighter:basic']['label']);
        self::assertSame(2, $snapshot['fleets']['fighter:basic']['quantity']);
        self::assertSame('Rapport defenses', $snapshot['defenses']['ground_turret_anti_light:basic']['label']);
        self::assertSame(3, $snapshot['defenses']['ground_turret_anti_light:basic']['quantity']);
    }

    public function testDetectedSpyMissionAlertsTargetAndStoresOnlyStocksAndPresence(): void
    {
        $clock = $this->clock();
        $sender = $this->player('CaughtSpy');
        $origin = $this->join($sender);
        $targetOwner = $this->player('CounterSpy');
        $target = $this->join($targetOwner);
        $this->ships($origin, ['probe' => 2]);
        $originHydrogen=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$origin,'resourceType'=>'hydrogen']);$originHydrogen->currentStock=100000;$this->em->flush();
        $localFleet = $this->ships($target, ['probe' => 20]);
        $observer = $this->player('OrbitalWitness');
        $observerHome = $this->join($observer);
        $contract = new \App\Entity\AllianceContract();
        $contract->playerA = $contract->proposer = $targetOwner->currentPlayerUniverse;
        $contract->playerB = $observer->currentPlayerUniverse;
        $contract->status = 'accepted';
        $this->em->persist($contract);
        foreach (['defend' => 'defending', 'orbit' => 'orbiting'] as $mission => $status) {
            $witness = $this->ships($observerHome, ['fighter' => 1]);
            $witness->destination = $target;
            $witness->mission = $mission;
            $witness->status = $status;
            $witness->departureAt = $clock->now();
            $witness->arrivalAt = $clock->now()->modify('+1 day');
        }
        $this->em->flush();
        $discovery = $this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $sender->currentPlayerUniverse, 'solarSystem' => $target->solarSystem]);
        if (!$discovery) { $discovery = new \App\Entity\PlayerDiscovery(); $discovery->playerUniverse = $sender->currentPlayerUniverse; $discovery->solarSystem = $target->solarSystem; $this->em->persist($discovery); }
        $counter = new PlayerTechnology();
        $counter->playerUniverse = $targetOwner->currentPlayerUniverse;
        $counter->slug = 'intelligence_countermeasures';
        $counter->level = 5;
        $this->em->persist($counter);
        $this->em->flush();
        self::getContainer()->set(EspionageMissionRandom::class, new FixedEspionageRandom(50));
        $service = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $service->send($sender->currentPlayerUniverse, $origin, 'spy', $target->id, ['probe' => 2], 1, [], str_repeat('a', 32));
        $spyFleet = $this->em->getRepository(\App\Entity\Fleet::class)->findOneBy(['playerUniverse' => $sender->currentPlayerUniverse, 'status' => 'traveling', 'mission' => 'spy']);
        self::assertNotNull($spyFleet);
        $clock->sleep($spyFleet->travelSeconds + 1);
        $service->arrive($spyFleet->id, $spyFleet->dispatchToken);

        $report = $this->em->getRepository(\App\Entity\EspionageReport::class)->findOneBy(['sender' => $sender->currentPlayerUniverse]);
        self::assertNotNull($report);
        self::assertSame('detected',$report->result);
        self::assertSame($targetOwner->username, $report->targetOwnerName);
        $discovered = $this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $targetOwner->currentPlayerUniverse, 'solarSystem' => $origin->solarSystem]);
        self::assertSame($discovered ? $sender->username : null, $report->identifiedSenderName);
        $unread = self::getContainer()->get(\App\Repository\ReportNoticeRepository::class);
        self::assertSame(1, $unread->count($sender->currentPlayerUniverse));
        self::assertSame(1, $unread->count($targetOwner->currentPlayerUniverse));
        $reader = self::getContainer()->get(\App\Service\Fleet\EspionageReportReader::class);
        self::assertSame($report, $reader->findVisible($targetOwner->currentPlayerUniverse, $report->id));
        $service->arrive($spyFleet->id, $spyFleet->dispatchToken);
        self::assertSame(1, $unread->count($targetOwner->currentPlayerUniverse));
        $notice = $this->em->getRepository(\App\Entity\DiplomaticReport::class)->findOneBy(['recipient' => $observer->currentPlayerUniverse]);
        self::assertSame('spy_presence', $notice?->subject);
        self::assertSame($target->coordinates(), $notice->location);
        self::assertNull($reader->findVisible($observer->currentPlayerUniverse, $report->id));
        self::assertSame(['count' => 1, 'urgent' => true], $unread->summary($observer->currentPlayerUniverse));
        self::assertSame(80, $report->detectionChance);
        self::assertSame(2, $report->probesSent);
        self::assertSame(['detail', 'resources', 'presence'], array_keys($report->snapshot));
        self::assertSame(true, $report->snapshot['presence']['fleets']);
        self::assertSame(false, $report->snapshot['presence']['defenses']);
        self::assertSame(['label', 'stock'], array_keys($report->snapshot['resources']['metal']));
        $simulation = self::getContainer()->get(\App\Service\Combat\PlayerCombatSimulation::class);
        $intel = $simulation->intel($sender->currentPlayerUniverse, $report->id);
        self::assertSame(['defenses' => []], $intel['forces']);
        self::assertSame(1, $report->intelCategories);
        self::assertSame('completed', $spyFleet->status);
        self::assertSame(0, $this->em->getRepository(\App\Entity\FleetShip::class)->findOneBy(['fleet' => $spyFleet, 'slug' => 'probe'])->quantity);
        $alerts = $this->em->getRepository(\App\Entity\Notification::class)->findBy(['recipient' => $targetOwner->currentPlayerUniverse]);
        if ($report->result === 'detected') self::assertNotEmpty(array_filter($alerts, static fn ($notification): bool => str_contains($notification->message, 'Sondes d’espionnage détectées')));
        self::assertSame('idle', $localFleet->status);
    }


    #[\PHPUnit\Framework\Attributes\DataProvider('npcSpyDetailCases')]
    public function testNpcSpyReportUsesTheDevelopedGarrisonAndItsCounterTechnology(int $seed, string $detail, bool $ranked = false): void
    {
        $clock = $this->clock();
        $sender = $this->player('NpcSpy');
        $origin = $this->join($sender);
        $this->ships($origin, ['probe' => 2]);
        $originHydrogen=$this->em->getRepository(PlanetResource::class)->findOneBy(['planet'=>$origin,'resourceType'=>'hydrogen']);$originHydrogen->currentStock=100000;$this->em->flush();
        $target = null;
        foreach ($this->em->getRepository(\App\Entity\Planet::class)->findBy(['owner' => null, 'npcPlanet' => true]) as $candidate) {
            if ($candidate->solarSystem->galaxy->universe->id === $sender->currentPlayerUniverse->universe->id) { $target = $candidate; break; }
        }
        self::assertNotNull($target);
        $target->conquestLevel = 5;
        self::getContainer()->get(\App\Service\Universe\PlanetNpcSeeder::class)->seed($target);
        $target->npcDevelopment['research']['intelligence_countermeasures'] = $ranked ? ['intermediate' => 3] : 4;
        $target->npcDevelopment['research']['tactical_intelligence'] = 0;
        $local = new \App\Entity\PlanetNpcShip();
        $local->planet = $target;
        $local->slug = 'probe';
        $local->quantity = 3;
        $this->em->persist($local);
        $discovery = $this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $sender->currentPlayerUniverse, 'solarSystem' => $target->solarSystem]);
        if (!$discovery) { $discovery = new \App\Entity\PlayerDiscovery(); $discovery->playerUniverse = $sender->currentPlayerUniverse; $discovery->solarSystem = $target->solarSystem; $this->em->persist($discovery); }
        $this->em->flush();
        self::getContainer()->set(EspionageMissionRandom::class, new FixedEspionageRandom($seed));
        $service = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $service->send($sender->currentPlayerUniverse, $origin, 'spy', $target->id, ['probe' => 2], 1, [], str_repeat('b', 32));
        $fleet = $this->em->getRepository(\App\Entity\Fleet::class)->findOneBy(['playerUniverse' => $sender->currentPlayerUniverse, 'status' => 'traveling', 'mission' => 'spy']);
        self::assertNotNull($fleet);
        $clock->sleep($fleet->travelSeconds + 1);
        $service->arrive($fleet->id, $fleet->dispatchToken);

        $report = $this->em->getRepository(\App\Entity\EspionageReport::class)->findOneBy(['sender' => $sender->currentPlayerUniverse]);
        self::assertNotNull($report);
        self::assertSame($detail === 'masked' ? 'detected' : 'success', $report->result);
        self::assertSame($detail, $report->snapshot['detail']);
        self::assertSame(4, $report->targetCounterEspionageLevel);
        self::assertSame(71, $report->detectionChance); // 50 + 20 + 1, sans tranche de cinq sondes locales.
        self::assertArrayHasKey('resources', $report->snapshot);
        if ($detail === 'complete') {
            $tier = $ranked ? 'intermediate' : 'basic';
            self::assertSame($ranked ? 3 : 4, $report->snapshot['research']['intelligence_countermeasures'][$tier]['level']);
        } else {
            self::assertArrayNotHasKey('research', $report->snapshot);
        }
        if ($detail === 'masked') {
            self::assertTrue($report->snapshot['presence']['fleets']);
            self::assertArrayNotHasKey('fleets', $report->snapshot);
        } else {
            self::assertSame(3, $report->snapshot['fleets']['probe:basic']['quantity']);
        }
        self::assertTrue($target->npcGarrisonInitialized);
        self::assertGreaterThan(0, $this->em->getRepository(\App\Entity\PlanetNpcShip::class)->count(['planet' => $target]));
        self::assertSame(0, $this->em->getRepository(\App\Entity\FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => 'probe'])->quantity);
    }

    public static function npcSpyDetailCases(): iterable
    {
        yield 'recherche intermédiaire' => [25, 'complete', true];
        yield 'détecté' => [50, 'masked']; // Jet de détection : 5, pour un seuil de 71.
        yield 'composition exacte' => [30, 'exact']; // Jets : 98 puis 38, seuil de détail 10.
        yield 'rapport complet' => [25, 'complete']; // Jets : 93 puis 7.
    }


    public function testSpyQuoteRejectsOwnedTargetsAndAnyEscortShip(): void
    {
        $sender = $this->player('SpyRules');
        $origin = $this->join($sender);
        $ownedTarget = $this->secondPlanet($sender);
        $other = $this->player('SpyRulesTarget');
        $this->join($other);
        $foreignTarget = null;
        foreach ($this->em->getRepository(\App\Entity\Planet::class)->findBy(['owner' => null, 'npcPlanet' => false]) as $candidate) {
            if ($candidate->solarSystem->galaxy->universe->id === $other->currentPlayerUniverse->universe->id) { $foreignTarget = $candidate; break; }
        }
        self::assertNotNull($foreignTarget);
        $foreignTarget->owner = $other->currentPlayerUniverse;
        self::getContainer()->get(ResourceService::class)->initialize($foreignTarget);
        $this->ships($origin, ['probe' => 1, 'fighter' => 1]);
        $discovery = $this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $sender->currentPlayerUniverse, 'solarSystem' => $foreignTarget->solarSystem]);
        if (!$discovery) { $discovery = new \App\Entity\PlayerDiscovery(); $discovery->playerUniverse = $sender->currentPlayerUniverse; $discovery->solarSystem = $foreignTarget->solarSystem; $this->em->persist($discovery); }
        $this->em->flush();
        $service = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        try {
            $service->quote($sender->currentPlayerUniverse, $origin, 'spy', $ownedTarget->id, ['probe' => 1], 1);
            self::fail('L’espionnage d’une planète détenue par l’émetteur doit être refusé.');
        } catch (\DomainException) {}
        try {
            $service->quote($sender->currentPlayerUniverse, $origin, 'spy', $foreignTarget->id, ['probe' => 1, 'fighter' => 1], 1);
            self::fail('Une escorte ne doit pas être acceptée pour l’espionnage.');
        } catch (\DomainException) {}
    }
    public function testUniverseMetricsSeparateUniversesAndNeverMaterializeProgression(): void
    {
        $clock = $this->clock();
        $first = $this->player('MetricsOne');
        $planet = $this->join($first);
        $second = $this->player('MetricsTwo');
        $this->join($second);
        $membership = $first->currentPlayerUniverse;
        $membership->joinedAt = $clock->now()->modify('-1 hour');
        $membership->lastRecoveryProtectionAt = $clock->now()->modify('-10 minutes');
        $membership->recoveryProtectedUntil = $clock->now()->modify('+1 hour');
        $second->currentPlayerUniverse->joinedAt = $clock->now()->modify('-3 hours');
        $foreign = new PlayerUniverse();
        $foreign->player = $first;
        $foreign->universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        $foreign->joinedAt = $clock->now()->modify('-1 year');
        $foreign->recoveryProtectedUntil = $clock->now()->modify('+1 day');
        $this->em->persist($foreign);
        $foreignPlanet = self::getContainer()->get(\App\Repository\GameRepository::class)->planets($foreign->universe, null, true)[0];
        $foreignPlanet->owner = $foreign;
        $building = new PlanetBuilding();
        $building->planet = $planet;
        $building->slug = 'lab';
        $building->level = 2;
        $this->em->persist($building);
        $technology = new PlayerTechnology();
        $technology->playerUniverse = $membership;
        $technology->slug = 'engineering_foundations';
        $technology->level = 3;
        $this->em->persist($technology);
        $foreignBuilding = clone $building;
        $foreignBuilding->planet = $foreignPlanet;
        $foreignBuilding->level = 99;
        $this->em->persist($foreignBuilding);
        $foreignTechnology = clone $technology;
        $foreignTechnology->playerUniverse = $foreign;
        $foreignTechnology->level = 77;
        $this->em->persist($foreignTechnology);
        foreach ([['building', null, 60, 100], ['research', 30, 120, 100], ['shipyard', 90, 180, 60]] as $index => [$type, $started, $queued, $duration]) {
            $item = new QueueItem();
            $item->planet = $planet;
            $item->playerUniverse = $membership;
            $item->queueType = $type;
            $item->itemSlug = 'metrics-fixture';
            $item->durationSeconds = $duration;
            $item->queuedAt = $clock->now()->modify('-'.$queued.' seconds');
            $item->startedAt = $started === null ? null : $clock->now()->modify('-'.$started.' seconds');
            $item->dispatchToken = sprintf('00000000-0000-4000-8000-%012d', $index);
            $this->em->persist($item);
        }
        $foreignItem = clone $item;
        $foreignItem->planet = $foreignPlanet;
        $foreignItem->playerUniverse = $foreign;
        $foreignItem->startedAt = null;
        $foreignItem->queuedAt = $clock->now()->modify('-1 day');
        $foreignItem->dispatchToken = '00000000-0000-4000-8000-000000000099';
        $this->em->persist($foreignItem);
        $futureItem = clone $item;
        $futureItem->startedAt = null;
        $futureItem->queuedAt = $clock->now()->modify('+1 second');
        $futureItem->dispatchToken = '00000000-0000-4000-8000-000000000100';
        $this->em->persist($futureItem);
        foreach ([[$planet, 'defender_wins'], [$foreignPlanet, 'attacker_wins']] as [$combatPlanet, $outcome]) {
            $event = new \App\Entity\CombatEvent();
            $event->planet = $combatPlanet;
            $event->startedAt = $clock->now()->modify('-1 minute');
            $event->resolveAt = $clock->now();
            $event->seed = 1;
            $event->status = 'resolved';
            $log = new \App\Entity\CombatLog();
            $log->combatEvent = $event;
            $log->outcome = $outcome;
            $log->resolvedAt = $clock->now();
            $this->em->persist($event);
            $this->em->persist($log);
        }
        $metal = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $planet, 'resourceType' => 'metal']);
        $metal->currentStock = 0;
        $metal->lastUpdatedAt = $clock->now();
        $this->em->flush();
        $connection = $this->em->getConnection();
        $tables = ['player_universe', 'queue_item', 'planet_resource', 'planet_building', 'player_technology', 'combat_log'];
        $before = [];
        foreach ($tables as $table) $before[$table] = $connection->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        $service = self::getContainer()->get(\App\Service\Admin\UniverseMetricsService::class);
        $metrics = $service->snapshot($membership->universe);
        self::assertSame(2, $metrics['progression']['members']);
        self::assertEquals(7200, $metrics['progression']['age']['median']);
        self::assertSame(2, $metrics['progression']['buildingLevels']);
        self::assertSame(3, $metrics['progression']['researchLevels']);
        self::assertSame(4, $metrics['queues']['total']);
        self::assertSame(1, $metrics['queues']['invalidDates']);
        self::assertSame(60, $metrics['queues']['pending']['median']);
        self::assertSame(70, $metrics['queues']['remaining']['max']);
        self::assertSame(1, $metrics['queues']['overdue']);
        self::assertSame(1, $metrics['recovery']['protected']);
        self::assertSame(['defender_wins' => 1], $metrics['recovery']['outcomes']);
        self::assertSame(1, $metrics['resources']['rows']['metal']['empty']);
        self::assertSame(0, $metrics['resources']['rows']['electricity']['productivityObserved']);
        self::assertSame(1, $service->snapshot($foreign->universe)['progression']['members']);
        $this->em->flush();
        foreach ($tables as $table) self::assertSame($before[$table], $connection->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id'), $table.' doit rester inchangée.');
    }

    public function testUniverseResourceMetricsBoundPagesAndDistinguishMissingData(): void
    {
        $clock = $this->clock();
        $player = $this->player('MetricsPages');
        $home = $this->join($player);
        $universe = $player->currentPlayerUniverse->universe;
        $planets = self::getContainer()->get(\App\Repository\GameRepository::class)->planets($universe, null, true);
        self::assertGreaterThanOrEqual(25, count($planets));
        foreach (array_slice($planets, 0, 25) as $planet) $planet->owner = $player->currentPlayerUniverse;
        $metal = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $home, 'resourceType' => 'metal']);
        $metal->lastUpdatedAt = $clock->now()->modify('+1 second');
        $this->em->flush();
        $resourceCount = $this->em->getRepository(PlanetResource::class)->count();
        $service = self::getContainer()->get(\App\Service\Admin\UniverseMetricsService::class);
        $first = $service->snapshot($universe, -10)['resources'];
        $last = $service->snapshot($universe, PHP_INT_MAX)['resources'];
        self::assertSame(26, $first['total']);
        self::assertSame(1, $first['page']);
        self::assertSame(2, $last['page']);
        self::assertSame(0, $first['observed'] + $last['observed']);
        self::assertSame(26, $first['unavailable'] + $last['unavailable']);
        self::assertNull($first['rows']['metal']['stockPercent']);
        self::assertSame($resourceCount, $this->em->getRepository(PlanetResource::class)->count());
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $home]) as $resource) $resource->lastUpdatedAt = $clock->now()->modify('-1 day');
        $metal->currentStock = 1234;
        $mine = new PlanetBuilding();
        $mine->planet = $home;
        $mine->slug = 'mine_metal';
        $mine->level = 1;
        $this->em->persist($mine);
        $this->em->flush();
        $activePages = [$service->snapshot($universe, 1)['resources'], $service->snapshot($universe, 2)['resources']];
        $active = array_values(array_filter($activePages, static fn (array $page): bool => $page['observed'] === 1))[0];
        $universe->status = 'closed';
        $this->em->flush();
        $closedPages = [$service->snapshot($universe, 1)['resources'], $service->snapshot($universe, 2)['resources']];
        $closed = array_values(array_filter($closedPages, static fn (array $page): bool => $page['observed'] === 1))[0];
        $capacity = self::getContainer()->get(ResourceService::class)->capacity($home, 'metal', ['mine_metal' => ['basic' => 1]]);
        self::assertEqualsWithDelta(100 * 1234 / $capacity, $closed['rows']['metal']['stockPercent'], 1e-8);
        self::assertGreaterThan($closed['rows']['metal']['stockPercent'], $active['rows']['metal']['stockPercent']);
        self::assertSame(0, $closed['rows']['metal']['rateObserved']);
        self::assertSame(0, $closed['rows']['metal']['productivityObserved']);
    }

    public function testEmptyUniverseMetricsKeepUnknownDurationsDistinctFromZeroCounts(): void
    {
        $universe = new Universe();
        $universe->slug = 'metrics-empty';
        $universe->name = 'Univers vide de test';
        $this->em->persist($universe);
        $this->em->flush();
        $metrics = self::getContainer()->get(\App\Service\Admin\UniverseMetricsService::class)->snapshot($universe);
        self::assertSame(0, $metrics['progression']['members']);
        self::assertNull($metrics['progression']['age']['median']);
        self::assertSame(0, $metrics['queues']['total']);
        self::assertNull($metrics['queues']['pending']['median']);
        self::assertSame([], $metrics['recovery']['outcomes']);
        self::assertSame(0, $metrics['resources']['observed']);
    }


    public function testConstructionMaximumAndDirectPurchaseUseCurrentStocksBeyondOneHundred(): void
    {
        $clock=$this->clock();$player=$this->player('Maximum');$planet=$this->join($player);$membership=$player->currentPlayerUniverse;
        $catalog=self::getContainer()->get(GameCatalog::class);$buildings=[];$technologies=[];
        foreach($catalog->all('buildings') as $slug=>$definition) {
            $row=$this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet'=>$planet,'slug'=>$slug,'tier'=>'basic'])??new PlanetBuilding();
            $row->planet=$planet;$row->slug=$slug;$row->level=25;$this->em->persist($row);$buildings[$slug]=['basic'=>25];
        }
        foreach($catalog->all('technologies') as $slug=>$definition) {
            $row=new PlayerTechnology();$row->playerUniverse=$membership;$row->slug=$slug;$row->level=25;$this->em->persist($row);$technologies[$slug]=['basic'=>25];
        }
        $definition=$catalog->getTierForUniverse($membership->universe,'ships','probe','basic');
        $plan=self::getContainer()->get(\App\Service\Queue\OperationCalculator::class)->calculate($definition,'ships',1,150,$buildings,$catalog->forUniverse($membership->universe),$technologies);
        foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$planet]) as $row) {
            $row->currentStock=$plan['costs'][$row->resourceType]??0;$row->productionRate=0;$row->lastUpdatedAt=$clock->now();
        }
        $this->em->flush();
        $service=self::getContainer()->get(QueueService::class);
        self::assertSame(150,$service->maximum($membership,$planet,'ships','probe','basic'));
        $preview=$service->constructionPreview($membership,$planet,'ships','probe','basic',150);
        self::assertSame(150,$preview['quantity']);self::assertSame($plan['costs'],$preview['costs']);self::assertSame($plan['duration'],$preview['duration']);
        self::assertSame(150,$service->add($membership,$planet,'ships','probe',1000,str_repeat('e',32)));
        $item=$this->em->getRepository(QueueItem::class)->findOneBy(['planet'=>$planet,'itemSlug'=>'probe']);
        self::assertSame(150,$item->quantity);
        self::assertSame($plan['costs'],$item->paidCosts);
        self::assertSame($plan['duration'],$item->durationSeconds);
        self::assertSame(0,$service->maximum($membership,$planet,'ships','probe','basic'));
        self::assertSame(0,$service->add($membership,$planet,'ships','probe',1000,str_repeat('e',32)));
        self::assertSame(1,$this->em->getRepository(QueueItem::class)->count(['planet'=>$planet]));
    }

    private function researchColonies(): array
    {
        $clock=$this->clock();$player=$this->player('CommonResearch');$one=$this->join($player);$two=$this->secondPlanet($player);
        foreach([$one,$two] as $planet) {$lab=new PlanetBuilding();$lab->planet=$planet;$lab->slug='lab';$lab->level=1;$this->em->persist($lab);}
        // Accès acquis selon la nouvelle grille avant une perte d'infrastructure ;
        // ce scénario isole l'ordonnancement sans changer les bonus scientifiques.
        $player->currentPlayerUniverse->catalogUnlocks[\App\Service\Requirement\CatalogAccess::key($one,'technologies','tactical_intelligence','basic')]=true;
        $this->em->flush();
        return [$clock,$player,$one,$two,self::getContainer()->get(QueueService::class)];
    }

    public function testColonizationOccupiesTheCommonQueueForItsRecordedEffectiveDuration(): void
    {
        [$clock,$player,$one,$two,$queues]=$this->researchColonies();$membership=$player->currentPlayerUniverse;
        $membership->universe->gameSettings['multipliers']['research_time']=1;
        $this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet'=>$one,'slug'=>'lab'])->level=2;
        foreach (['engineering_foundations'=>2,'naval_engineering'=>1] as $slug=>$level) {
            $technology=new PlayerTechnology();$technology->playerUniverse=$membership;$technology->slug=$slug;$technology->level=$level;
            $this->em->persist($technology);
        }
        // Le financement est fourni pour isoler l'occupation réelle de la file commune.
        foreach ([$one,$two] as $planet) {
            foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$planet]) as $resource) {
                $resource->currentStock=1000000;
            }
        }
        $this->em->flush();
        $queues->add($membership,$one,'technologies','colonial_expansion',1,str_repeat('a',32));
        $queues->add($membership,$two,'technologies','engineering_foundations',1,str_repeat('b',32));
        [$colony,$following]=$this->em->getRepository(QueueItem::class)->findBy(['playerUniverse'=>$membership],['id'=>'ASC']);
        self::assertSame(27974,$colony->durationSeconds);self::assertSame(46700,$colony->paidCosts['electricity']);
        self::assertNull($following->startedAt);$finish=$colony->finishAt();$paid=$colony->paidCosts;
        $clock->sleep($colony->durationSeconds-1);$queues->synchronize($membership);
        self::assertNull($following->startedAt);
        $clock->sleep(2);$queues->synchronize($membership);
        self::assertEquals($finish,$following->startedAt);
        self::assertSame($paid,$colony->paidCosts);self::assertSame(27974,$colony->durationSeconds);
        self::assertSame(1,$this->em->getRepository(PlayerTechnology::class)->findOneBy(['playerUniverse'=>$membership,'slug'=>'colonial_expansion'])->level);
    }

    public function testFreshEmpireCanColonizeWithThreeHalfHourSessionsPerDay(): void
    {
        $clock = $this->clock();
        $started = $clock->now();

        // Une carte minimale fixe les positions et garantit la disponibilité de la cible.
        // Le joueur, son kit, ses commandes et ses stocks passent par les services de jeu.
        $universe = new Universe();
        $universe->slug = 'colonization-journey';
        $universe->name = 'Colonisation ×1';
        $galaxy = new \App\Entity\Galaxy();
        $galaxy->universe = $universe;
        $galaxy->name = 'Galaxie 1';
        $system = new \App\Entity\SolarSystem();
        $system->galaxy = $galaxy;
        $system->name = 'Système de départ';
        $system->coordX = 0;
        $system->coordY = 0;
        $origin = new Planet();
        $origin->solarSystem = $system;
        $origin->position = 5;
        $origin->name = 'Position 5';
        foreach ([$universe, $galaxy, $system, $origin] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $player = $this->player('ColonizationJourney');
        self::assertSame($origin, $this->join($player, $universe->slug));
        $membership = $player->currentPlayerUniverse;
        $target = new Planet();
        $target->solarSystem = $system;
        $target->position = 6;
        $target->name = 'Position 6';
        $this->em->persist($target);
        $this->em->flush();

        // Rejouer la cadence de 30 min sur les services persistants et les dates réelles de la file.
        $schedule = [
            [0, 'buildings', 'power_plant'],
            [120, 'buildings', 'power_plant'],
            [255, 'buildings', 'power_plant'],
            [407, 'buildings', 'power_plant'],
            [577, 'buildings', 'power_plant'],
            [768, 'buildings', 'mine_metal'],
            [828, 'buildings', 'mine_metal'],
            [896, 'buildings', 'mine_metal'],
            [972, 'buildings', 'mine_nano'],
            [1032, 'buildings', 'mine_nano'],
            [1100, 'buildings', 'mine_nano'],
            [28800, 'buildings', 'lab'],
            [30600, 'technologies', 'engineering_foundations'],
            [57600, 'buildings', 'lab'],
            [57600, 'technologies', 'engineering_foundations'],
            [86400, 'technologies', 'naval_engineering'],
            [86400, 'buildings', 'shipyard'],
            [88163, 'buildings', 'storage_electricity'],
            [115200, 'buildings', 'shipyard'],
            [144000, 'technologies', 'colonial_expansion'],
            [172800, 'ships', 'colony_ship'],
        ];
        $queues = self::getContainer()->get(QueueService::class);
        foreach ($schedule as $index => [$second, $group, $slug]) {
            self::assertLessThanOrEqual(1800, $second % (8 * 3600), 'Chaque achat doit avoir lieu pendant une session de 30 minutes.');
            $clock->sleep($started->getTimestamp() + $second - $clock->now()->getTimestamp());
            $queues->add($membership, $origin, $group, $slug, 1, md5('colonization-' . $index));
        }

        $clock->sleep($started->getTimestamp() + 56 * 3600 - $clock->now()->getTimestamp());
        $fleets = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $fleets->send($membership, $origin, 'colonize', $target->id, ['colony_ship' => ['basic' => 1]], 1, [], str_repeat('f', 32));
        $mission = $this->em->getRepository(Fleet::class)->findOneBy(['playerUniverse' => $membership, 'status' => 'traveling']);
        self::assertSame(375, $mission->travelSeconds);
        self::assertNull($target->owner);
        $clock->sleep(375);
        $fleets->arrive($mission->id, $mission->dispatchToken);
        $this->em->refresh($target);
        self::assertSame($membership, $target->owner);
        self::assertEquals($started->modify('+56 hours 375 seconds'), $target->acquiredAt);
        self::assertSame(2, $this->em->getRepository(Planet::class)->count(['owner' => $membership]));
    }

    public function testPaidColonizationResearchKeepsItsOldScheduleAndRefundAfterTheBaseChanges(): void
    {
        [$clock, $player, $planet, , $queues] = $this->researchColonies();
        $membership = $player->currentPlayerUniverse;
        $universe = $membership->universe;
        $universe->gameSettings['multipliers']['research_time'] = 1;
        $universe->gameSettings['catalog_overrides']['technologies']['colonial_expansion']['research_time_base'] = 288000;
        $this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet' => $planet, 'slug' => 'lab'])->level = 2;
        $resources = self::getContainer()->get(ResourceService::class);
        foreach (['storage_electricity' => 12, 'storage_metal' => 1, 'storage_nano' => 1] as $slug => $level) {
            $storage = new PlanetBuilding();
            $storage->planet = $planet;
            $storage->slug = $slug;
            $storage->level = $level;
            // Ce stock de test isole le paiement historique, sans simuler sa progression.
            $storage->tier = 'superior';
            $this->em->persist($storage);
        }
        foreach (['engineering_foundations' => 2, 'naval_engineering' => 1] as $slug => $level) {
            $technology = new PlayerTechnology();
            $technology->playerUniverse = $membership;
            $technology->slug = $slug;
            $technology->level = $level;
            $this->em->persist($technology);
        }
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $planet]) as $resource) {
            $resource->currentStock = match ($resource->resourceType) {
                'electricity' => 1200000,
                'metal' => 25000,
                default => 10000,
            };
        }
        $this->em->flush();
        $queues->add($membership, $planet, 'technologies', 'colonial_expansion', 1, str_repeat('a', 32));
        $queues->add($membership, $planet, 'technologies', 'colonial_expansion', 1, str_repeat('b', 32));
        [$active, $waiting] = $this->em->getRepository(QueueItem::class)->findBy(['playerUniverse' => $membership], ['id' => 'ASC']);
        $activeFinish = $active->finishAt();
        $waitingId = $waiting->id;
        $waitingDuration = $waiting->durationSeconds;
        $waitingPaid = $waiting->paidCosts;

        // Seuls les nouveaux devis héritent de la base révisée après le retrait de la surcharge.
        unset($universe->gameSettings['catalog_overrides']['technologies']['colonial_expansion']);
        $this->em->flush();
        $queues->synchronize($membership);
        $this->em->refresh($active);
        $this->em->refresh($waiting);
        self::assertEquals($activeFinish, $active->finishAt());
        self::assertSame(279734, $active->durationSeconds);
        self::assertSame(466300, $active->paidCosts['electricity']);
        self::assertNull($waiting->startedAt);
        self::assertSame(377641, $waitingDuration);
        self::assertSame(629500, $waitingPaid['electricity']);

        $clock->sleep($active->durationSeconds + 1);
        $queues->synchronize($membership);
        $this->em->refresh($waiting);
        self::assertEquals($activeFinish, $waiting->startedAt);
        self::assertSame($waitingDuration, $waiting->durationSeconds);
        self::assertSame($waitingPaid, $waiting->paidCosts);

        $before = $resources->snapshot($planet);
        $queues->cancel($membership, $waitingId, str_repeat('c', 32));
        $queues->cancel($membership, $waitingId, str_repeat('d', 32));
        $after = $resources->snapshot($planet);
        foreach ($waitingPaid as $resource => $amount) {
            self::assertEqualsWithDelta($before[$resource]['stock'] + $amount * 0.25, $after[$resource]['stock'], 1e-6);
        }
        self::assertSame(0, $this->em->getRepository(QueueItem::class)->count(['playerUniverse' => $membership]));
    }

    private function recordedResearch(Planet $planet,string $slug,int $level,int $duration,\DateTimeImmutable $at,bool $active,array $paid=['metal'=>123]): QueueItem
    {
        $item=new QueueItem();$item->planet=$planet;$item->playerUniverse=$planet->owner;$item->queueType='research';$item->itemSlug=$slug;$item->itemLevel=$level;
        $item->durationSeconds=$duration;$item->queuedAt=$at;$item->startedAt=$active?$at:null;$item->paidCosts=$paid;$item->dispatchToken=\Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        if($active) $planet->researchQueueStartedAt=$at;
        $this->em->persist($item);return $item;
    }

    public function testLegacyParallelResearchAndPaidWaitingCommandsKeepTheirScheduleAndCosts(): void
    {
        [$clock,$player,$one,$two,$service]=$this->researchColonies();$membership=$player->currentPlayerUniverse;$at=$clock->now();
        $lab=$this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet'=>$two,'slug'=>'lab']);$lab->level=25;
        $first=$this->recordedResearch($one,'engineering_foundations',1,200,$at,true,['metal'=>111]);
        $other=$this->recordedResearch($two,'tactical_intelligence',1,100,$at,true,['metal'=>222]);
        $waiting=$this->recordedResearch($one,'engineering_foundations',2,50,$at,false,['metal'=>333]);$waiting->dependsOn=$first;$this->em->flush();
        $catalog=self::getContainer()->get(GameCatalog::class);$resources=self::getContainer()->get(ResourceService::class);
        $expected=self::getContainer()->get(\App\Service\Queue\OperationCalculator::class)->calculate($catalog->getTierForUniverse($membership->universe,'technologies','engineering_foundations','basic'),'technologies',3,1,['lab'=>['basic'=>25]],$catalog->forUniverse($membership->universe));
        $beforeOne=$resources->snapshot($one)['metal']['stock'];$beforeTwo=$resources->snapshot($two)['metal']['stock'];
        $service->add($membership,$two,'technologies','engineering_foundations',1,str_repeat('a',32));
        $new=$this->em->getRepository(QueueItem::class)->findOneBy(['planet'=>$two,'itemSlug'=>'engineering_foundations']);
        self::assertSame(3,$new->itemLevel);self::assertSame($waiting,$new->dependsOn);self::assertNull($new->startedAt);
        self::assertSame($expected['costs'],$new->paidCosts);self::assertSame($expected['duration'],$new->durationSeconds);
        self::assertEqualsWithDelta($beforeOne,$resources->snapshot($one)['metal']['stock'],.000001);
        self::assertEqualsWithDelta($beforeTwo-$expected['costs']['metal'],$resources->snapshot($two)['metal']['stock'],.000001);
        self::assertSame(['metal'=>111],$first->paidCosts);self::assertSame(['metal'=>222],$other->paidCosts);self::assertSame(['metal'=>333],$waiting->paidCosts);
        self::assertEquals($at,$first->startedAt);self::assertEquals($at,$other->startedAt);
        // La perte du laboratoire n’interrompt pas les recherches déjà payées.
        $this->em->remove($lab);$this->em->flush();
        $clock->sleep(200);$service->synchronize($membership);self::assertEquals($at->modify('+200 seconds'),$waiting->startedAt);self::assertNull($new->startedAt);
        $clock->sleep(50);$service->synchronize($membership);self::assertEquals($at->modify('+250 seconds'),$new->startedAt);
        self::assertSame($expected['duration'],$new->durationSeconds);self::assertSame($expected['costs'],$new->paidCosts);
        $clock->sleep($new->durationSeconds+1);$service->synchronize($membership);
        self::assertSame(3,$this->em->getRepository(PlayerTechnology::class)->findOneBy(['playerUniverse'=>$membership,'slug'=>'engineering_foundations'])->level);
        self::assertSame(0,$this->em->getRepository(QueueItem::class)->count(['playerUniverse'=>$membership]));
    }

    public function testResearchLimitOfTenCommandsIsSharedAcrossColonies(): void
    {
        [$clock,$player,$one,$two,$service]=$this->researchColonies();$count=0;
        foreach(self::getContainer()->get(GameCatalog::class)->all('technologies') as $slug=>$definition) {
            foreach(GameCatalog::TIERS as $tier) {
                $item=$this->recordedResearch($count%2?$two:$one,$slug,1,10000,$clock->now(),$count===0);$item->tier=$tier;
                if(++$count===10) break 2;
            }
        }
        $this->em->flush();$this->expectException(\DomainException::class);$this->expectExceptionMessage('File pleine');
        $service->add($player->currentPlayerUniverse,$two,'technologies','engineering_foundations',1,str_repeat('a',32));
    }

    public function testShipyardLimitOfTenCountsShipsAndDefensesTogether(): void
    {
        $clock = $this->clock();
        $player = $this->player('ShipyardCap');
        $planet = $this->join($player);
        $member = $player->currentPlayerUniverse;
        $service = self::getContainer()->get(QueueService::class);

        for ($index = 0; $index < 10; ++$index) {
            $item = new QueueItem();
            $item->planet = $planet;
            $item->playerUniverse = $member;
            $item->queueType = 'shipyard';
            $item->itemSlug = $index % 2 === 0 ? 'probe' : 'ground_turret_anti_light';
            $item->durationSeconds = 3600;
            $item->queuedAt = $clock->now();
            $item->startedAt = $index === 0 ? $clock->now() : null;
            $item->dispatchToken = 'shipyard-'.$index;
            $this->em->persist($item);
        }
        $this->em->flush();

        foreach (['ships' => 'probe', 'defenses' => 'ground_turret_anti_light'] as $group => $slug) {
            $quote = $service->constructionPreview($member, $planet, $group, $slug, 'basic', 1);
            self::assertSame(0, $quote['maximum']);
            self::assertSame('File pleine (10 commandes maximum).', $quote['reason']);
        }
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('File pleine (10 commandes maximum).');
        $service->add($member, $planet, 'defenses', 'ground_turret_anti_light', 1, str_repeat('a', 32));
    }

    public function testResearchFilesRemainIndependentBetweenUniverses(): void
    {
        $this->clock();$player=$this->player('UniversesResearch');$service=self::getContainer()->get(QueueService::class);$memberships=[];
        foreach(['omega-1','turbo-1'] as $index=>$slug) {
            $planet=$this->join($player,$slug);$lab=new PlanetBuilding();$lab->planet=$planet;$lab->slug='lab';$lab->level=1;$this->em->persist($lab);$this->em->flush();
            $membership=$player->currentPlayerUniverse;$memberships[]=$membership;
            $service->add($membership,$planet,'technologies','engineering_foundations',1,str_repeat($index?'b':'a',32));
        }
        $repository=self::getContainer()->get(\App\Repository\GameRepository::class);
        foreach($memberships as $membership) {$queue=$repository->researchQueue($membership);self::assertCount(1,$queue);self::assertNotNull($queue[0]->startedAt);}
    }

    public function testCaptureCancelsCrossColonyDependentsAndStartsOnlyTheNextGlobalResearch(): void
    {
        [$clock,$player,$one,$two,$service]=$this->researchColonies();$membership=$player->currentPlayerUniverse;
        $service->add($membership,$one,'technologies','engineering_foundations',1,str_repeat('a',32));
        $service->add($membership,$two,'technologies','engineering_foundations',1,str_repeat('b',32));
        $service->add($membership,$two,'technologies','tactical_intelligence',1,str_repeat('c',32));
        $resources=self::getContainer()->get(ResourceService::class);$before=$resources->snapshot($two)['metal']['stock'];
        $journal=$this->em->wrapInTransaction(function()use($service,$membership,$one,$two){
            $manager=self::getContainer()->get(\App\Manager\GameManager::class);$manager->lock($membership);$manager->lock($one);$manager->lock($two);
            return $service->cancelForCaptureLocked($one,$membership);
        });
        self::assertCount(2,$journal);self::assertNull($one->researchQueueStartedAt);
        $queue=self::getContainer()->get(\App\Repository\GameRepository::class)->researchQueue($membership);
        self::assertCount(1,$queue);self::assertSame('tactical_intelligence',$queue[0]->itemSlug);self::assertSame($two,$queue[0]->planet);self::assertEquals($clock->now(),$queue[0]->startedAt);
        self::assertEqualsWithDelta($before,$resources->snapshot($two)['metal']['stock'],.000001);
    }

    public function testResearchBoostAndStaleMessagesRespectTheCommonHead(): void
    {
        [$clock,$player,$one,$two,$service]=$this->researchColonies();$membership=$player->currentPlayerUniverse;
        $service->add($membership,$one,'technologies','engineering_foundations',1,str_repeat('a',32));$service->add($membership,$two,'technologies','tactical_intelligence',1,str_repeat('b',32));
        [$first,$second]=self::getContainer()->get(\App\Repository\GameRepository::class)->researchQueue($membership);
        $id=$first->id;$oldToken=$first->dispatchToken;$paid=$first->paidCosts;
        $service->boost($membership,$id,2,str_repeat('c',32));$token=$first->dispatchToken;$finish=$first->finishAt();
        self::assertNotSame($oldToken,$token);self::assertSame($paid,$first->paidCosts);self::assertNull($second->startedAt);
        $clock->sleep($first->durationSeconds);$service->complete($id,$oldToken);self::assertSame(2,$this->em->getRepository(QueueItem::class)->count(['playerUniverse'=>$membership]));
        $service->complete($id,$token);self::assertEquals($finish,$second->startedAt);$service->complete($id,$token);
        self::assertSame(1,$this->em->getRepository(QueueItem::class)->count(['playerUniverse'=>$membership]));
    }
}
