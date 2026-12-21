<?php
namespace App\Tests\Controller;
use App\Entity\{Player,Universe,Planet,PlanetBuilding,Fleet,FleetShip,QueueItem,SolarSystem,Galaxy,PlayerDiscovery};
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter,UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
final class GameplayAccessTest extends WebTestCase
{
    private $client;
    private EntityManagerInterface $em;
    protected function setUp():void
    {
        $this->client=static::createClient([],['HTTP_HOST'=>'genesis-reborn.localhost','HTTP_ORIGIN'=>'http://genesis-reborn.localhost']);
        $this->em=static::getContainer()->get(EntityManagerInterface::class);$params=$this->em->getConnection()->getParams();
        if(($params['host']??'')!=='database-test'||($params['dbname']??'')!=='genesis_v2_test') throw new \RuntimeException('Base de test non isolée.');
        $tool=new SchemaTool($this->em);$meta=$this->em->getMetadataFactory()->getAllMetadata();$tool->dropSchema($meta);$tool->createSchema($meta);
        static::getContainer()->get(UniverseImporter::class)->import();
    }
    private function player(string $name):array
    {
        $d=new RegistrationData();$d->email=strtolower($name).'@example.test';$d->username=$name;$d->plainPassword='A-test-password-2026';$p=static::getContainer()->get(RegistrationService::class)->register($d);
        $u=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'turbo-1']);static::getContainer()->get(UniverseService::class)->select($p,$u->id);
        $planet=$this->em->getRepository(Planet::class)->findOneBy(['owner'=>$p->currentPlayerUniverse]);
        $f=new Fleet();$f->playerUniverse=$p->currentPlayerUniverse;$f->homePlanet=$planet;$this->em->persist($f);
        foreach(['probe','transport','colony_ship'] as $slug){$s=new FleetShip();$s->fleet=$f;$s->slug=$slug;$s->quantity=1;$this->em->persist($s);}$this->em->flush();return [$p,$planet];
    }

    public function testAdminConsoleRequiresRoleAndSuspensionRevokesActiveSession(): void
    {
        [$player] = $this->player('RegularPlayer');
        $this->client->loginUser($player);
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/acces-refuse');
        $this->client->request('GET', '/admin/rubriques/players');
        self::assertResponseRedirects('/acces-refuse');

        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, '/admin/sauvegardes');
            self::assertResponseRedirects('/acces-refuse');
        }

        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $player = $this->em->find(Player::class, $player->id);
        $player->lockedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->client->request('GET', '/profil');
        self::assertResponseRedirects('http://genesis-reborn.localhost/connexion');

        $admin = $this->em->getRepository(Player::class)->findOneBy(['username' => 'RegularPlayer']);
        $admin->lockedAt = null;
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSame('Vue d’ensemble', $crawler->filter('h1')->text());
        self::assertCount(5, $crawler->filter('.admin-primary-link'));
        $this->client->request('GET', '/admin/rubriques/players');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Joueurs et modération');
    }

    public function testProjectDetailIsRestrictedToOwnGuildAndActiveUniverse(): void
    {
        $this->client->disableReboot();
        [$owner]=$this->player('ProjectDetailOwner');[$other]=$this->player('ProjectDetailOther');
        $universes=static::getContainer()->get(UniverseService::class);
        $omega=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'omega-1']);
        $universes->select($owner,$omega->id);$universes->select($other,$omega->id);
        $owner->roles=['ROLE_ADMIN'];$this->em->flush();
        $diplomacy=static::getContainer()->get(\App\Service\Player\DiplomacyService::class);
        $diplomacy->create($owner->currentPlayerUniverse,'Projet privé','PRIV');
        $definition=static::getContainer()->get(\App\Service\Player\GuildProjectDefinitionService::class)->save($owner,0,[
            'universe_id'=>$omega->id,'name'=>'Station privée','description'=>'Projet réservé à la guilde.','enabled'=>true,
            'stages'=>[['name'=>'Structure','costs'=>['metal'=>10]]],'minimums'=>['metal'=>2],
        ],0);
        $project=static::getContainer()->get(\App\Service\Player\GuildProjectService::class)->start($owner->currentPlayerUniverse,$definition->id,$definition->version);
        $path='/guildes/projets/'.$project->id;
        $this->client->loginUser($owner);$this->client->request('GET',$path);
        self::assertResponseIsSuccessful();self::assertSelectorTextSame('h1','Station privée');
        self::assertSelectorExists('form input[name="version"]');self::assertSelectorTextContains('.guild-project','Votre contribution');
        $this->client->loginUser($other);$this->client->request('GET',$path);self::assertResponseStatusCodeSame(404);
        $other=$this->em->find(Player::class,$other->id);
        $diplomacy->create($other->currentPlayerUniverse,'Autre projet','AUTR');
        $this->client->request('GET',$path);self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($owner);
        $owner=$this->em->find(Player::class,$owner->id);
        $turbo=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'turbo-1']);$universes->select($owner,$turbo->id);
        $this->client->request('GET',$path);self::assertResponseStatusCodeSame(404);
        $owner=$this->em->find(Player::class,$owner->id);$universes->select($owner,$omega->id);$this->client->request('GET','/guildes/projets/999999999');self::assertResponseStatusCodeSame(404);
    }

    public function testOtherPlayerPlanetResourcesAndActionsAreInaccessible():void
    {
        [$a,$own]=$this->player('Alpha');[$b,$foreign]=$this->player('Beta');$this->client->loginUser($a);
        foreach(['/planetes/'.$foreign->id,'/planetes/'.$foreign->id.'/ressources'] as $path){$this->client->request('GET',$path);self::assertResponseStatusCodeSame(404);}
        $this->client->request('POST','/planetes/'.$foreign->id.'/construire',['group'=>'buildings','slug'=>'mine_metal','_token'=>'forged']);self::assertResponseStatusCodeSame(404);
        $this->client->request('POST','/planetes/'.$own->id.'/construire',['group'=>'buildings','slug'=>'mine_metal','_token'=>'forged']);self::assertResponseStatusCodeSame(403);
    }
    public function testResourceEconomyRemainsPrivateAndScopedToTheActiveUniverse(): void
    {
        $this->client->disableReboot();
        [$player,$planet]=$this->player('EconomyOwner');$this->client->loginUser($player);
        $this->client->request('GET','/planetes/'.$planet->id.'/ressources');self::assertResponseIsSuccessful();
        $data=json_decode($this->client->getResponse()->getContent(),true,512,JSON_THROW_ON_ERROR);
        self::assertStringContainsString('private',$this->client->getResponse()->headers->get('Cache-Control'));
        foreach(['metal','nano','hydrogen','antimatter','electricity'] as $slug) {
            foreach(['gross','consumption','sources','consumptionSources','estimateSeconds','potentialGross','potentialSources','productionInputs','consumptionPotential','consumerSources'] as $field) self::assertArrayHasKey($field,$data[$slug]);
        }
        self::assertGreaterThan(0,$data['metal']['sources']['base']);
        foreach(['electricity','antimatter','hydrogen'] as $slug) self::assertEqualsWithDelta(0,$data[$slug]['sources']['base'],1e-9);
        $otherUniverse=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'omega-1']);
        static::getContainer()->get(UniverseService::class)->select($player,$otherUniverse->id);
        $this->client->request('GET','/planetes/'.$planet->id.'/ressources');self::assertResponseStatusCodeSame(404);
    }

    public function testFleetPreviewIsServerAuthoritativeAndCannotUseForeignOrigin():void
    {
        [$a,$own]=$this->player('Alpha');[$b,$foreign]=$this->player('Beta');$this->client->loginUser($a);
        $discoveries = $this->em->getRepository(PlayerDiscovery::class);
        $systems = $this->em->getRepository(SolarSystem::class)->findBy(['galaxy' => $own->solarSystem->galaxy], ['id' => 'ASC']);
        $unexplored = array_values(array_filter($systems, fn (SolarSystem $system): bool => !$discoveries->count([
            'playerUniverse' => $a->currentPlayerUniverse, 'solarSystem' => $system,
        ])));
        self::assertNotEmpty($unexplored);
        $destination = $unexplored[0];
        $crawler=$this->client->request('GET','/flottes/preparer');self::assertResponseIsSuccessful();$token=$crawler->filter('input[name="_token"]')->first()->attr('value');
        $payload=['_token'=>$token,'origin'=>$own->id,'mission'=>'explore','coordinates'=>$destination->galaxy->coordinateCode().':'.$destination->number(),'ratio'=>'0.5','ships'=>['probe'=>1],'cargo'=>[],'total_fuel'=>0,'seconds'=>0];
        $this->client->request('POST','/flottes/estimer',$payload);self::assertResponseIsSuccessful();$q=json_decode($this->client->getResponse()->getContent(),true);self::assertGreaterThan(0,$q['total_fuel']);self::assertGreaterThan(0,$q['seconds']);
        $payload['origin']=$foreign->id;$this->client->request('POST','/flottes/estimer',$payload);self::assertResponseStatusCodeSame(422);
        $payload['origin']=$own->id;$payload['ships']=['probe'=>999];$this->client->request('POST','/flottes/estimer',$payload);self::assertResponseIsSuccessful();$adjusted=json_decode($this->client->getResponse()->getContent(),true);self::assertSame(1,$adjusted['composition']['probe']['basic']);self::assertTrue($adjusted['adjusted']);
        foreach([['unknown'=>1,'probe'=>1],['probe'=>-1],['probe'=>'1.5']] as $invalid) {
            $payload['ships']=$invalid;$this->client->request('POST','/flottes/estimer',$payload);self::assertResponseStatusCodeSame(422);
        }
        $this->client->request('POST','/flottes/estimer',['_token'=>'invalid']);self::assertResponseStatusCodeSame(403);
    }
    public function testNotificationCookieAuthorizesOnlyCurrentMembership():void
    {
        [$a]=$this->player('Alpha');[$b]=$this->player('Beta');$ownId=$a->currentPlayerUniverse->id;$foreignId=$b->currentPlayerUniverse->id;$this->client->loginUser($a);
        $this->client->request('GET','/notifications/abonnement');self::assertResponseIsSuccessful();$cookies=$this->client->getResponse()->headers->getCookies();$jwt=null;
        foreach($cookies as $cookie) if($cookie->getName()==='mercureAuthorization') $jwt=$cookie->getValue();
        self::assertNotNull($jwt);$part=explode('.',$jwt)[1];$claims=json_decode(base64_decode(strtr($part,'-_','+/')),true);
        self::assertSame(['https://genesis-reborn.localhost/players/'.$ownId.'/events'],$claims['mercure']['subscribe']);self::assertStringNotContainsString('/players/'.$foreignId.'/events',json_encode($claims));
    }
    public function testClosedUniverseRedirectsMemberAndKeepsPlanet():void
    {
        [$player,$planet]=$this->player('Alpha');$universe=$player->currentPlayerUniverse->universe;
        $planetId=$planet->id;$universeId=$universe->id;
        $lifecycle=static::getContainer()->get(\App\Service\Universe\UniverseLifecycleService::class);
        $lifecycle->setEndDate($universeId,new \DateTimeImmutable('-1 hour'));
        $pending=$this->em->getRepository(\App\Entity\OutboxMessage::class)->findOneBy(['kind'=>'universe','targetId'=>$universeId]);
        $lifecycle->closeIfDue($universeId,$pending->token);
        $this->client->loginUser($player);$this->client->request('GET','/planetes/'.$planetId);
        self::assertResponseRedirects('http://genesis-reborn.localhost/univers');
        self::assertSame('closed',$this->em->find(Universe::class,$universeId)->status);
        self::assertNotNull($this->em->find(Planet::class,$planetId));
    }
    public function testProfileRequiresCurrentPasswordThenLogsOutAfterSave():void
    {
        [$a]=$this->player('Alpha');$this->client->loginUser($a);$crawler=$this->client->request('GET','/profil');self::assertResponseIsSuccessful();
        $form=$crawler->selectButton('Enregistrer mes identifiants')->form();$this->client->submit($form,['profile[email]'=>'updated@example.test','profile[username]'=>'Updated','profile[currentPassword]'=>'wrong']);self::assertResponseStatusCodeSame(422);
        $crawler=$this->client->request('GET','/profil');$form=$crawler->selectButton('Enregistrer mes identifiants')->form();$this->client->submit($form,['profile[email]'=>'updated@example.test','profile[username]'=>'Updated','profile[currentPassword]'=>'A-test-password-2026']);self::assertResponseRedirects('/connexion');
        $this->client->request('GET','/profil');self::assertResponseRedirects('http://genesis-reborn.localhost/connexion');
    }
    public function testColonySelectorPreservesOwnSelectionAndRejectsForeignPlanet():void
    {
        [$a,$first]=$this->player('Alpha');[$b,$foreign]=$this->player('Beta');
        $second=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$first->solarSystem,'owner'=>null]);
        $second->owner=$a->currentPlayerUniverse;static::getContainer()->get(\App\Service\Colony\ResourceService::class)->initialize($second);$this->em->flush();
        $secondId=$second->id;$foreignId=$foreign->id;$this->client->loginUser($a);
        $crawler=$this->client->request('GET','/planetes/'.$secondId.'?section=technologies');self::assertResponseIsSuccessful();
        self::assertCount(2,$crawler->filter('#sidebar-colony option'));self::assertSame((string)$secondId,$crawler->filter('#sidebar-colony option[selected]')->attr('value'));
        self::assertCount(0,$crawler->filter('#sidebar-colony option[value="'.$foreignId.'"]'));
        self::assertSame('page',$crawler->filter('a[data-colony-section="technologies"]')->attr('aria-current'));
        $this->client->request('GET','/');self::assertResponseRedirects('/planetes/'.$secondId);
        $this->client->request('GET','/?colony='.$foreignId);self::assertResponseStatusCodeSame(404);
    }

    public function testRewardPreviewIsPrivateAndReadsColoniesInBatches(): void
    {
        $this->client->disableReboot();
        [$player, $home] = $this->player('GuideStock');
        [, $foreign] = $this->player('GuideOther');
        $membership = $player->currentPlayerUniverse;
        $db = $this->em->getConnection();
        $this->client->loginUser($player);
        $url = '/premiers-pas?reward_planet='.$foreign->id;
        $free = $db->fetchFirstColumn('SELECT p.id FROM planet p JOIN solar_system s ON s.id=p.solar_system_id
            JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id=? AND p.owner_id IS NULL ORDER BY p.id LIMIT 11', [$membership->universe->id]);
        self::assertCount(11, $free);
        $queries = [];
        foreach ([0, 1, 12] as $count) {
            if ($count === 1) {
                $db->insert('first_step_reward', [
                    'player_id' => $player->id, 'source_membership_id' => $membership->id,
                    'step_key' => 'metal_mine', 'metal' => 96, 'nano' => 52,
                ]);
                $db->executeStatement("UPDATE planet_resource SET current_stock=9950.5, last_updated_at=UTC_TIMESTAMP()+INTERVAL 1 HOUR
                    WHERE planet_id=?", [$home->id]);
            } elseif ($count === 12) {
                foreach ($free as $id) {
                    $db->update('planet', ['owner_id' => $membership->id, 'acquired_at' => gmdate('Y-m-d H:i:s', $home->acquiredAt->getTimestamp() + 1)], ['id' => $id]);
                    foreach (['metal', 'nano'] as $slug) {
                        $db->insert('planet_resource', ['planet_id' => $id, 'resource_type' => $slug, 'current_stock' => 0,
                            'production_rate' => 0, 'last_updated_at' => gmdate('Y-m-d H:i:s')]);
                    }
                }
            }

            // Même page à chaud, avec de nouvelles entités Doctrine à chaque lecture.
            for ($i = 0; $i < 2; ++$i) {
                $this->em->clear();
                $before = (int) $db->fetchNumeric("SHOW SESSION STATUS LIKE 'Questions'")[1];
                $page = $this->client->request('GET', $url);
                $queries[$count] = (int) $db->fetchNumeric("SHOW SESSION STATUS LIKE 'Questions'")[1] - $before - 1;
                self::assertResponseIsSuccessful();
            }
        }
        self::assertLessThanOrEqual($queries[1] + 2, $queries[12]);
        // Les lectures de projection sont groupées. Marge pour les variations du bandeau commun.
        self::assertLessThanOrEqual($queries[0] + 10, $queries[1]);
        self::assertSelectorTextContains('#refund-room-metal_mine', 'libérez 47 métal et 3 nanos.');
        self::assertSelectorExists('#first-step-refund-metal_mine input[name="planet"][value="'.$home->id.'"]');
        self::assertCount(11, $page->filter('#first-step-refund-metal_mine [data-reward-fit]'));
        self::assertCount(0, $page->filter('[data-reward-fit="'.$foreign->id.'"]'));
        $this->client->click($page->filter('[data-reward-fit="'.$free[0].'"]')->link());
        self::assertSelectorTextContains('#refund-room-metal_mine', 'Place suffisante');
        self::assertSelectorExists('#first-step-refund-metal_mine input[name="planet"][value="'.$free[0].'"]');
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM first_step_reward WHERE claimed_at IS NOT NULL'));
    }

    public function testCatalogueShowsLegacyOrdersAboveTheNewCapWithoutEnablingAdd(): void
    {
        [$player, $planet] = $this->player('LegacyQueueUi');
        $now = new \DateTimeImmutable();
        $planet->buildingQueueStartedAt = $now;
        for ($index = 0; $index < 11; ++$index) {
            $item = new QueueItem();
            $item->planet = $planet;
            $item->playerUniverse = $player->currentPlayerUniverse;
            $item->queueType = 'building';
            $item->itemSlug = 'mine_metal';
            $item->itemLevel = $index + 1;
            $item->durationSeconds = 86400;
            $item->queuedAt = $now;
            $item->startedAt = $index === 0 ? $now : null;
            $item->dispatchToken = 'catalogue-'.$index;
            $this->em->persist($item);
        }
        $this->em->flush();

        $this->client->loginUser($player);
        $crawler = $this->client->request('GET', '/planetes/'.$planet->id.'?section=buildings');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-queue-type="building"] .queue-capacity', '11/10 commandes');
        $deadlines = $crawler->filter('[data-queue-type="building"] .catalog-follow-panel > p time');
        self::assertCount(2, $deadlines);
        $start = $now->setTimezone(new \DateTimeZone('UTC'));
        foreach ([1, 11] as $index => $days) {
            $finish = $start->modify("+$days days");
            self::assertSame($finish->format('c'), $deadlines->eq($index)->attr('datetime'));
            self::assertSame($finish->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m à H:i T'), $deadlines->eq($index)->text());
        }
        self::assertCount(11, $crawler->filter('[data-queue-type="building"] .queue-detail-item'));
        self::assertCount(11, $crawler->filter('[data-queue-type="building"] .queue-detail-item a'));
        self::assertSelectorTextContains('[data-queue-type="building"] .catalog-follow-panel', 'Les commandes déjà lancées sont conservées');
        self::assertSelectorTextSame('#item-mine_metal-basic .catalog-build-action:disabled .catalog-action-label', 'File pleine');
    }

    public function testSceneShowsQueueTotalAndOnlyOwnActiveFlightsAcrossColonies():void
    {
        [$a,$first]=$this->player('Alpha');[$b,$foreign]=$this->player('Beta');$m=$a->currentPlayerUniverse;
        $second=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$first->solarSystem,'owner'=>null]);
        $second->owner=$m;static::getContainer()->get(\App\Service\Colony\ResourceService::class)->initialize($second);
        $now=new \DateTimeImmutable();$start=$now->modify('-20 seconds');$first->buildingQueueStartedAt=$start;
        foreach([120,180] as $i=>$seconds){$q=new QueueItem();$q->planet=$first;$q->playerUniverse=$m;$q->queueType='building';$q->itemSlug='mine_metal';$q->itemLevel=$i+1;$q->durationSeconds=$seconds;$q->startedAt=$i===0?$start:null;$q->queuedAt=$start;$q->dispatchToken=\Symfony\Component\Uid\Uuid::v4()->toRfc4122();$this->em->persist($q);}
        $flight=new Fleet();$flight->playerUniverse=$m;$flight->homePlanet=$second;$flight->destination=$first;$flight->destinationSystem=$first->solarSystem;$flight->status='returning';$flight->mission='transport';$flight->departureAt=$start;$flight->arrivalAt=$now->modify('+90 seconds');$this->em->persist($flight);
        $enemy=new Fleet();$enemy->playerUniverse=$b->currentPlayerUniverse;$enemy->homePlanet=$foreign;$enemy->destinationSystem=$foreign->solarSystem;$enemy->status='traveling';$enemy->mission='explore';$enemy->departureAt=$start;$enemy->arrivalAt=$now->modify('+90 seconds');$this->em->persist($enemy);$this->em->flush();
        $flightId=$flight->id;$enemyId=$enemy->id;$this->client->loginUser($a);$crawler=$this->client->request('GET','/planetes/'.$first->id);self::assertResponseIsSuccessful();
        self::assertCount(3,$crawler->filter('.pont-files [data-queue-type]'));self::assertSame('+1',$crawler->filter('[data-queue-type="building"] .queue-extra')->text());
        self::assertSame($start->modify('+300 seconds')->format('c'),$crawler->filter('[data-queue-type="building"] [data-progress-total-value]')->attr('data-progress-total-value'));
        self::assertCount(1,$crawler->filter('[data-active-fleet="'.$flightId.'"]'));self::assertCount(0,$crawler->filter('[data-active-fleet="'.$enemyId.'"]'));
        self::assertStringContainsString('RETOUR',$crawler->filter('[data-active-fleet="'.$flightId.'"]')->text());
    }

    public function testMapMissionPrefillChecksDiscoveriesOwnershipAndUniverse():void
    {
        [$a,$own]=$this->player('Alpha');[$b,$foreign]=$this->player('Beta');
        $free=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$own->solarSystem,'owner'=>null]);$free->npcPlanet=false;
        $otherSystems=array_values(array_filter($this->em->getRepository(\App\Entity\SolarSystem::class)->findBy(['galaxy'=>$own->solarSystem->galaxy]),static fn(\App\Entity\SolarSystem $system):bool=>$system->id!==$own->solarSystem->id && $system->id!==$foreign->solarSystem->id));
        self::assertNotEmpty($otherSystems,'Le système de test doit contenir une destination non découverte.');
        $unknown=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$otherSystems[0]]);
        $discovery=$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse'=>$a->currentPlayerUniverse,'solarSystem'=>$foreign->solarSystem]);
        if(!$discovery){$discovery=new \App\Entity\PlayerDiscovery();$discovery->playerUniverse=$a->currentPlayerUniverse;$discovery->solarSystem=$foreign->solarSystem;$this->em->persist($discovery);}
        $this->em->flush();
        $outsideId=(int)$this->em->getConnection()->fetchOne('SELECT p.id FROM planet p JOIN solar_system s ON s.id=p.solar_system_id JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id <> ? LIMIT 1',[$a->currentPlayerUniverse->universe->id]);
        self::assertGreaterThan(0,$outsideId);
        $freeId=$free->id;$foreignId=$foreign->id;$unknownId=$unknown->id;$this->client->loginUser($a);
        $crawler=$this->client->request('GET','/flottes/preparer?mission=colonize&planet='.$freeId);self::assertResponseIsSuccessful();self::assertSame('colonize',$crawler->filter('select[name="mission"] option[selected]')->first()->attr('value'));self::assertSame($free->coordinates(),$crawler->filter('input[name="coordinates"]')->attr('value'));
        $this->client->request('GET','/flottes/preparer?mission=transport&planet='.$foreignId);self::assertResponseIsSuccessful();
        $this->client->request('GET','/flottes/preparer?mission=colonize&planet='.$foreignId);self::assertResponseStatusCodeSame(404);
        $this->client->request('GET','/flottes/preparer?mission=transport&planet='.$outsideId);self::assertResponseStatusCodeSame(404);
        $this->client->request('GET','/flottes/preparer?mission=colonize&planet='.$unknownId);self::assertResponseStatusCodeSame(404);
    }


    public function testGalaxyV2UsesPersistentSystemDataAndKeepsClassicGalaxy(): void
    {
        [$player, $planet] = $this->player('GalaxyV2Player');
        $membership = $player->currentPlayerUniverse;
        $homeGalaxy = new Galaxy();
        $homeGalaxy->universe = $membership->universe;
        $homeGalaxy->name = 'ZZ Regression Home';
        $this->em->persist($homeGalaxy);
        $planet->solarSystem->galaxy = $homeGalaxy;
        $this->em->flush();

        $flight = new Fleet();
        $flight->playerUniverse = $membership;
        $flight->homePlanet = $planet;
        $flight->destinationSystem = $planet->solarSystem;
        $flight->status = 'traveling';
        $flight->mission = 'explore';
        $flight->departureAt = new \DateTimeImmutable('-10 seconds');
        $flight->arrivalAt = new \DateTimeImmutable('+90 seconds');
        $this->em->persist($flight);
        $this->em->flush();

        $this->client->loginUser($player);
        $crawler = $this->client->request('GET', '/carte-v2');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.galaxy-v2[data-controller="galaxy-v2"]');
        self::assertSelectorExists('canvas.gv2-canvas--galaxy');
        self::assertSelectorExists('canvas.gv2-canvas--system');
        self::assertSelectorExists('canvas.gv2-canvas--planet');

        $raw = $crawler->filter('.galaxy-v2')->attr('data-galaxy-v2-map-value');
        $map = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($map['systems']);
        self::assertSame($homeGalaxy->coordinateCode(), $map['galaxy']);
        self::assertSame('explore', $map['flights'][0]['mission']);
        self::assertSame($flight->id, $map['flights'][0]['id']);

        $realSystem = $this->em->getRepository(SolarSystem::class)->find($planet->solarSystem->id);
        $serializedHome = current(array_filter($map['systems'], static fn (array $row): bool => $row['id'] === $realSystem->id));
        self::assertNotFalse($serializedHome);
        self::assertSame($realSystem->coordX, $serializedHome['x']);
        self::assertSame($realSystem->coordY, $serializedHome['y']);
        self::assertTrue($serializedHome['known']);
        self::assertContains($planet->name, array_column($serializedHome['planets'], 'name'));

        $this->client->request('GET', '/carte');
        self::assertResponseIsSuccessful();
    }

    public function testGalaxyV2ClassifiesDiscoveredPlanetsWithoutRevealingUnknownSystems(): void
    {
        [$player, $home] = $this->player('MapRelations');
        [$ally] = $this->player('MapAlly');
        [$enemy] = $this->player('MapEnemy');
        [$neutral] = $this->player('MapNeutral');
        $membership = $player->currentPlayerUniverse;
        $targets = array_values(array_filter(
            $this->em->getRepository(Planet::class)->findBy(['solarSystem' => $home->solarSystem]),
            static fn (Planet $planet): bool => $planet->id !== $home->id,
        ));
        $nextPosition = max(array_map(static fn (Planet $planet): int => $planet->position, [$home, ...$targets])) + 1;
        while (count($targets) < 5) {
            $planet = new Planet();
            $planet->solarSystem = $home->solarSystem;
            $planet->name = 'MapFixture'.$nextPosition;
            $planet->position = $nextPosition++;
            $this->em->persist($planet);
            $targets[] = $planet;
        }
        foreach ([$ally, $enemy, $neutral] as $index => $owner) {
            $targets[$index]->owner = $owner->currentPlayerUniverse;
            $targets[$index]->npcPlanet = false;
        }
        $targets[3]->owner = null;
        $targets[3]->npcPlanet = true;
        $targets[3]->conquestLevel = 4;
        $targets[4]->owner = null;
        $targets[4]->npcPlanet = false;
        $targets[4]->name = $home->solarSystem->name.' · '.$targets[4]->position;
        $targets[3]->name = 'Oreaiel';
        $guilds = [];
        foreach ([$membership, $enemy->currentPlayerUniverse] as $index => $member) {
            $guild = new \App\Entity\Guild();
            $guild->name = 'MapGuild'.$index;
            $guild->universe = $membership->universe;
            $guild->leader = $member;
            $this->em->persist($guild);
            $entry = new \App\Entity\GuildMember();
            $entry->guild = $guild;
            $entry->playerUniverse = $member;
            $this->em->persist($entry);
            $guilds[] = $guild;
        }
        $this->em->flush();
        $war = new \App\Entity\GuildRelation();
        $war->guildA = $guilds[0];
        $war->guildB = $guilds[1];
        $war->proposer = $guilds[0];
        $war->status = 'enemies';
        $this->em->persist($war);
        foreach ([$ally, $enemy] as $partner) {
            $contract = new \App\Entity\AllianceContract();
            $contract->playerA = $membership;
            $contract->playerB = $partner->currentPlayerUniverse;
            $contract->proposer = $membership;
            $contract->status = 'accepted';
            $this->em->persist($contract);
        }
        $this->em->flush();
        $this->client->loginUser($player);
        $crawler = $this->client->request('GET', '/carte-v2');
        self::assertResponseIsSuccessful();
        $map = json_decode($crawler->filter('.galaxy-v2')->attr('data-galaxy-v2-map-value'), true, 512, JSON_THROW_ON_ERROR);
        $homeRow = current(array_filter($map['systems'], static fn (array $row): bool => $row['id'] === $home->solarSystem->id));
        $relations = array_column($homeRow['planets'], 'relation', 'id');
        self::assertSame('own', $relations[$home->id]);
        // Une alliance personnelle se distingue désormais d’une alliance de guilde sur la carte.
        self::assertSame('commander', $relations[$targets[0]->id]);
        self::assertSame('enemy', $relations[$targets[1]->id]);
        self::assertSame('neutral', $relations[$targets[2]->id]);
        self::assertSame('npc', $relations[$targets[3]->id]);
        self::assertSame('uninhabited', $relations[$targets[4]->id]);
        // La colonne de position suffit lorsque le nom est la désignation générée du système.
        $unnamed = $crawler->filter('.gv2-planet-choice[data-planet-id="'.$targets[4]->id.'"]');
        self::assertSame('', $unnamed->filter('.gv2-planet-choice-name')->text());
        self::assertSame(sprintf('%02d', $targets[4]->position), $unnamed->filter('.gv2-planet-number')->text());
        self::assertSame('Oreaiel', $crawler->filter('.gv2-planet-choice[data-planet-id="'.$targets[3]->id.'"] .gv2-planet-choice-name')->text());
        $unknown = array_filter($map['systems'], static fn (array $row): bool => !$row['known']);
        self::assertNotEmpty($unknown);
        foreach ($unknown as $row) {
            self::assertSame([], $row['planets']);
            self::assertSame(0, $crawler->filter('template[data-gv2-system="'.$row['id'].'"] .gv2-planet-choice')->count());
        }
        self::assertSelectorCount(3, '.gv2-map-modes button');
    }
}
