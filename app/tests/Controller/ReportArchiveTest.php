<?php
namespace App\Tests\Controller;

use App\Entity\{CombatEvent, CombatLog, CombatParticipant, EspionageReport, Fleet, Planet, Player, PlayerDiscovery, ReportArchive, SolarSystem, TransportReport, Universe};
use App\Service\Combat\ReportArchiveService;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReportArchiveTest extends WebTestCase
{
    private $client;
    private EntityManagerInterface $em;
    private Player $player;
    private Player $recipient;
    private Player $outsider;
    private Player $foreign;
    private array $keys;

    protected function setUp(): void
    {
        $this->client = self::createClient([], ['HTTP_HOST'=>'genesis-reborn.localhost']);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params=$this->em->getConnection()->getParams();
        if (($params['host']??'')!=='database-test' || ($params['dbname']??'')!=='genesis_v2_test') throw new \RuntimeException('Base non isolée.');
        $tool=new SchemaTool($this->em);$metadata=$this->em->getMetadataFactory()->getAllMetadata();$tool->dropSchema($metadata);$tool->createSchema($metadata);
        self::getContainer()->get(UniverseImporter::class)->import();
        $this->player=$this->player('ArchiveOwner');$this->recipient=$this->player('ArchiveRecipient');
        $this->outsider=$this->player('ArchiveOutsider');$this->foreign=$this->player('ArchiveForeign','turbo-1');
        $member=$this->player->currentPlayerUniverse;$target=$this->home($this->recipient);
        $event=new CombatEvent();$event->planet=$target;$event->startedAt=new \DateTimeImmutable('2026-11-12T10:00:00Z');$event->resolveAt=$event->startedAt;$event->seed=1;$event->status='resolved';$this->em->persist($event);
        $combatFleet=new Fleet();$combatFleet->playerUniverse=$member;$combatFleet->homePlanet=$this->home($this->player);$this->em->persist($combatFleet);
        $cp=new CombatParticipant();$cp->fleet=$combatFleet;$cp->combatEvent=$event;$cp->playerUniverse=$member;$cp->role='attacker';$cp->arrivalAt=$event->startedAt;$this->em->persist($cp);
        $combat=new CombatLog();$combat->combatEvent=$event;$combat->outcome='attacker_wins';$combat->resolvedAt=new \DateTimeImmutable('2026-11-12T11:00:00Z');$combat->snapshot=['participants'=>[]];$this->em->persist($combat);
        $spy=new EspionageReport();$spy->sender=$member;$spy->target=$target;$spy->createdAt=new \DateTimeImmutable('2026-11-12T12:00:00Z');$this->em->persist($spy);
        $transport=$this->transport($this->player,$this->recipient,'2026-11-12T13:00:00Z');
        $this->em->flush();$this->keys=['combat:'.$combat->id,'espionage:'.$spy->id,'economy:'.$transport->id];
        $this->client->loginUser($this->player);
    }

    public function testAttackShortcutsUseTheActiveColonyAndOnlyDiscoveredReportTargets(): void
    {
        $member = $this->player->currentPlayerUniverse;
        $home = $this->home($this->player);
        $second = $this->em->getRepository(Planet::class)->findOneBy(['solarSystem' => $home->solarSystem, 'owner' => null, 'npcPlanet' => false]);
        self::assertNotNull($second);
        $second->owner = $member;
        $target = $this->em->createQuery('SELECT p FROM App\Entity\Planet p JOIN p.solarSystem s WHERE s.galaxy = :galaxy AND s != :home AND p.npcPlanet = true AND p.owner IS NULL')
            ->setParameter('galaxy', $home->solarSystem->galaxy)->setParameter('home', $home->solarSystem)->setMaxResults(1)->getSingleResult();
        [$combatId, $spyId] = array_map(static fn(string $key): int => (int) explode(':', $key)[1], $this->keys);
        $this->em->find(EspionageReport::class, $spyId)->target = $target;
        $this->em->find(CombatLog::class, $combatId)->combatEvent->planet = $target;
        $this->em->flush();
        $connection = $this->em->getConnection();
        $reports = ['/rapports/combat/'.$combatId, '/rapports/espionnage/'.$spyId];
        $this->client->request('GET', '/planetes/'.$second->id);
        self::assertResponseIsSuccessful();
        foreach ($reports as $url) {
            $page = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $page->selectLink('Attaquer'));
        }
        $connection->insert('player_discovery', ['player_universe_id' => $member->id, 'solar_system_id' => $target->solarSystem->id]);
        foreach ($reports as $url) {
            $page = $this->client->request('GET', $url);
            $link = $page->selectLink('Attaquer')->link();
            parse_str(parse_url($link->getUri(), PHP_URL_QUERY), $params);
            self::assertSame(['origin' => (string) $second->id, 'mission' => 'attack', 'planet' => (string) $target->id], $params);
            $this->client->click($link);
            self::assertResponseIsSuccessful();
            $page = $this->client->request('GET', $url);
            $this->client->submit($page->selectButton('Partager le rapport')->form());
            $shared = $this->client->followRedirect();
            self::assertCount(0, $shared->selectLink('Attaquer'));
        }
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM fleet WHERE status = 'traveling'"));
    }

    public function testReportPreferencesSeparateInboxFromBadgesWithoutLosingAccess(): void
    {
        $member = $this->player->currentPlayerUniverse;
        $recipient = $this->recipient->currentPlayerUniverse;
        [$combatId, $spyId, $transportId] = array_map(static fn (string $key): int => (int) explode(':', $key)[1], $this->keys);
        $combat = $this->em->find(CombatLog::class, $combatId);
        $spy = $this->em->find(EspionageReport::class, $spyId);
        $transport = $this->em->find(TransportReport::class, $transportId);
        $stationing = $this->transport($this->player, $this->player, '2026-11-12T14:00:00Z');
        $stationing->status = 'stationed';
        $request = new \App\Entity\DiplomaticReport($member, $recipient, 'orbit', 'requested', 'Alpha:1:1', null, new \DateTimeImmutable('2026-11-12T14:00:00Z'));
        $incomingSpy = new EspionageReport();
        $incomingSpy->sender = $recipient;
        $incomingSpy->target = $this->home($this->player);
        $incomingSpy->detectedBy = $member;
        $incomingSpy->result = 'detected';
        $incomingSpy->createdAt = new \DateTimeImmutable('2026-11-12T15:00:00Z');
        $this->em->persist($request);
        $this->em->persist($incomingSpy);
        foreach ([$combat, $spy, $transport, $stationing, $request, $incomingSpy] as $report) {
            $this->em->persist(new \App\Entity\ReportNotice($member, $report));
        }
        $this->em->persist(new \App\Entity\ReportNotice($recipient, $transport));
        // La pagination doit suivre le classement, pas filtrer les 50 premières fiches après coup.
        for ($i = 0; $i < 50; ++$i) {
            $this->transport($this->player, $this->recipient, '2026-11-12T16:00:00Z');
        }
        $this->em->flush();
        $stationingId = $stationing->id;

        $this->client->request('GET', '/rapports/non-lus');
        self::assertSame(6, json_decode($this->client->getResponse()->getContent(), true)['count']);
        $preferences = $this->client->request('GET', '/profil/preferences');
        $form = $preferences->selectButton('Enregistrer les paramètres')->form([
            'preferences[reportReception][transport_outgoing]' => 'filed',
            'preferences[reportReception][stationing]' => 'silent',
            'preferences[reportReception][attack]' => 'silent',
            'preferences[reportReception][spy]' => 'filed',
            'preferences[reportReception][orbit]' => 'filed',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/profil/preferences#preferences-enregistrees');

        $this->client->request('GET', '/rapports/non-lus');
        self::assertSame(['membership' => $member->id, 'count' => 2, 'urgent' => true], json_decode($this->client->getResponse()->getContent(), true));
        $inbox = $this->client->request('GET', '/rapports');
        self::assertCount(4, $inbox->filter('a.report-row'));
        self::assertCount(1, $inbox->filter('a.report-row[href^="/rapports/transport/'.$stationingId.'?"]'));
        self::assertCount(0, $inbox->filter('a.report-row[href^="/rapports/transport/'.$transportId.'?"]'));
        $filed = $this->client->click($inbox->selectLink('Rapports classés')->link());
        self::assertCount(50, $filed->filter('a.report-row'));
        $lastPage = $this->client->click($filed->selectLink('Page suivante')->link());
        self::assertCount(2, $lastPage->filter('a.report-row'));
        $detail = $this->client->click($lastPage->filter('a.report-row[href^="/rapports/transport/'.$transportId.'?"]')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('view=filtered', $detail->filter('a.report-back')->attr('href'));
        $lastPage = $this->client->click($detail->filter('a.report-back')->link());
        $this->client->submit($lastPage->filter('noscript button[name="remove"][value="economy:'.$transportId.'"]')->form());
        self::assertResponseRedirects();
        $this->client->request('GET', '/rapports/transport/'.$transportId);
        self::assertResponseStatusCodeSame(404);

        $this->client->loginUser($this->recipient);
        $this->client->request('GET', '/rapports/non-lus');
        self::assertSame(1, json_decode($this->client->getResponse()->getContent(), true)['count']);
        $otherView = $this->client->request('GET', '/rapports?view=filtered');
        self::assertCount(0, $otherView->filter('a.report-row'));
        $this->client->loginUser($this->foreign);
        $this->client->request('GET', '/rapports/transport/'.$transportId.'?view=filtered');
        self::assertResponseStatusCodeSame(404);
    }

    public function testCombatShowsPillagedResourcesOnlyToTheDebitedOwner(): void
    {
        $id = (int) explode(':', $this->keys[0])[1];
        $report = $this->em->find(CombatLog::class, $id);
        $planet = $report->combatEvent->planet;
        $fleet = $this->em->getRepository(CombatParticipant::class)->findOneBy(['combatEvent' => $report->combatEvent])->fleet;
        $report->snapshot = [
            'participants' => [[
                'fleet_id' => $fleet->id,
                'player_universe_id' => $this->player->currentPlayerUniverse->id,
                'role' => 'attacker',
            ]],
            'loot' => [
                'source_player_universe_id' => $this->recipient->currentPlayerUniverse->id,
                'total' => ['metal' => 1300, 'nano' => 90],
                'fleets' => [$fleet->id => ['metal' => 300]],
            ],
        ];
        $this->em->flush();
        $url = '/rapports/combat/'.$id;

        $this->client->loginUser($this->recipient);
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#combat-losses > section:nth-child(2) #combat-loot h3', 'Ressources pillées');
        self::assertSelectorTextSame('#combat-losses > section:nth-child(1) h2', 'Pertes adverses');
        self::assertSelectorTextContains('#combat-loot strong', '1 300 Métal');
        self::assertSelectorTextContains('#combat-loot strong', '90 Nano');
        $this->client->submit($page->selectButton('Partager le rapport')->form());
        self::assertResponseStatusCodeSame(303);
        $share = $this->client->getResponse()->headers->get('Location');
        $this->client->restart();
        $this->client->request('GET', $share);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#combat-loot');

        $this->client->loginUser($this->player);
        $this->client->request('GET', $url);
        self::assertSelectorTextSame('#combat-losses > section:nth-child(1) #combat-loot h3', 'Butin embarqué');
        self::assertSelectorTextSame('#combat-losses > section:nth-child(2) h2', 'Pertes adverses');
        self::assertSelectorTextSame('#combat-loot strong', '300 Métal');

        $this->client->loginUser($this->foreign);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($this->outsider);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $successor = $em->find(Player::class, $this->outsider->id);
        $target = $em->find(Planet::class, $planet->id);
        $target->acquireBy($successor->currentPlayerUniverse, new \DateTimeImmutable('2026-11-13T10:00:00Z'));
        $em->flush();
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#combat-loot strong', 'Détail indisponible');
    }

    public function testCombatIdentitiesFollowTheReadersOwnDiscoveries(): void
    {
        $id = (int) explode(':', $this->keys[0])[1];
        $report = $this->em->find(CombatLog::class, $id);
        $event = $report->combatEvent;
        $victim = $this->recipient->currentPlayerUniverse;
        $targetSystem = $event->planet->solarSystem;
        $origins = array_values(array_filter(
            $this->em->getRepository(SolarSystem::class)->findBy(['galaxy' => $targetSystem->galaxy]),
            static fn (SolarSystem $system): bool => $system->id !== $targetSystem->id,
        ));
        [$known, $unknown] = $origins;
        $first = $this->em->getRepository(CombatParticipant::class)->findOneBy(['combatEvent' => $event]);
        $secondFleet = new Fleet();
        $secondFleet->playerUniverse = $this->outsider->currentPlayerUniverse;
        $secondFleet->homePlanet = $this->home($this->outsider);
        $this->em->persist($secondFleet);
        $second = new CombatParticipant();
        $second->combatEvent = $event;
        $second->fleet = $secondFleet;
        $second->playerUniverse = $secondFleet->playerUniverse;
        $second->role = 'attacker';
        $second->arrivalAt = $event->startedAt;
        $this->em->persist($second);
        $this->em->flush();
        $report->snapshot = [
            'loot' => ['total' => [], 'source_player_universe_id' => $victim->id],
            'participants' => [
                ['fleet_id' => $first->fleet->id, 'player_universe_id' => $first->playerUniverse->id, 'role' => 'attacker',
                    'report_origin_system_id' => $known->id, 'report_origin_position' => 3, 'units' => [
                        ['slug' => 'fighter', 'label' => 'Chasseur d’assaut orbital', 'tier' => 'superior', 'quantity' => 16],
                        ['slug' => 'fighter', 'label' => 'Chasseur d’assaut orbital', 'tier' => 'intermediate', 'quantity' => 8],
                    ]],
                ['fleet_id' => $secondFleet->id, 'player_universe_id' => $second->playerUniverse->id, 'role' => 'attacker',
                    'report_origin_system_id' => $unknown->id, 'report_origin_position' => 5],
            ],
        ];

        $report->snapshot['losses'] = [$first->fleet->id.':fighter:superior' => 3, $first->fleet->id.':fighter:intermediate' => 2];
        $report->rounds = [['number' => 1, 'groups' => [
            $first->fleet->id.':fighter:superior' => ['shots' => 4, 'hits' => 3, 'lost' => 1],
            $first->fleet->id.':fighter:intermediate' => ['shots' => 2, 'hits' => 1, 'lost' => 0],
        ]]];

        // La colonie d’origine ne doit pas servir de repli quand le point de départ réel a été figé.
        foreach ([[$victim, $known], [$victim, $unknown], [$first->playerUniverse, $targetSystem]] as [$member, $system]) {
            $discovery = $this->em->getRepository(PlayerDiscovery::class)->findOneBy(['playerUniverse' => $member, 'solarSystem' => $system]);
            if ($discovery !== null) {
                $this->em->remove($discovery);
            }
        }
        $this->em->flush();
        $discovery = new PlayerDiscovery();
        $discovery->playerUniverse = $victim;
        $discovery->solarSystem = $known;
        $this->em->persist($discovery);
        $this->em->flush();

        $url = '/rapports/combat/'.$id;
        $this->client->loginUser($this->recipient);
        $page = $this->client->request('GET', $url);
        self::assertSelectorTextSame('#combat-opponents strong', 'ArchiveOwner');
        self::assertCount(1, $page->filter('[data-opponent-coordinates]'));
        self::assertSelectorTextSame('[data-opponent-coordinates]', '· '.$known->galaxy->coordinateCode().':'.$known->number().':3');
        self::assertSelectorTextSame('.rr-army .rr-rank[data-rank="intermediate"] [data-rank-loss]', '−2');
        self::assertSelectorTextSame('.rr-army .rr-rank[data-rank="superior"] [data-rank-loss]', '−3');
        self::assertSelectorTextSame('#combat-rounds .rr-rank[data-rank="superior"] [data-rank-loss]', '−1');
        self::assertSelectorTextContains('#combat-opponents small', 'D’autres identités restent inconnues.');
        $this->client->submit($page->selectButton('Partager le rapport')->form());
        $sharedUrl = $this->client->getResponse()->headers->get('Location');
        $this->client->request('GET', $sharedUrl);
        self::assertSelectorNotExists('#combat-opponents');

        $this->client->loginUser($this->player);
        $this->client->request('GET', $url);
        self::assertSelectorTextSame('#combat-opponents small', 'Identité inconnue.');
        self::assertSelectorNotExists('[data-opponent-coordinates]');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $discovery = new PlayerDiscovery();
        $discovery->playerUniverse = $em->find(Player::class, $this->player->id)->currentPlayerUniverse;
        $discovery->solarSystem = $em->find(SolarSystem::class, $targetSystem->id);
        $em->persist($discovery);
        $em->flush();
        $this->client->request('GET', $url);
        self::assertSelectorTextSame('#combat-opponents strong', 'ArchiveRecipient');
        self::assertSelectorTextSame('[data-opponent-coordinates]', '· '.$event->planet->coordinates());
    }

    public function testHistoricalCombatDistinguishesZeroLootFromUnattributedLoot(): void
    {
        $id = (int) explode(':', $this->keys[0])[1];
        $report = $this->em->find(CombatLog::class, $id);
        $planetId = $report->combatEvent->planet->id;
        $report->snapshot['loot'] = ['total' => []];
        $report->combatEvent->planet->acquiredAt = $report->combatEvent->startedAt->modify('-1 day');
        $this->em->flush();
        $this->client->loginUser($this->recipient);
        $this->client->request('GET', '/rapports/combat/'.$id);
        self::assertSelectorTextSame('#combat-loot strong', 'Aucune ressource pillée');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(CombatLog::class, $id)->snapshot['loot']['total'] = ['metal' => 700];
        $em->flush();
        $this->client->request('GET', '/rapports/combat/'.$id);
        self::assertSelectorTextSame('#combat-loot strong', '700 Métal');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(Planet::class, $planetId)->acquiredAt = null;
        $em->flush();
        $this->client->request('GET', '/rapports/combat/'.$id);
        self::assertSelectorTextSame('#combat-loot strong', 'Détail indisponible');
    }

    public function testHuntReportsStayPersonalUntilRemovedFromArchives(): void
    {
        $member = $this->player->currentPlayerUniverse;
        $report = new \App\Entity\VoraclysReport($member, 7, 'engagement', 'assault', 'pursuit', 'A:12',
            new \DateTimeImmutable('2026-12-03T14:00:00Z'), [['round' => 1, 'breath' => false,
                'time' => 1796306400, 'damage' => 123, 'losses' => 2, 'before' => 100, 'after' => 82]]);
        $this->em->persist($report);
        $this->em->persist(new \App\Entity\ReportNotice($member, $report));
        $this->em->flush();
        $url = '/rapports/voraclys/'.$report->id;
        $this->client->request('GET', '/rapports?type=combat&participant=Voraclys');
        self::assertSelectorTextContains('.report-row', 'Assaut contre Voraclys');
        self::assertSelectorExists('.report-risk-label');
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.rr-card', '2 vaisseaux perdus');
        $this->client->submit($page->selectButton('Marquer ce rapport comme lu')->form());
        self::assertResponseRedirects($url);
        foreach ([$this->outsider, $this->foreign] as $stranger) {
            $this->client->loginUser($stranger);
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
            $this->client->request('GET', '/rapports?type=combat&participant=Voraclys');
            self::assertSelectorNotExists('.report-row');
        }
        $this->client->loginUser($this->player);
        $page = $this->client->request('GET', '/rapports?type=combat&participant=Voraclys');
        $this->client->submit($page->filter('button[name="single"]')->form());
        $page = $this->client->request('GET', '/rapports?type=combat&view=archives');
        self::assertSelectorTextContains('.report-row', 'Poursuite engagée');
        $this->client->submit($page->filter('noscript button[name="remove"][value="voraclys:'.$report->id.'"]')->form());
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOrbitalSpyNoticeIsRedPrivateAndFiledWithEspionage(): void
    {
        $member = $this->outsider->currentPlayerUniverse;
        $host = $this->recipient->currentPlayerUniverse;
        $location = $this->home($this->recipient)->coordinates();
        self::getContainer()->get(\App\Service\Report\DiplomaticReportWriter::class)->record($member, $host, 'spy_presence', 'detected', $location);
        $this->em->flush();
        $this->client->loginUser($this->outsider);
        $page = $this->client->request('GET', '/rapports?type=espionage');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.report-row', 'Espionnage en présence de votre flotte');
        self::assertSelectorExists('.report-risk-label');
        self::assertSelectorExists('.report-unread-count.report-risk-badge');
        $url = $page->filter('.report-row')->attr('href');
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.rr-card', $location);
        self::assertSelectorNotExists('.rr-sheet a[href*="simulateur"]');
        $this->client->submit($page->selectButton('Marquer ce rapport comme lu')->form());
        $this->client->request('GET', '/rapports/non-lus');
        self::assertFalse(json_decode($this->client->getResponse()->getContent(), true)['urgent']);
        $this->client->loginUser($this->foreign);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    public function testSharePublishesOnlyTheAuthorizedViewAndCanBeReadWithoutLogin(): void
    {
        $this->foreign->preferences['timezone'] = 'America/Toronto';
        $this->em->flush();
        $id = (int) explode(':', $this->keys[2])[1];
        $private = '/rapports/transport/'.$id;
        $page = $this->client->request('GET', $private);
        $form = $page->selectButton('Partager le rapport')->form();
        $this->client->request('POST', $private, ['_token' => 'incorrect']);
        self::assertResponseStatusCodeSame(403);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $url = $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('~/r/[a-f0-9]{64}$~D', $url);

        $this->client->loginUser($this->foreign);
        $this->client->request('POST', $private, $form->getPhpValues());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('time[data-report-instant]', '12/11/2026 à 08:00');
        $this->client->restart();
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('time[data-report-instant]', '12/11/2026 à 14:00');
        self::assertSelectorTextContains('main', 'ArchiveRecipient');
        self::assertSelectorNotExists('form');
        self::assertSelectorNotExists('a[href^="/profil"]');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        $this->client->request('GET', '/r/'.str_repeat('0', 64));
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheSharedSnapshotPreservesEachReportType(): void
    {
        $diplomacy = new \App\Entity\DiplomaticReport($this->player->currentPlayerUniverse, $this->recipient->currentPlayerUniverse,
            'orbit', 'requested', 'Alpha:1:1', null, new \DateTimeImmutable('2026-11-12T14:00:00Z'));
        $this->em->persist($diplomacy);
        $this->em->flush();
        $paths = [
            '/rapports/combat/'.explode(':', $this->keys[0])[1],
            '/rapports/espionnage/'.explode(':', $this->keys[1])[1],
            '/rapports/diplomatie/'.$diplomacy->id,
        ];
        foreach ($paths as $path) {
            $this->client->loginUser($this->player);
            $private = $this->client->request('GET', $path);
            $title = $private->filter('main h1')->text();
            $this->client->submit($private->selectButton('Partager le rapport')->form());
            self::assertResponseStatusCodeSame(303);
            $address = $this->client->getResponse()->headers->get('Location');
            $this->client->restart();
            $this->client->request('GET', $address);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('main h1', $title);
            self::assertSelectorNotExists('form');
            self::assertSelectorNotExists('main a[href^="/"]');
        }
    }

    private function player(string $name,string $slug='omega-1'): Player
    {
        $data=new RegistrationData();$data->email=strtolower($name).'@example.test';$data->username=$name;$data->plainPassword='A-test-password-2026';
        $player=self::getContainer()->get(RegistrationService::class)->register($data);
        $universe=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>$slug]);
        self::getContainer()->get(UniverseService::class)->select($player,$universe->id);return $player;
    }
    private function home(Player $player): Planet { return $this->em->getRepository(Planet::class)->findOneBy(['owner'=>$player->currentPlayerUniverse]); }
    private function transport(Player $sender,Player $recipient,string $date): TransportReport
    {
        $fleet=new Fleet();$fleet->playerUniverse=$sender->currentPlayerUniverse;$fleet->homePlanet=$this->home($sender);$this->em->persist($fleet);
        $report=new TransportReport();$report->fleet=$fleet;$report->sender=$sender->currentPlayerUniverse;$report->recipient=$recipient->currentPlayerUniverse;
        $report->createdAt=new \DateTimeImmutable($date);$report->snapshot=['sender'=>$sender->username,'recipient'=>$recipient->username,'origin'=>'Alpha:1:2','destination'=>'Alpha:1:1','sent'=>[]];$this->em->persist($report);return $report;
    }

    public function testUnreadCombatKeepsBirthScopeAndCurrentVisibilityIndependentOfArchives(): void
    {
        $id = (int) substr($this->keys[0], strlen('combat:'));
        $log = $this->em->find(CombatLog::class, $id);
        $participant = $this->em->getRepository(CombatParticipant::class)->findOneBy(['combatEvent' => $log->combatEvent]);
        $oldOwner = $this->recipient->currentPlayerUniverse;
        $newOwner = $this->outsider->currentPlayerUniverse;
        $foreign = $this->foreign->currentPlayerUniverse;
        $attacker = $this->player->currentPlayerUniverse;
        $notices = self::getContainer()->get(\App\Repository\ReportNoticeRepository::class);
        $archives = self::getContainer()->get(ReportArchiveService::class);
        $reader = self::getContainer()->get(\App\Service\Combat\CombatReportReader::class);
        self::assertSame(0, $notices->count($oldOwner), 'Pas de rétroremplissage de l’historique.');
        self::getContainer()->get(\App\Service\Report\ReportNoticeWriter::class)->combatCreated($log, [$participant, $participant]);
        $this->em->flush();
        self::assertSame(1, $notices->count($oldOwner));
        self::assertSame(1, $notices->count($attacker));
        self::assertSame(0, $notices->count($foreign));

        $key = 'combat:'.$id;
        $archives->change($attacker, [$key], true);
        self::assertSame(0, $notices->count($attacker));
        self::assertSame([$key => true], $notices->unreadKeys($attacker, [$key]));
        $archives->change($attacker, [$key], false);
        self::assertSame(1, $notices->count($attacker));
        $archives->change($attacker, [$key], true);
        self::assertTrue($notices->consult($attacker, 'combat', $id, new \DateTimeImmutable()));
        $archives->change($attacker, [$key], false);
        self::assertSame(0, $notices->count($attacker));
        self::assertSame([], $notices->unreadKeys($attacker, [$key]));
        $log->combatEvent->planet->owner = $newOwner;
        $this->em->flush();
        self::assertNotNull($reader->findVisible($newOwner, $id));
        self::assertNull($reader->findVisible($oldOwner, $id));
        self::assertSame(0, $notices->count($oldOwner));
        self::assertSame(0, $notices->count($newOwner));
        self::assertFalse($notices->consult($oldOwner, 'combat', $id, new \DateTimeImmutable()));
        self::assertFalse($notices->consult($foreign, 'combat', $id, new \DateTimeImmutable()));
    }

    public function testNewOwnerCannotReadTheReportOfADestroyedNpcWorld(): void
    {
        $id = (int) substr($this->keys[0], strlen('combat:'));
        $log = $this->em->find(CombatLog::class, $id);
        $attacker = $this->player->currentPlayerUniverse;
        $newOwner = $this->outsider->currentPlayerUniverse;
        $log->combatEvent->planet->owner = $newOwner;
        $this->em->persist(new \App\Entity\ReportNotice($newOwner, $log));
        $this->em->persist(new \App\Entity\ReportNotice($attacker, $log));
        $reader = self::getContainer()->get(\App\Service\Combat\CombatReportReader::class);
        $archives = self::getContainer()->get(ReportArchiveService::class);
        $summaries = self::getContainer()->get(\App\Repository\ReportSummaryRepository::class);
        $notices = self::getContainer()->get(\App\Repository\ReportNoticeRepository::class);

        foreach ([['status' => 'destroyed'], ['status' => 'occupying', 'order' => 'destroy']] as $capture) {
            $log->snapshot['capture'] = $capture;
            $this->em->flush();
            self::assertNull($reader->findVisible($newOwner, $id));
            self::assertSame([], $reader->list($newOwner));
            self::assertSame([], $archives->page($newOwner, 'combat', false, 1)['entries']);
            self::assertSame([], $summaries->combats($newOwner, [$id]));
            self::assertSame(0, $notices->count($newOwner));
            self::assertFalse($notices->consult($newOwner, 'combat', $id, new \DateTimeImmutable()));

            self::assertSame($log, $reader->findVisible($attacker, $id));
            self::assertCount(1, $archives->page($attacker, 'combat', false, 1)['entries']);
            self::assertArrayHasKey($id, $summaries->combats($attacker, [$id]));
            self::assertSame(1, $notices->count($attacker));
        }
    }

    public function testUnreadTransportIgnoresInconsistentLegacyParticipantsAcrossUniverses(): void
    {
        $report = $this->transport($this->player, $this->foreign, '2026-11-12T14:00:00Z');
        $member = $this->player->currentPlayerUniverse;
        $this->em->persist(new \App\Entity\ReportNotice($member, $report));
        $this->em->flush();
        $notices = self::getContainer()->get(\App\Repository\ReportNoticeRepository::class);
        $summary = self::getContainer()->get(\App\Repository\ReportSummaryRepository::class);
        self::assertSame([], $summary->transports($member, [$report->id]));
        self::assertSame(0, $notices->count($member));
        self::assertSame([], $notices->unreadKeys($member, ['economy:'.$report->id]));
        self::assertFalse($notices->consult($member, 'transport', $report->id, new \DateTimeImmutable()));
    }

    public function testAdvancedFiltersRunBeforePaginationAndKeepTheReturnContext(): void
    {
        $service=self::getContainer()->get(ReportArchiveService::class);$member=$this->player->currentPlayerUniverse;
        $criteria=new \App\Service\Search\SearchCriteria(['participant'=>'ArchiveOwner','from'=>'2026-11-12','until'=>'2026-11-12']);
        self::assertCount(3,$service->page($member,'all',false,1,$criteria)['entries']);
        self::assertSame([],$service->page($member,'all',false,1,new \App\Service\Search\SearchCriteria(['participant'=>'ArchiveForeign']))['entries']);
        $planet=$this->home($this->recipient);
        // Le filtre accepte les noms partiels. Un nom distinct évite de retrouver aussi le port du transport.
        $planet->name = 'Cible du test des archives';
        $this->em->flush();
        $target=new \App\Service\Search\SearchCriteria(['planet'=>$planet->name]);
        self::assertCount(2,$service->page($member,'all',false,1,$target)['entries']);
        $crawler=$this->client->request('GET','/rapports',['type'=>'combat','participant'=>'ArchiveOwner','from'=>'2026-11-12','until'=>'2026-11-12']);self::assertResponseIsSuccessful();
        $url=$crawler->filter('a.report-row')->first()->attr('href');self::assertStringContainsString('participant=ArchiveOwner',$url);
        $this->client->request('GET',$url);self::assertResponseIsSuccessful();self::assertSelectorExists('a.report-back[href*="participant=ArchiveOwner"]');
    }

    public function testCombatListReadsSummariesWithoutHydratingRoundsAndKeepsDetailedProof(): void
    {
        $id = (int) substr($this->keys[0], strlen('combat:'));
        $log = $this->em->find(CombatLog::class, $id);
        $log->rounds = [['proof'=>str_repeat('synthetic-round-', 1000)]];
        $log->snapshot = ['participants'=>[['name'=>'Alpha'], ['name'=>'Beta']]];
        $spy = $this->em->getRepository(EspionageReport::class)->findAll()[0];
        $spy->snapshot = ['proof'=>str_repeat('synthetic-intelligence-', 1000)];
        $transport = $this->em->getRepository(TransportReport::class)->findAll()[0];
        $transport->snapshot['proof'] = str_repeat('synthetic-cargo-', 1000);
        $this->em->flush();
        $memberId = $this->player->currentPlayerUniverse->id;
        $this->em->clear();
        $member = $this->em->find(\App\Entity\PlayerUniverse::class, $memberId);
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $entries = self::getContainer()->get(ReportArchiveService::class)->page($member, 'combat', false, 1)['entries'];
        self::assertSame(2, $entries[0]['report']['participantCount']);
        self::assertSame('attacker_wins', $entries[0]['report']['outcome']);
        self::assertSame([], $this->em->getUnitOfWork()->getIdentityMap()[CombatLog::class] ?? []);
        foreach ($holder->getData()['default'] ?? [] as $query) self::assertStringNotContainsString('.rounds', $query['sql']);
        $proof = self::getContainer()->get(\App\Service\Combat\CombatReportReader::class)->findVisible($member, $id);
        self::assertSame(str_repeat('synthetic-round-', 1000), $proof->rounds[0]['proof']);
        self::assertSame([], self::getContainer()->get(\App\Repository\ReportSummaryRepository::class)->combats($this->outsider->currentPlayerUniverse, [$id]));
        self::assertSame([], self::getContainer()->get(\App\Repository\ReportSummaryRepository::class)->combats($this->foreign->currentPlayerUniverse, [$id]));
        $entries = self::getContainer()->get(ReportArchiveService::class)->page($member, 'all', false, 1)['entries'];
        self::assertCount(3, $entries);
        self::assertSame([], $this->em->getUnitOfWork()->getIdentityMap()[EspionageReport::class] ?? []);
        self::assertSame([], $this->em->getUnitOfWork()->getIdentityMap()[TransportReport::class] ?? []);
        self::assertSame('ArchiveOwner', $entries[0]['report']['snapshot']['sender']);
        self::assertArrayNotHasKey('proof', $entries[0]['report']['snapshot']);
        self::assertArrayNotHasKey('snapshot', $entries[1]['report']);
        self::assertSame(str_repeat('synthetic-intelligence-', 1000), $this->em->getRepository(EspionageReport::class)->findAll()[0]->snapshot['proof']);
        self::assertSame(str_repeat('synthetic-cargo-', 1000), $this->em->getRepository(TransportReport::class)->findAll()[0]->snapshot['proof']);
    }

    public function testGlobalOrderPersonalArchiveRestoreAndProofPreservation(): void
    {
        $service=self::getContainer()->get(ReportArchiveService::class);$member=$this->player->currentPlayerUniverse;
        self::assertSame(array_reverse($this->keys),array_column($service->page($member,'all',false,1)['entries'],'key'));
        $service->change($member,$this->keys,true);
        self::assertSame([],$service->page($member,'all',false,1)['entries']);
        self::assertCount(3,$service->page($member,'all',true,1)['entries']);
        self::assertCount(2,$service->page($this->recipient->currentPlayerUniverse,'all',false,1)['entries']);
        self::assertSame([],$service->page($this->recipient->currentPlayerUniverse,'all',true,1)['entries']);
        $date=$this->em->getRepository(ReportArchive::class)->findOneBy(['playerUniverse'=>$member,'kind'=>'combat'])->archivedAt;
        $service->change($member,$this->keys,true);
        self::assertEquals($date,$this->em->getRepository(ReportArchive::class)->findOneBy(['playerUniverse'=>$member,'kind'=>'combat'])->archivedAt);
        $service->change($member,[$this->keys[0]],false);$service->change($member,[$this->keys[0]],false);
        self::assertSame([$this->keys[0]],array_column($service->page($member,'combat',false,1)['entries'],'key'));
        self::assertSame(1,$this->em->getRepository(CombatLog::class)->count([]));
        self::assertSame(1,$this->em->getRepository(EspionageReport::class)->count([]));
        self::assertSame(1,$this->em->getRepository(TransportReport::class)->count([]));
        self::assertSame(['participants'=>[]],$this->em->getRepository(CombatLog::class)->findAll()[0]->snapshot);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('forbiddenSelections')]
    public function testUnauthorizedOrInvalidBatchIsAtomic(string $scenario): void
    {
        $member=$this->player->currentPlayerUniverse;
        $foreign=$this->transport($this->foreign,$this->foreign,'2026-11-12T14:00:00Z');
        $outsider=$this->transport($this->outsider,$this->outsider,'2026-11-12T14:00:00Z');$this->em->flush();
        $keys=match($scenario) {
            'foreign'=>[$this->keys[0],'economy:'.$foreign->id],
            'outsider'=>[$this->keys[0],'economy:'.$outsider->id],
            'malformed'=>[$this->keys[0],'wrong:1'],
            'empty'=>[],
            'too_many'=>array_map(fn($i)=>'economy:'.$i,range(1,51)),
        };
        $connection=$this->em->getConnection();$this->expectException(\DomainException::class);
        try { self::getContainer()->get(ReportArchiveService::class)->change($member,$keys,true); }
        finally { self::assertSame(0,(int)$connection->fetchOne('SELECT COUNT(*) FROM report_archive')); }
    }
    public static function forbiddenSelections(): array { return array_map(fn($v)=>[$v],['foreign','outsider','malformed','empty','too_many']); }

    public function testPaginationRunsAfterGlobalSortAndArchiveFilter(): void
    {
        for($i=0;$i<52;$i++) $this->transport($this->player,$this->recipient,'2026-11-13T10:00:00Z');
        $this->em->flush();$service=self::getContainer()->get(ReportArchiveService::class);$member=$this->player->currentPlayerUniverse;
        $first=$service->page($member,'all',false,1);$second=$service->page($member,'all',false,2);
        self::assertSame(55,$first['report_count']);self::assertCount(50,$first['entries']);self::assertCount(5,$second['entries']);self::assertSame(2,$first['pages']);
        self::assertSame('combat',end($second['entries'])['kind']);
        $service->change($member,array_column($first['entries'],'key'),true);
        $remaining=$service->page($member,'all',false,2);
        self::assertSame(1,$remaining['page']);self::assertSame(5,$remaining['report_count']);self::assertCount(5,$remaining['entries']);
        self::assertSame(50,$service->page($member,'economy',true,1)['report_count']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['-1 day', 'Propriétaire : ArchiveRecipient'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['+1 day', 'Propriétaire non consigné'])]
    public function testLegacySpyReportUsesOnlyConfirmedOwnership(string $acquisition, string $label): void
    {
        $report = $this->em->find(EspionageReport::class, (int) explode(':', $this->keys[1])[1]);
        $report->target->acquiredAt = $report->createdAt->modify($acquisition);
        $this->em->flush();
        $list = $this->client->request('GET', '/rapports?type=espionage');
        self::assertSelectorTextContains('.report-copy', $label);
        $this->client->click($list->filter('a.report-row')->link());
        self::assertSelectorTextContains('.report-heading', $label);
    }

    public function testSpyReportKeepsObservedOwnerAfterTransferAndLinksToItsSystem(): void
    {
        $id = (int) explode(':', $this->keys[1])[1];
        $report = $this->em->find(EspionageReport::class, $id);
        $report->targetOwnerName = $this->recipient->username;
        $report->target->acquireBy($this->outsider->currentPlayerUniverse, $report->createdAt->modify('+1 day'));
        $this->em->flush();
        $system = $report->target->solarSystem;
        $list = $this->client->request('GET', '/rapports?type=espionage');
        self::assertSelectorTextContains('.report-copy', 'Propriétaire : ArchiveRecipient');
        $this->client->click($list->filter('a.report-row')->link());
        self::assertSelectorTextContains('.report-heading', 'Propriétaire : ArchiveRecipient');
        self::assertSelectorExists('.report-heading a[href="/carte-v2?galaxy='.$system->galaxy->id.'&system='.$system->id.'"]');
    }

    public function testDetectedProbeAppearsInVictimsReportsAndSelectionIsPrivate(): void
    {
        $id = (int) explode(':', $this->keys[1])[1];
        $report = $this->em->find(EspionageReport::class, $id);
        $report->result = 'detected';
        $report->detectedBy = $this->recipient->currentPlayerUniverse;
        self::getContainer()->get(\App\Service\Report\ReportNoticeWriter::class)->espionageCreated($report);
        $this->em->flush();
        $this->client->loginUser($this->recipient);
        $page = $this->client->request('GET', '/rapports?type=espionage');
        self::assertSelectorTextContains('.report-row', 'Sonde adverse aperçue');
        self::assertSelectorTextContains('.report-copy', 'Expéditeur non identifié');
        $form = $page->selectButton('Marquer la sélection comme lue')->form();
        $this->client->submit($form, ['selected' => [$this->keys[1]]]);
        self::assertResponseRedirects();
        $notices = self::getContainer()->get(\App\Repository\ReportNoticeRepository::class);
        self::assertSame(0, $notices->count($this->recipient->currentPlayerUniverse));
        self::assertSame(1, $notices->count($this->player->currentPlayerUniverse));
        $this->client->request('GET', '/rapports/espionnage/'.$id);
        self::assertSelectorTextContains('.report-summary', 'Sonde adverse aperçue');
        self::assertSelectorTextContains('.report-heading', 'Expéditeur non identifié');
        self::assertSelectorNotExists('a[href^="/simulateur?report="]');
        $this->client->loginUser($this->outsider);
        $this->client->request('GET', '/rapports/espionnage/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testHttpArchiveRestoreCsrfAndArchivedReportAccess(): void
    {
        $crawler=$this->client->request('GET','/rapports');self::assertResponseIsSuccessful();
        self::assertSame(array_reverse($this->keys),$crawler->filter('input[name="selected[]"]')->each(fn($node)=>$node->attr('value')));
        $token=$crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST','/rapports/archives',['_token'=>$token,'operation'=>'archive','selected'=>[$this->keys[0]]]);self::assertResponseRedirects();
        $crawler=$this->client->request('GET','/rapports?view=archives&type=combat');self::assertResponseIsSuccessful();
        self::assertCount(1,$crawler->filter('.report-row'));
        $this->client->request('GET',$crawler->filter('.report-row')->attr('href'));self::assertResponseIsSuccessful();
        $crawler=$this->client->request('GET','/rapports?view=archives&type=combat');
        $this->client->submit($crawler->selectButton('Restaurer')->form());self::assertResponseRedirects('/rapports?type=combat&view=archives&page=1');
        $this->client->request('POST','/rapports/archives',['_token'=>'forged','operation'=>'archive','selected'=>$this->keys]);self::assertResponseStatusCodeSame(403);
        $this->client->request('GET','/rapports?type=economy');self::assertResponseIsSuccessful();
    }

    public function testRemovalHidesSingleOrSelectedArchivedReportsAndPreservesProofs(): void
    {
        [$combat, $spy, $transport] = array_map(static fn (string $key): int => (int) explode(':', $key)[1], $this->keys);
        $member = $this->player->currentPlayerUniverse;
        $recipient = $this->recipient->currentPlayerUniverse;
        $diplomatic = new \App\Entity\DiplomaticReport($member, $recipient, 'orbit', 'requested', 'Alpha:1:1', null, new \DateTimeImmutable('2026-11-12T14:00:00Z'));
        $this->em->persist($diplomatic);
        $this->em->persist(new \App\Entity\ReportNotice($member, $this->em->find(CombatLog::class, $combat)));
        $transportReport = $this->em->find(TransportReport::class, $transport);
        $fleetId = $transportReport->fleet->id;
        $this->em->persist(new \App\Entity\ReportNotice($member, $transportReport));
        $this->em->persist(new \App\Entity\ReportNotice($recipient, $transportReport));
        $this->em->flush();
        $diplomaticId = $diplomatic->id;
        $memberId = $member->id;
        $recipientId = $recipient->id;
        $keys = [...$this->keys, 'diplomatic:'.$diplomaticId];

        $crawler = $this->client->request('GET', '/rapports');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        self::assertCount(5, $crawler->filter('button[name="remove"][disabled]'));
        self::assertCount(5, $crawler->filter('noscript button[name="remove"]:not([disabled])'));
        $this->client->request('POST', '/rapports/archives', ['_token' => $token, 'operation' => 'archive', 'selected' => $keys]);
        self::assertResponseRedirects();

        $this->client->request('GET', '/simulateur?report='.$spy);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#simulation-intel option[value="'.$spy.'"]');

        $crawler = $this->client->request('GET', '/rapports?view=archives');
        self::assertCount(4, $crawler->filter('.report-row'));
        self::assertCount(5, $crawler->filter('button[name="remove"][disabled]'));
        self::assertCount(5, $crawler->filter('noscript button[name="remove"]:not([disabled])'));
        $this->client->submit($crawler->filter('noscript button[name="remove"][value="'.$this->keys[1].'"]')->form());
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/rapports?view=archives');
        self::assertCount(3, $crawler->filter('.report-row'));
        self::assertCount(0, $crawler->filter('a.report-row[href*="/rapports/espionnage/"]'));
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/rapports/archives', [
            '_token' => $token, 'view' => 'archives', 'remove' => 'selection',
            'selected' => [$this->keys[0], $this->keys[2], 'diplomatic:'.$diplomaticId],
        ]);
        self::assertResponseRedirects();

        foreach (['/rapports', '/rapports?view=archives', '/rapports?view=archives&participant=ArchiveOwner'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('.report-row'));
        }
        foreach (["/rapports/combat/$combat", "/rapports/espionnage/$spy", "/rapports/transport/$transport", "/rapports/diplomatie/$diplomaticId"] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('GET', '/simulateur?report='.$spy);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Rapport inaccessible dans cet univers.');
        self::assertSelectorNotExists('#simulation-intel option[value="'.$spy.'"]');

        // Les identifiants et marqueurs de consultation restent présents en base.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        self::assertSame(4, (int) $connection->fetchOne('SELECT COUNT(*) FROM report_archive WHERE player_universe_id = ? AND archived_at IS NOT NULL AND removed_at IS NOT NULL', [$memberId]));
        foreach (['combat_log', 'espionage_report', 'transport_report', 'diplomatic_report'] as $table) {
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$table));
        }
        $notices = self::getContainer()->get(\App\Repository\ReportNoticeRepository::class);
        $currentMember = $em->find(\App\Entity\PlayerUniverse::class, $memberId);
        $currentRecipient = $em->find(\App\Entity\PlayerUniverse::class, $recipientId);
        self::assertSame([], $notices->unreadKeys($currentMember, $keys));
        self::assertSame(0, $notices->count($currentMember));
        self::assertFalse($notices->consult($currentMember, 'transport', $transport, new \DateTimeImmutable()));
        self::assertSame(1, $notices->count($currentRecipient));

        $this->client->loginUser($this->recipient);
        $this->client->request('GET', "/rapports/transport/$transport");
        self::assertResponseIsSuccessful();
        $this->client->request('GET', "/rapports/combat/$combat");
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/rapports?type=economy');
        $recipientToken = $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/rapports/archives', ['_token' => $recipientToken, 'operation' => 'archive', 'single' => $this->keys[2]]);
        self::assertResponseRedirects();
        $this->client->request('POST', '/rapports/archives', ['_token' => $recipientToken, 'remove' => $this->keys[2]]);
        self::assertResponseRedirects();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repository = self::getContainer()->get(\App\Repository\GameRepository::class);
        $currentRecipient = $em->find(\App\Entity\PlayerUniverse::class, $recipientId);
        // Sans perdre l’identité du destinataire qui autorise composition et fret,
        // la ligne ne propose plus de lien vers le rapport retiré.
        self::assertSame([$fleetId => ['id' => $transport, 'removed' => true]], $repository->incomingTransportReportStates($currentRecipient, [$fleetId]));
    }

    public function testRemovalFromActiveListValidatesTheWholeSelectionAndKeepsOtherRecipientsAccess(): void
    {
        $foreign = $this->transport($this->foreign, $this->foreign, '2026-11-12T15:00:00Z');
        $this->em->flush();
        $page = $this->client->request('GET', '/rapports');
        $form = $page->filter('noscript button[name="remove"][value="selection"]')->form();
        $data = $form->getPhpValues();
        $this->client->request($form->getMethod(), $form->getUri(), array_replace($data, ['selected' => [$this->keys[2], 'economy:'.$foreign->id]]));
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Aucun changement appliqué.');
        $this->client->request($form->getMethod(), $form->getUri(), array_replace($data, ['selected' => [$this->keys[1], $this->keys[2]]]));
        self::assertResponseRedirects();
        $page = $this->client->followRedirect();
        self::assertCount(1, $page->filter('.report-row'));
        $this->client->request('GET', '/rapports?view=archives');
        self::assertSelectorNotExists('.report-row');
        $transport = explode(':', $this->keys[2])[1];
        $this->client->request('GET', '/rapports/transport/'.$transport);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($this->recipient);
        $this->client->request('GET', '/rapports/transport/'.$transport);
        self::assertResponseIsSuccessful();
    }

    public function testRemovalSelectionRejectsActiveForeignAndAlreadyRemovedReports(): void
    {
        $foreign = $this->transport($this->foreign, $this->foreign, '2026-11-12T15:00:00Z');
        $this->em->flush();
        $foreignId = $foreign->id;
        $crawler = $this->client->request('GET', '/rapports');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/rapports/archives', ['_token' => $token, 'operation' => 'archive', 'selected' => [$this->keys[0]]]);
        self::assertResponseRedirects();

        // Le formulaire actif ouvert avant l’archivage ne peut plus supprimer ce lot.
        $this->client->request('POST', '/rapports/archives', [
            '_token' => $token, 'view' => '', 'remove' => 'selection', 'selected' => [$this->keys[1], $this->keys[0]],
        ]);
        self::assertResponseRedirects();
        $active = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Aucun changement appliqué.');
        self::assertCount(2, $active->filter('.report-row'));

        foreach ([$this->keys[1], 'economy:'.$foreignId] as $unavailable) {
            $this->client->request('POST', '/rapports/archives', [
                '_token' => $token, 'view' => 'archives', 'remove' => 'selection', 'selected' => [$this->keys[0], $unavailable],
            ]);
            self::assertResponseRedirects();
            $crawler = $this->client->followRedirect();
            self::assertCount(1, $crawler->filter('.report-row'));
            self::assertSelectorTextContains('body', 'Aucun changement appliqué.');
        }
        $this->client->request('POST', '/rapports/archives', ['_token' => 'forged', 'remove' => $this->keys[0]]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/rapports/archives', ['_token' => $token, 'remove' => $this->keys[0]]);
        self::assertResponseRedirects();
        $this->client->request('POST', '/rapports/archives', ['_token' => $token, 'operation' => 'restore', 'single' => $this->keys[0]]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Aucun changement appliqué.');
        $this->client->request('GET', '/rapports?type=combat');
        self::assertSelectorNotExists('.report-row');
    }

    public function testRemoveAllArchivesRequiresConfirmationAndOnlyHidesTheCurrentMembershipArchives(): void
    {
        $member = $this->player->currentPlayerUniverse;
        $recipient = $this->recipient->currentPlayerUniverse;
        $foreign = $this->foreign->currentPlayerUniverse;
        $memberId = $member->id;
        $recipientId = $recipient->id;
        $foreignId = $foreign->id;
        $archived = [$this->keys[0], $this->keys[2]];
        $transport = explode(':', $this->keys[2])[1];
        $extra = [];
        for ($i = 0; $i < 52; ++$i) {
            $extra[] = $this->transport($this->player, $this->recipient, '2026-11-13T10:00:00Z');
        }
        $foreignReport = $this->transport($this->foreign, $this->foreign, '2026-11-14T10:00:00Z');
        $this->em->flush();
        $archives = self::getContainer()->get(ReportArchiveService::class);
        foreach (array_chunk([...$archived, ...array_map(static fn (TransportReport $report): string => 'economy:'.$report->id, $extra)], 50) as $selection) {
            $archives->change($member, $selection, true);
        }
        $archives->change($recipient, [$this->keys[2]], true);
        $archives->change($foreign, ['economy:'.$foreignReport->id], true);

        foreach (['/rapports', '/rapports?view=archives&type=economy', '/rapports?view=archives&participant=ArchiveOwner'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('form[aria-label="Vider mes archives personnelles"]');
        }

        $page = $this->client->request('GET', '/rapports?view=archives&page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(4, $page->filter('.report-row'));
        $form = $page->selectButton('Confirmer la suppression')->form();
        $values = $form->getPhpValues();
        $invalidRequests = [
            [array_replace($values, ['_token' => 'forged']), 403],
            [array_replace($values, ['confirm' => '']), 302],
            [array_replace($values, ['view' => '']), 302],
            [array_replace($values, ['type' => 'economy']), 302],
            [array_replace($values, ['participant' => 'ArchiveOwner']), 302],
        ];
        foreach ($invalidRequests as [$data, $status]) {
            $this->client->request('POST', '/rapports/archives', $data);
            self::assertResponseStatusCodeSame($status);
        }
        $page = $this->client->request('GET', '/rapports?view=archives&page=2');
        self::assertCount(4, $page->filter('.report-row'));

        $this->client->submit($page->selectButton('Confirmer la suppression')->form());
        self::assertResponseRedirects('/rapports?type=all&view=archives&page=1');
        $this->client->followRedirect();
        self::assertSelectorNotExists('.report-row');
        self::assertSelectorNotExists('form[aria-label="Vider mes archives personnelles"]');
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(54, (int) $connection->fetchOne('SELECT COUNT(*) FROM report_archive WHERE player_universe_id = ? AND removed_at IS NOT NULL', [$memberId]));
        self::assertSame(54, (int) $connection->fetchOne('SELECT COUNT(*) FROM transport_report'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM report_archive WHERE player_universe_id IN (?, ?) AND removed_at IS NOT NULL', [$recipientId, $foreignId]));

        $this->client->request('POST', '/rapports/archives', $values);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Aucun rapport à supprimer');
        $this->client->request('GET', '/rapports');
        self::assertSelectorTextContains('.report-row', 'Espionnage');
        $this->client->request('GET', '/rapports/transport/'.$transport);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($this->recipient);
        $this->client->request('GET', '/rapports/transport/'.$transport);
        self::assertResponseIsSuccessful();
    }

}
