<?php
namespace App\Tests\Integration;

use App\Entity\{ActionReceipt,CombatEvent,CombatParticipant,Fleet,FleetShip,Guild,GuildMember,Planet,PlanetResource,Player,PlayerBoost,PlayerDiscovery,PlayerTechnology,SolarSystem,TransportReport,Universe};
use App\Service\Fleet\{FleetNavigation,FleetRecallService,FleetService};
use App\Service\Colony\ResourceService;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter,UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class FleetRecallTest extends WebTestCase
{
    private $client;
    private EntityManagerInterface $em;
    private MockClock $clock;
    private Player $player;
    private Player $peer;
    private Planet $home;
    private Planet $target;
    private Planet $npc;
    private Planet $virgin;
    use \App\Tests\Support\ConcurrentDeadline;

    public function testRecoveryPreviewAndTargetedCommand(): void
    {
        $fleet = $this->send();
        $this->clock->sleep($fleet->travelSeconds + 301);
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM outbox_message WHERE kind='fleet' AND target_id=?", [$fleet->id]);
        $service = self::getContainer()->get(\App\Service\Fleet\TransportRecovery::class);
        $command = new \Symfony\Component\Console\Tester\CommandTester(new \App\Command\TransportRecoveryCommand($service, $db));
        $target = ['--id' => (string) $fleet->id];
        self::assertSame(0, $command->execute($target));
        self::assertStringNotContainsString($fleet->dispatchToken, $command->getDisplay());
        self::assertSame(1, preg_match('/revision=([0-9a-f]{64})/', $command->getDisplay(), $proof));
        self::assertSame(2, $command->execute(['--apply' => true]));
        self::assertSame(1, $command->execute($target + ['--apply' => true, '--revision' => 'obsolete']));
        self::assertSame(0, $service->candidates()[0]['pending']);
        self::assertSame(0, $command->execute($target + ['--apply' => true, '--revision' => $proof[1]]));
        self::assertSame(1, $service->candidates()[0]['pending']);
        self::assertSame(0, $command->execute(['--auto' => true]));
        self::assertSame(1, $fleet->recoveryAttempts);
    }

    public function testLockedTransportDoesNotBlockTheNextAutomaticPage(): void
    {
        $fleet = $this->send();
        self::getContainer()->get(FleetService::class)->send(
            $fleet->playerUniverse, $this->home, 'transport', $this->target->id,
            ['transport' => 1], 1, ['metal' => 10], str_repeat('b', 32)
        );
        $this->clock->sleep($fleet->travelSeconds * 2 + 301);
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM outbox_message WHERE kind='fleet'");
        $batch = function (int $cursor, int $exit): string {
            // Un nouveau processus de contrôle obtient un EntityManager neuf après le rollback.
            $kernel = new \App\Kernel('test', true);
            $kernel->boot();
            try {
                $container = $kernel->getContainer()->get('test.service_container');
                $container->set('clock', $this->clock);
                $connection = $container->get(EntityManagerInterface::class)->getConnection();
                $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 10');
                $command = new \Symfony\Component\Console\Tester\CommandTester(new \App\Command\TransportRecoveryCommand(
                    $container->get(\App\Service\Fleet\TransportRecovery::class), $connection
                ));
                $started = microtime(true);
                self::assertSame($exit, $command->execute(['--auto' => true, '--after-id' => (string) $cursor]));
                self::assertLessThan(5, microtime(true) - $started);
                self::assertSame(10, (int) $connection->fetchOne('SELECT @@innodb_lock_wait_timeout'));
                return $command->getDisplay();
            } finally {
                $kernel->shutdown();
            }
        };
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM fleet WHERE id=? FOR UPDATE', [$fleet->id]);
            self::assertStringContainsString('cursor='.$fleet->id, $batch(0, 1));
            self::assertStringContainsString('état=queued', $batch($fleet->id, 0));
            self::assertSame([0, 1], $db->fetchFirstColumn("SELECT recovery_attempts FROM fleet WHERE mission='transport' ORDER BY id"));
        } finally {
            $db->rollBack();
        }
    }

    public function testRecoveryThresholdAndMissingToken(): void
    {
        $fleet = $this->send();
        $fleet->playerUniverse->universe->gameSettings['admin_surveillance']['late_minutes'] = 7;
        $fleet->dispatchToken = '';
        $this->em->flush();
        $service = self::getContainer()->get(\App\Service\Fleet\TransportRecovery::class);
        $this->clock->sleep($fleet->travelSeconds + 420);
        self::assertSame([], $service->candidates());
        $this->clock->sleep(1);
        $row = $service->candidates()[0];
        self::assertSame('stale', $service->recover(['universe_id' => -1] + $row));
        self::assertSame('stale', $service->recover(['player_universe_id' => -1] + $row));
        self::assertSame('missing_token', $service->recover($row));
        self::assertSame(0, $fleet->recoveryAttempts);
    }

    public function testInterruptedDatabaseDoesNotSpendAnAttempt(): void
    {
        $fleet = $this->send();
        $this->clock->sleep($fleet->travelSeconds + 301);
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM outbox_message WHERE kind='fleet' AND target_id=?", [$fleet->id]);
        $service = self::getContainer()->get(\App\Service\Fleet\TransportRecovery::class);
        $candidate = $service->candidates()[0];
        $other = \Doctrine\DBAL\DriverManager::getConnection($db->getParams());
        // Couper seulement la connexion de ce scénario, avant validation de la transaction externe.
        $db->beginTransaction();
        self::assertSame('queued', $service->recover($candidate));
        $other->executeStatement('KILL CONNECTION '.(int) $db->fetchOne('SELECT CONNECTION_ID()'));
        try {
            $db->commit();
            self::fail('La transaction interrompue ne doit pas être validée.');
        } catch (\Doctrine\DBAL\Exception) {
            $db->close();
        } finally {
            $other->close();
        }
        $this->em->clear();
        self::assertSame(0, $service->candidates()[0]['recovery_attempts']);
        self::assertSame('queued', $service->recover($candidate));
        self::assertSame(1, $service->candidates()[0]['recovery_attempts']);
    }

    public function testMissingTransportAndConcurrentDelivery(): void
    {
        $fleet = $this->send();
        foreach ([$this->home, $this->target] as $planet) {
            foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $planet]) as $stock) {
                $stock->currentStock = $stock->resourceType === 'metal' ? 0 : 1_000_000;
                $stock->productionRate = 0;
            }
        }
        $this->em->flush();
        $id = $fleet->id;
        $token = $fleet->dispatchToken;
        $db = $this->em->getConnection();
        $remove = fn() => $db->executeStatement("DELETE FROM outbox_message WHERE kind='fleet' AND target_id=?", [$id]);
        $remove();
        $service = self::getContainer()->get(FleetService::class);
        $service->arrive($id, 'obsolete');
        self::assertSame(0, $remove());
        $service->arrive($id, $token);
        $service->arrive($id, $token);
        self::assertSame(1, $remove(), 'Une seule nouvelle vérification à échéance');
        $this->clock->sleep($fleet->travelSeconds + 301);
        $recovery = self::getContainer()->get(\App\Service\Fleet\TransportRecovery::class);
        $candidate = $recovery->candidates()[0];
        self::assertSame('queued', $recovery->recover($candidate));
        self::assertSame('pending', $recovery->recover($candidate));
        self::assertSame(1, $remove());
        $stock = self::getContainer()->get(ResourceService::class)->materialize($this->target, $this->clock->now());
        $before = $stock['metal']->currentStock;
        $this->em->flush();
        $this->race('fleet', $id, $token);
        $flight = $this->em->find(Fleet::class, $id);
        self::assertSame('returning', $flight->status);
        self::assertNotSame($token, $flight->dispatchToken);
        self::assertSame('stale', $recovery->recover($candidate));
        $service->arrive($id, $token);
        $reports = $this->em->getRepository(TransportReport::class)->findBy(['fleet' => $flight]);
        self::assertCount(1, $reports);
        self::assertEquals(100, $reports[0]->snapshot['delivered']['metal']);
        self::assertEquals(50, $reports[0]->snapshot['returned']['hydrogen']);
        self::assertEqualsWithDelta($before + 100, $db->fetchOne("SELECT current_stock FROM planet_resource WHERE planet_id=? AND resource_type='metal'", [$this->target->id]), 0.0001);
        self::assertSame(1, $remove());
        $this->clock->sleep($flight->travelSeconds + 301);
        $return = $recovery->candidates()[0];
        foreach ([60, 120, 240] as $delay) {
            self::assertSame('queued', $recovery->recover($return));
            self::assertSame(1, $remove());
            if ($delay < 240) {
                self::assertSame('backoff', $recovery->recover($return));
            }
            $this->clock->sleep($delay);
        }
        self::assertSame('exhausted', $recovery->recover($return));
        self::assertSame('queued', $recovery->recover($return, manual: true));
        $this->race('fleet', $id, $flight->dispatchToken);
        self::assertSame('completed', $this->state($id)['status']);
        self::assertSame(20, $this->totalShips());
        $report = $this->em->find(TransportReport::class, $reports[0]->id);
        self::assertEquals(50, $report->snapshot['return_overflow']['hydrogen']);
    }


    protected function setUp(): void
    {
        $this->client=self::createClient([],['HTTP_HOST'=>'genesis-reborn.localhost']);
        // Conserver l’horloge simulée entre les requêtes HTTP de ce scénario.
        $this->client->disableReboot();$this->em=self::getContainer()->get(EntityManagerInterface::class);
        $params=$this->em->getConnection()->getParams();
        if(($params['host']??'')!=='database-test' || ($params['dbname']??'')!=='genesis_v2_test') throw new \RuntimeException('Base non isolée.');
        $tool=new SchemaTool($this->em);$metadata=$this->em->getMetadataFactory()->getAllMetadata();$tool->dropSchema($metadata);$tool->createSchema($metadata);
        self::getContainer()->get(UniverseImporter::class)->import();$this->clock=new MockClock('2026-11-12T12:00:00Z');self::getContainer()->set('clock',$this->clock);
        $this->player=$this->player('RecallAuthor');$this->peer=$this->player('RecallPeer');
        $m=$this->player->currentPlayerUniverse;
        $this->home=$this->em->getRepository(Planet::class)->findOneBy(['owner'=>$m]);
        $old=$this->em->getRepository(Planet::class)->findOneBy(['owner'=>$this->peer->currentPlayerUniverse]);$old->owner=null;$old->acquiredAt=null;
        $free=array_values(array_filter($this->em->getRepository(Planet::class)->findBy(['solarSystem'=>$this->home->solarSystem],['position'=>'ASC']),fn(Planet $p)=>$p->id!==$this->home->id));
        foreach(array_slice($free,0,3) as $p) { $p->owner=null;$p->acquiredAt=null;$p->npcPlanet=false; }
        $this->target=$free[0];$this->target->owner=$this->peer->currentPlayerUniverse;$this->target->npcPlanet=false;
        $this->npc=$free[1];$this->npc->npcPlanet=true;$this->virgin=$free[2];$this->virgin->npcPlanet=false;
        self::getContainer()->get(ResourceService::class)->initialize($this->target);
        $this->peer->preferences['transportReception']='all';
        $tech=new PlayerTechnology();$tech->playerUniverse=$m;$tech->slug='colonial_expansion';$tech->level=1;$this->em->persist($tech);
        $guild=new Guild();$guild->leader=$m;$guild->universe=$m->universe;$guild->name='Rappels';$guild->tag='RAP';$this->em->persist($guild);
        foreach([$m,$this->peer->currentPlayerUniverse] as $member) { $gm=new GuildMember();$gm->guild=$guild;$gm->playerUniverse=$member;$this->em->persist($gm); }
        $idle=new Fleet();$idle->homePlanet=$this->home;$idle->playerUniverse=$m;$this->em->persist($idle);
        foreach(['transport','fighter','probe','colony_ship'] as $slug) { $ship=new FleetShip();$ship->fleet=$idle;$ship->slug=$slug;$ship->quantity=5;$this->em->persist($ship); }
        $this->em->flush();$this->client->loginUser($this->player);
    }
    private function player(string $name): Player
    {
        $data=new RegistrationData();$data->email=strtolower($name).'@example.test';$data->username=$name;$data->plainPassword='A-test-password-2026';
        $player=self::getContainer()->get(RegistrationService::class)->register($data);
        $universe=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'omega-1']);self::getContainer()->get(UniverseService::class)->select($player,$universe->id);return $player;
    }
    private function send(string $mission='transport'): Fleet
    {
        $target=match($mission) { 'attack','conquer'=>$this->npc->id,'colonize'=>$this->virgin->id,'explore'=>$this->unexploredSystem()->id,default=>$this->target->id };
        $composition=match($mission) { 'explore','spy'=>['probe'=>1],'colonize'=>['colony_ship'=>1],'conquer'=>['colony_ship'=>1,'fighter'=>1],default=>['transport'=>1,'fighter'=>1] };
        self::getContainer()->get(FleetService::class)->send($this->player->currentPlayerUniverse,$this->home,$mission,$target,$composition,1,
            $mission==='transport'?['metal'=>100,'hydrogen'=>50]:[],str_repeat('a',32),$mission==='orbit'?1:0);
        return $this->em->getRepository(Fleet::class)->findOneBy(['playerUniverse'=>$this->player->currentPlayerUniverse,'status'=>'traveling']);
    }
    private function unexploredSystem(): SolarSystem
    {
        $discoveries = $this->em->getRepository(PlayerDiscovery::class);
        $systems = $this->em->getRepository(SolarSystem::class)->findBy(['galaxy' => $this->home->solarSystem->galaxy], ['id' => 'ASC']);
        foreach ($systems as $system) {
            if (!$discoveries->count(['playerUniverse' => $this->player->currentPlayerUniverse, 'solarSystem' => $system])) {
                return $system;
            }
        }
        self::fail('La fixture doit contenir un système non exploré dans la galaxie du départ.');
    }

    public function testVoraclysQuoteFromGalaxyCommitsOnceAndCanBeRecalledBeforeContact(): void
    {
        $member = $this->player->currentPlayerUniverse;
        $event = new \App\Entity\GameEvent();
        $event->name = 'Voraclys en chasse';
        $event->universe = $member->universe;
        $event->status = 'active';
        $event->type = 'special';
        $event->visibleToPlayers = true;
        // Voraclys stationne encore dans le système de départ lorsque la flotte calcule son devis.
        $event->startsAt = $this->clock->now()->modify('-5 minutes');
        $event->endsAt = $this->clock->now()->modify('+1 day');
        $event->parameters = ['guided_key' => 'test-hunt', 'voraclys' => [
            'system' => $this->home->solarSystem->id, 'galaxy' => $this->home->solarSystem->galaxy->id,
            'phase' => 'resting', 'health' => 100, 'rules' => [
                'max_health' => 500000, 'breath_percent' => 20, 'pursuit_hours' => 2, 'bite_hours' => 1,
                'rebuild_hours' => 3, 'first' => 'tribute', 'tribute_metal' => 570, 'tribute_hours' => 3,
                'second' => 'breach', 'defense_percent' => 30, 'third' => 'core', 'colony' => 'ravaged', 'repair' => 'free',
            ],
        ]];
        $this->em->persist($event);
        $this->em->flush();
        $total = $this->totalShips();
        $page = $this->client->request('GET', '/carte?system='.$this->home->solarSystem->id);
        self::assertResponseIsSuccessful();
        $page = $this->client->click($page->selectLink('Préparer un assaut')->link());
        self::assertResponseIsSuccessful();
        $path = '/evenements/voraclys/'.$event->id.'/flotte';
        $form = $page->selectButton('Calculer le devis')->form(['ships[fighter][basic]' => '1']);
        $quote = $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Confirmer le départ', $quote->text());
        self::assertStringContainsString('Tribut en métal', $quote->text());
        self::assertStringContainsString('570', $quote->text());
        self::assertStringContainsString('1 sur 1', $quote->text());
        self::assertStringContainsString($this->home->name, $quote->text());
        self::assertStringContainsString('Garde du dernier rempart', $quote->text());
        $confirmation = $quote->selectButton('Confirmer et envoyer la flotte')->form();
        $travel = ['playerUniverse' => $member, 'mission' => 'voraclys_assault'];
        self::assertSame(0, $this->em->getRepository(Fleet::class)->count($travel));
        $this->client->submit($confirmation);
        self::assertResponseRedirects('/flottes', 303);
        $this->client->submit($confirmation);
        self::assertResponseRedirects($path, 303);
        self::assertSame(1, $this->em->getRepository(Fleet::class)->count($travel));
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy($travel);
        self::assertSame($event->id, $fleet->navigation['voraclys_event']);
        $member = $fleet->playerUniverse;
        $old = $fleet->dispatchToken;
        $this->clock->sleep(max(1, intdiv($fleet->travelSeconds, 3)));
        $recall = self::getContainer()->get(FleetRecallService::class);
        $quote = $recall->preview($member, $fleet);
        self::assertTrue($recall->recall($member, $fleet->id, null, $quote['version'], str_repeat('c', 32)));
        $new = $fleet->dispatchToken;
        $this->clock->sleep($fleet->travelSeconds + 1);
        $service = self::getContainer()->get(FleetService::class);
        $service->arrive($fleet->id, $old);
        self::assertSame('returning', $fleet->status);
        $service->arrive($fleet->id, $new);
        $service->arrive($fleet->id, $new);
        self::assertSame('completed', $fleet->status);
        self::assertSame('resting', $event->parameters['voraclys']['phase']);
        self::assertSame($total, $this->totalShips());
        // Le premier round connaît déjà le port exposé. Seul le signal public de départ doit sortir dans le HTML.
        $event = $this->em->find(\App\Entity\GameEvent::class, $event->id);
        $home = $this->em->find(Planet::class, $this->home->id);
        $source = $this->unexploredSystem();
        $event->parameters['voraclys'] = array_replace($event->parameters['voraclys'], [
            'system' => $source->id, 'phase' => 'assault', 'initiator' => $member->id,
            'target' => $home->id, 'target_acquisition' => $home->acquisitionKey(),
            'target_system' => $home->solarSystem->id, 'target_galaxy' => $home->solarSystem->galaxy->id,
        ]);
        $this->em->flush();
        $page = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        parse_str(parse_url($page->selectLink('Retour à Galaxie')->link()->getUri(), PHP_URL_QUERY), $mapQuery);
        self::assertSame((string) $source->id, $mapQuery['system']);
        self::assertStringNotContainsString('Colonie menacée', $page->text());

        $event = $this->em->find(\App\Entity\GameEvent::class, $event->id);
        $event->parameters['voraclys'] = array_replace($event->parameters['voraclys'], [
            'phase' => 'siege', 'started_at' => $this->clock->now()->getTimestamp() - 7200,
            'bite' => 1, 'bite_due' => $this->clock->now()->getTimestamp() + 3600,
        ]);
        $this->em->flush();
        $page = $this->client->request('GET', $path);
        $quote = $this->client->submit($page->selectButton('Calculer le devis')->form(['ships[fighter][basic]' => '1']));
        self::assertStringContainsString('Morsures déjà subies · 1/3', $quote->text());
        $event = $this->em->find(\App\Entity\GameEvent::class, $event->id);
        $event->parameters['voraclys']['bite'] = 2;
        $event->parameters['voraclys']['bite_due'] += 3600;
        $this->em->flush();
        $stale = $this->client->submit($quote->selectButton('Confirmer et envoyer la flotte')->form());
        self::assertStringContainsString('La situation ou le coût de la flotte a changé', $stale->text());
        self::assertSame(0, $this->em->getRepository(Fleet::class)->count(['mission' => 'voraclys_defend']));
        $this->client->request('GET', $path.'?colony='.$this->target->id);
        self::assertResponseStatusCodeSame(404);
    }

    private function totalShips(): int { return (int)$this->em->getConnection()->fetchOne('SELECT SUM(quantity) FROM fleet_ship'); }
    private function state(int $id): array { return $this->em->getConnection()->fetchAssociative('SELECT status,arrival_at,departure_at,cargo,reserved_fuel,orbit_fuel,dispatch_token,return_planet_id,navigation FROM fleet WHERE id=?',[$id]); }

    #[\PHPUnit\Framework\Attributes\DataProvider('missions')]
    public function testEveryOutboundMissionCanReturnWithoutCompletingItsGoal(string $mission): void
    {
        $total=$this->totalShips();$f=$this->send($mission);$oldToken=$f->dispatchToken;$originalSeconds=$f->travelSeconds;
        $connection = $this->em->getConnection();
        $ledger = fn (): array => $connection->fetchAllAssociative(
            'SELECT phase, hydrogen FROM fleet_fuel_expense WHERE fleet_id = ? ORDER BY burned_at', [$f->id],
        );
        self::assertSame([], $ledger(), 'Le départ réserve du carburant et ne le dépense pas.');
        $this->clock->sleep(max(1,(int)floor($originalSeconds/4)));
        $service=self::getContainer()->get(FleetRecallService::class);$m=$this->player->currentPlayerUniverse;$q=$service->preview($m,$f);
        $cargo=$f->cargo;$stock=$this->em->getConnection()->fetchAllAssociative('SELECT resource_type,current_stock FROM planet_resource WHERE planet_id=? ORDER BY resource_type',[$this->home->id]);
        self::assertTrue($service->recall($m,$f->id,null,$q['version'],str_repeat('b',32)));
        self::assertSame('returning',$f->status);self::assertSame($this->home->id,$f->returnPlanet->id);
        self::assertEqualsWithDelta(($cargo['hydrogen']??0)-$q['spent_now'],$f->cargo['hydrogen'],.000001);
        self::assertEqualsWithDelta($q['return_fuel'],$f->reservedFuel,.000001);
        self::assertSame($stock,$this->em->getConnection()->fetchAllAssociative('SELECT resource_type,current_stock FROM planet_resource WHERE planet_id=? ORDER BY resource_type',[$this->home->id]));
        self::assertFalse($service->recall($m,$f->id,null,$q['version'],str_repeat('b',32)));
        $newToken=$f->dispatchToken;self::getContainer()->get(FleetService::class)->arrive($f->id,$oldToken);self::assertSame('returning',$f->status);
        $this->clock->sleep($f->travelSeconds+1);self::getContainer()->get(FleetService::class)->arrive($f->id,$oldToken);self::assertSame('returning',$f->status);
        self::getContainer()->get(FleetService::class)->arrive($f->id,$newToken);
        self::assertSame('completed',$f->status);self::assertSame($total,$this->totalShips());
        self::getContainer()->get(FleetService::class)->arrive($f->id,$newToken);self::assertSame($total,$this->totalShips());
        $expected = array_filter(['player_recall' => $q['spent_now'], 'return' => $q['return_fuel']]);
        $totalByPhase = array_column($ledger(), 'hydrogen', 'phase');
        self::assertSame(array_keys($expected), array_keys($totalByPhase));
        foreach ($expected as $phase => $amount) {
            self::assertEqualsWithDelta($amount, (float) $totalByPhase[$phase], 1e-6);
        }
        self::assertCount(count($expected), $ledger(), 'La nouvelle livraison du même trajet ne brûle rien.');

        self::assertSame($this->peer->currentPlayerUniverse->id,$this->target->owner->id);self::assertNull($this->virgin->owner);self::assertNull($this->npc->owner);
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM espionage_report'));
        if ($mission === 'explore') {
            self::assertSame(0, $this->em->getRepository(PlayerDiscovery::class)->count([
                'playerUniverse' => $m, 'solarSystem' => $f->destinationSystem,
            ]));
        }
        if($mission==='transport') {
            $report=$this->em->getRepository(TransportReport::class)->findOneBy(['fleet'=>$f]);
            self::assertSame('refused',$report->status);self::assertSame('player_recall',$report->snapshot['refusal_reason']);
            self::assertEqualsWithDelta(50, $report->snapshot['returned']['hydrogen'], .000001);
            self::assertEqualsWithDelta(50, ($report->snapshot['returned_deposited']['hydrogen'] ?? 0) + ($report->snapshot['return_overflow']['hydrogen'] ?? 0), .000001);
            self::assertSame([],$report->snapshot['delivered']);self::assertEqualsWithDelta(100,($report->snapshot['returned_deposited']['metal']??0)+($report->snapshot['return_overflow']['metal']??0),.000001);
        }
    }
    #[\PHPUnit\Framework\Attributes\TestWith([false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    public function testRecallReturnsUnusedFuelOnlyForEligibleFleetWithAnArrival(bool $legacy, bool $destroyed): void
    {
        $f = $this->send();
        if ($legacy) {
            unset($f->navigation[Fleet::PLANETARY_FUEL_REFUND]);
            $this->em->flush();
        }
        $this->clock->sleep(max(1, intdiv($f->travelSeconds, 4)));
        $member = $f->playerUniverse;
        $service = self::getContainer()->get(FleetRecallService::class);
        $quote = $service->preview($member, $f);
        self::assertGreaterThan(0.0, $quote['unused_fuel']);
        self::assertTrue($service->recall($member, $f->id, null, $quote['version'], str_repeat('b', 32)));
        $stock = $this->em->getRepository(\App\Entity\PlanetResource::class)->findOneBy([
            'planet' => $this->home, 'resourceType' => 'hydrogen',
        ]);
        $stock->currentStock = 100;
        foreach ($this->em->getRepository(\App\Entity\PlanetResource::class)->findBy(['planet' => $this->home]) as $resource) {
            $resource->lastUpdatedAt = $f->arrivalAt;
        }
        if ($destroyed) {
            foreach ($this->em->getRepository(FleetShip::class)->findBy(['fleet' => $f]) as $ship) {
                $this->em->remove($ship);
            }
            $f->status = 'destroyed';
        }
        $this->em->flush();
        $token = $f->dispatchToken;
        $fleets = self::getContainer()->get(FleetService::class);
        $this->clock->sleep($f->travelSeconds);
        $fleets->arrive($f->id, $token);
        $fleets->arrive($f->id, $token);
        self::assertEqualsWithDelta($destroyed ? 100.0 : ($legacy ? 150.0 : 150.0 + $quote['unused_fuel']), $stock->currentStock, 1e-8);
    }

    public static function missions(): array { return array_map(fn($m)=>[$m],['explore','colonize','transport','attack','conquer','defend','orbit','spy']); }

    public function testHistoricallyBoostedFlightKeepsActualProgressAndOldMessagesAreObsolete(): void
    {
        $fleet = $this->send();
        $membership = $this->player->currentPlayerUniverse;
        $this->clock->sleep(max(1, (int) floor($fleet->travelSeconds / 4)));
        $navigation = self::getContainer()->get(FleetNavigation::class);
        $fleetService = self::getContainer()->get(FleetService::class);
        $manager = self::getContainer()->get(\App\Manager\GameManager::class);
        $tokens = [$fleet->dispatchToken];
        $originalProgress = $navigation->progress($fleet, $this->clock->now());

        // Représenter une trajectoire déjà accélérée, sans repasser par l’inventaire.
        foreach ([1, 2] as $index) {
            $now = $this->clock->now();
            $previousProgress = $navigation->progress($fleet, $now);
            $remaining = $fleet->arrivalAt->getTimestamp() - $now->getTimestamp();
            $deadline = $now->modify('+'.max(1, (int) ceil($remaining * .75)).' seconds');
            $manager->transaction(function () use ($manager, $fleetService, $fleet, $membership, $index, $now, $deadline): void {
                $manager->lock($membership);
                $manager->lock($membership->universe);
                $manager->lock($fleet->homePlanet);
                $manager->lock($fleet);
                $fleetService->rescheduleForAdministrationLocked($fleet, $deadline);
                $boost = new PlayerBoost();
                $boost->playerUniverse = $membership;
                $boost->sourceType = 'event';
                $boost->sourceKey = 'recall-test-'.$index;
                $boost->earnedAt = $now;
                $boost->status = 'used';
                $boost->usedAt = $now;
                $boost->operationType = 'fleet';
                $boost->operationId = $fleet->id;
                $this->em->persist($boost);
            });
            $tokens[] = $fleet->dispatchToken;
            self::assertEqualsWithDelta($previousProgress, $navigation->progress($fleet, $now), .000001);
            $this->clock->sleep(1);
        }

        $service = self::getContainer()->get(FleetRecallService::class);
        $quote = $service->preview($membership, $fleet);
        self::assertGreaterThan($originalProgress, $quote['progress']);
        $service->recall($membership, $fleet->id, null, $quote['version'], str_repeat('b', 32));
        foreach ($tokens as $obsoleteToken) {
            $fleetService->arrive($fleet->id, $obsoleteToken);
            self::assertSame('returning', $fleet->status);
        }
        self::assertSame(2, $this->em->getRepository(PlayerBoost::class)->count(['status' => 'used', 'operationType' => 'fleet']));
    }

    public function testOrbitRecallConsumesOnlyItsElapsedShareAndPendingOrbitReturns(): void
    {
        $f=$this->send('orbit');$this->clock->sleep($f->travelSeconds+1);
        self::getContainer()->get(FleetService::class)->arrive($f->id,$f->dispatchToken);
        if($f->status==='orbit_pending') self::getContainer()->get(FleetService::class)->decideOrbit($this->peer->currentPlayerUniverse,$f->id,true);
        self::assertSame('orbiting',$f->status);
        $orbitFuel=$f->orbitFuel;$hydrogen=$f->cargo['hydrogen'];$this->clock->sleep(900);
        $recalls=self::getContainer()->get(FleetRecallService::class);$q=$recalls->preview($this->player->currentPlayerUniverse,$f);
        self::assertEqualsWithDelta($orbitFuel/4,$q['spent_now'],.000001);
        $recalls->recall($this->player->currentPlayerUniverse,$f->id,null,$q['version'],str_repeat('b',32));
        self::assertEqualsWithDelta($hydrogen-$orbitFuel/4,$f->cargo['hydrogen'],.000001);self::assertSame(0.0,$f->orbitFuel);
    }

    public function testArrivedPendingOrbitCanBeRecalledWithoutBurningOrbitFuel(): void
    {
        $f=$this->send('orbit');unset($f->navigation['orbit_request']);$this->em->flush();$this->clock->sleep($f->travelSeconds+1);
        self::getContainer()->get(FleetService::class)->arrive($f->id,$f->dispatchToken);
        self::assertSame('orbit_pending',$f->status);$hydrogen=$f->cargo['hydrogen'];
        $service=self::getContainer()->get(FleetRecallService::class);$q=$service->preview($this->player->currentPlayerUniverse,$f);
        self::assertSame(0.0,$q['spent_now']);$service->recall($this->player->currentPlayerUniverse,$f->id,null,$q['version'],str_repeat('b',32));
        self::assertEqualsWithDelta($hydrogen,$f->cargo['hydrogen'],.000001);self::assertSame('returning',$f->status);
    }

    public function testPendingOrbitRoundingNeverCreatesFuelOrRefusesAnOtherwiseFundedReturn(): void
    {
        $f=$this->send('orbit');unset($f->navigation['orbit_request']);$this->em->flush();$this->clock->sleep($f->travelSeconds+1);
        self::getContainer()->get(FleetService::class)->arrive($f->id,$f->dispatchToken);
        self::assertSame('orbit_pending',$f->status);
        $f->orbitFuel=0;$f->reservedFuel=$f->cargo['hydrogen']+5e-10;$this->em->flush();
        $service=self::getContainer()->get(FleetRecallService::class);
        $q=$service->preview($this->player->currentPlayerUniverse,$f);
        self::assertLessThanOrEqual($f->cargo['hydrogen'],$q['return_fuel']);
        $before=$f->cargo['hydrogen'];$ships=$this->totalShips();
        $service->recall($this->player->currentPlayerUniverse,$f->id,null,$q['version'],str_repeat('b',32));
        self::assertSame('returning',$f->status);self::assertLessThanOrEqual($f->cargo['hydrogen'],$f->reservedFuel);
        self::assertEqualsWithDelta($before,$f->cargo['hydrogen'],1e-12);self::assertSame($ships,$this->totalShips());
    }

    public function testLostOriginUsesChosenOwnedColonyAndPreservesFreight(): void
    {
        $f=$this->send();$oldHome=$this->home->id;$m=$this->player->currentPlayerUniverse;
        $this->home->owner=$this->peer->currentPlayerUniverse;$this->target->owner=$m;$this->em->flush();$this->clock->sleep(max(1,(int)floor($f->travelSeconds/2)));
        $service=self::getContainer()->get(FleetRecallService::class);$q=$service->preview($m,$f,$this->target->id);
        self::assertTrue($q['origin_lost']);self::assertEqualsWithDelta(50,$q['freight']['hydrogen'],.000001);
        $service->recall($m,$f->id,$this->target->id,$q['version'],str_repeat('b',32));self::assertSame($oldHome,$f->homePlanet->id);
        $this->clock->sleep($f->travelSeconds+1);self::getContainer()->get(FleetService::class)->arrive($f->id,$f->dispatchToken);
        self::assertSame('completed',$f->status);$idle=$this->em->getRepository(Fleet::class)->findOneBy(['homePlanet'=>$this->target,'playerUniverse'=>$m,'status'=>'idle']);self::assertNotNull($idle);
        self::assertSame(1,$this->em->getRepository(FleetShip::class)->findOneBy(['fleet'=>$idle,'slug'=>'transport'])->quantity);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fuelSnapshots')]
    public function testLostOriginRecallKeepsDepartureFuelAfterCatalogRebalance(bool $legacy): void
    {
        $membership=$this->player->currentPlayerUniverse;$original=$membership->universe->gameSettings;
        $settings=$original;
        foreach (['transport','fighter'] as $slug) {
            $settings['catalog_overrides']['ships'][$slug]=['fuel_travel_system'=>.5,'fuel_travel_galaxy'=>2,'fuel_orbit'=>.3];
        }
        $membership->universe->gameSettings=$settings;$this->em->flush();
        $fleet=$this->send();
        // Simuler un départ ancien ou un départ figé, puis la bascule du catalogue.
        if ($legacy) unset($fleet->navigation['fuel_profiles']);
        $membership->universe->gameSettings=$original;
        $this->home->owner=$this->peer->currentPlayerUniverse;$this->target->owner=$membership;$this->em->flush();
        $this->clock->sleep(max(1,(int)floor($fleet->travelSeconds/2)));
        $navigation=self::getContainer()->get(FleetNavigation::class);
        $point=$navigation->traveled($fleet->navigation,$navigation->progress($fleet,$this->clock->now()))['point'];
        $system=$this->target->solarSystem;
        $distances=$navigation->distances($point,[$system->id,$system->galaxy->id,$system->coordX,$system->coordY,$this->target->position]);
        $expected=$distances['normal']+4*$distances['hyper']; // Deux vaisseaux à 0,5 / 2 H par distance.
        $before=$this->state($fleet->id);$service=self::getContainer()->get(FleetRecallService::class);
        $quote=$service->preview($membership,$fleet,$this->target->id);
        self::assertEqualsWithDelta($expected,$quote['return_fuel'],1e-8);
        self::assertSame($before,$this->state($fleet->id),'Le devis ne réécrit pas la mission ni son paiement.');
        self::assertTrue($service->recall($membership,$fleet->id,$this->target->id,$quote['version'],str_repeat('b',32)));
        self::assertEqualsWithDelta($expected,$fleet->reservedFuel,1e-8);
        self::assertEqualsWithDelta(50,$quote['freight']['hydrogen'],1e-8);
    }

    public static function fuelSnapshots(): array
    {
        return ['historical'=>[true],'frozen'=>[false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRefusalNeverChangesFleetOrRecordsReceipt(string $scenario): void
    {
        $f=$this->send();$m=$this->player->currentPlayerUniverse;$return=null;
        if(in_array($scenario,['returning','occupying','attacking','defending'],true)) $f->status=$scenario;
        if($scenario==='expired') $this->clock->sleep($f->travelSeconds+1);
        if($scenario==='legacy') { $f->navigation=null;$f->arrivalAt=$f->arrivalAt->modify('-1 second'); }
        if($scenario==='lost') $this->home->owner=$this->peer->currentPlayerUniverse;
        if($scenario==='foreign_fleet') $m=$this->peer->currentPlayerUniverse;
        if($scenario==='combat') {
            $e=new CombatEvent();$e->planet=$this->target;$e->startedAt=$this->clock->now();$e->resolveAt=$this->clock->now()->modify('+10 minutes');$e->seed=1;$this->em->persist($e);
            $cp=new CombatParticipant();$cp->combatEvent=$e;$cp->fleet=$f;$cp->playerUniverse=$this->player->currentPlayerUniverse;$cp->role='attacker';$cp->arrivalAt=$e->startedAt;$this->em->persist($cp);
        }
        if($scenario==='fuel') {
            $this->home->owner=$this->peer->currentPlayerUniverse;$this->virgin->owner=$this->player->currentPlayerUniverse;
            $f->reservedFuel=.000001;
            $return=$this->virgin->id;$this->clock->sleep(1);
        }
        $this->em->flush();$before=$this->state($f->id);$connection=$this->em->getConnection();$version=$scenario==='version'?'stale':hash('sha256',$f->dispatchToken);
        $this->expectException(\DomainException::class);
        try { self::getContainer()->get(FleetRecallService::class)->recall($m,$f->id,$return,$version,str_repeat('b',32)); }
        finally {
            self::assertSame($before,$connection->fetchAssociative('SELECT status,arrival_at,departure_at,cargo,reserved_fuel,orbit_fuel,dispatch_token,return_planet_id,navigation FROM fleet WHERE id=?',[$f->id]));
            self::assertSame(0,(int)$connection->fetchOne('SELECT COUNT(*) FROM action_receipt WHERE request_key=?',[str_repeat('b',32)]));
        }
    }
    public static function refusals(): array { return array_map(fn($s)=>[$s],['returning','occupying','attacking','defending','expired','legacy','lost','foreign_fleet','combat','fuel','version']); }

    public function testUnboostedLocalLegacyFlightCanBeReconstructed(): void
    {
        $f=$this->send();$f->navigation=null;$this->em->flush();$this->clock->sleep(1);
        $service=self::getContainer()->get(FleetRecallService::class);$q=$service->preview($this->player->currentPlayerUniverse,$f);
        self::assertGreaterThan(0,$q['progress']);
        $service->recall($this->player->currentPlayerUniverse,$f->id,null,$q['version'],str_repeat('b',32));
        self::assertSame('returning',$f->status);self::assertSame(1,$f->navigation['version']);
    }

    public function testLegacyBoostWithoutNavigationIsRejectedWithoutMutation(): void
    {
        $f=$this->send();$f->navigation=null;$this->clock->sleep(1);
        $boost=new PlayerBoost();$boost->playerUniverse=$this->player->currentPlayerUniverse;$boost->sourceType='admin';$boost->sourceKey='legacy-recall';
        $boost->status='used';$boost->earnedAt=$f->departureAt;$boost->usedAt=$this->clock->now();$boost->operationType='fleet';$boost->operationId=$f->id;$this->em->persist($boost);$this->em->flush();
        $before=$this->state($f->id);$this->expectException(\DomainException::class);
        try { self::getContainer()->get(FleetRecallService::class)->preview($this->player->currentPlayerUniverse,$f); }
        finally { self::assertSame($before,$this->state($f->id)); }
    }

    public function testDistantFallbackRefusesInsufficientFuelWithoutUsingPlanetStocks(): void
    {
        $f=$this->send();$m=$this->player->currentPlayerUniverse;$fallback=null;
        foreach($this->em->getRepository(Planet::class)->findAll() as $planet) if($planet->solarSystem->galaxy->id===$this->home->solarSystem->galaxy->id && $planet->solarSystem->id!==$this->home->solarSystem->id) { $fallback=$planet;break; }
        self::assertNotNull($fallback);$fallback->owner=$m;$fallback->solarSystem->coordX=$this->home->solarSystem->coordX+1000;
        $this->home->owner=$this->peer->currentPlayerUniverse;$this->em->flush();$this->clock->sleep(1);
        $connection=$this->em->getConnection();$state=$this->state($f->id);$stocks=$connection->fetchAllAssociative('SELECT planet_id,resource_type,current_stock FROM planet_resource ORDER BY planet_id,resource_type');
        $this->expectException(\DomainException::class);
        try { self::getContainer()->get(FleetRecallService::class)->recall($m,$f->id,$fallback->id,hash('sha256',$f->dispatchToken),str_repeat('b',32)); }
        finally {
            self::assertSame($state,$connection->fetchAssociative('SELECT status,arrival_at,departure_at,cargo,reserved_fuel,orbit_fuel,dispatch_token,return_planet_id,navigation FROM fleet WHERE id=?',[$f->id]));
            self::assertSame($stocks,$connection->fetchAllAssociative('SELECT planet_id,resource_type,current_stock FROM planet_resource ORDER BY planet_id,resource_type'));
        }
    }

    public function testHttpRecallIsPrivateCsrfProtectedAndConfirmed(): void
    {
        $f=$this->send();$this->clock->sleep(1);$url='/flottes/'.$f->id.'/rappel';$crawler=$this->client->request('GET',$url);self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1','Rappeler la flotte');$form=$crawler->selectButton('Confirmer le rappel')->form();$this->client->submit($form);self::assertResponseRedirects();
        self::assertSame('returning',$this->state($f->id)['status']);
        $this->client->request('POST',$url,['_token'=>'forged']);self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->peer);$this->client->request('GET',$url);self::assertResponseStatusCodeSame(404);
    }
}
