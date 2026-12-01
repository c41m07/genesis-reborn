<?php
namespace App\Tests\Controller;

use App\Entity\{Fleet,FleetShip,Planet,PlanetResource,Universe};
use App\Service\Colony\EmpireDetails;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter,UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EmpireDetailsTest extends WebTestCase
{
    public function testDetailsArePrivateAndDoNotMaterializeStocks(): void
    {
        $client=static::createClient([],['HTTP_HOST'=>'genesis-reborn.localhost']);$client->disableReboot();
        $em=static::getContainer()->get(EntityManagerInterface::class);
        $params=$em->getConnection()->getParams();
        if(($params['host']??'')!=='database-test' || ($params['dbname']??'')!=='genesis_v2_test') throw new \RuntimeException('Base de test non isolée.');
        $schema=new SchemaTool($em);$metadata=$em->getMetadataFactory()->getAllMetadata();$schema->dropSchema($metadata);$schema->createSchema($metadata);
        static::getContainer()->get(UniverseImporter::class)->import();
        $members=[];
        foreach(['DetailsOwner','DetailsOther'] as $name) {
            $data=new RegistrationData();$data->email=strtolower($name).'@example.test';$data->username=$name;$data->plainPassword='A-test-password-2026';
            $player=static::getContainer()->get(RegistrationService::class)->register($data);
            $universe=$em->getRepository(Universe::class)->findOneBy(['slug'=>'omega-1']);
            static::getContainer()->get(UniverseService::class)->select($player,$universe->id);
            $members[]=$player->currentPlayerUniverse;
        }
        [$owner,$other]=$members;
        $home=$em->getRepository(Planet::class)->findOneBy(['owner'=>$owner]);
        $away=$em->getRepository(Planet::class)->findOneBy(['owner'=>$other]);
        $own=new Fleet();$own->playerUniverse=$owner;$own->homePlanet=$home;$own->status='traveling';$own->destination=$away;$own->mission='transport';$own->cargo=['metal'=>321,'hydrogen'=>77,'nano'=>0];
        $foreign=new Fleet();$foreign->playerUniverse=$other;$foreign->homePlanet=$away;$foreign->status='traveling';$foreign->cargo=['nano'=>9999];
        $em->persist($own);$em->persist($foreign);
        foreach([[$own,'fighter','basic',4],[$own,'fighter','intermediate',2],[$own,'transport','basic',0],[$foreign,'bomber','basic',9]] as [$fleet,$slug,$tier,$quantity]) {
            $ship=new FleetShip();$ship->fleet=$fleet;$ship->slug=$slug;$ship->tier=$tier;$ship->quantity=$quantity;$em->persist($ship);
        }
        $em->flush();
        $before=$em->getConnection()->fetchAllAssociative('SELECT id, current_stock, last_updated_at FROM planet_resource WHERE planet_id = ? ORDER BY id',[$home->id]);
        $details=static::getContainer()->get(EmpireDetails::class);
        $planets=$details->planets($owner);
        self::assertSame([$home->id],array_keys($planets));
        self::assertArrayHasKey('metal',$planets[$home->id]['resources']);
        $fleets=$details->fleets($owner,[$own,$foreign]);
        self::assertSame([$own->id],array_keys($fleets));
        self::assertCount(2,$fleets[$own->id]['ships']);
        self::assertSame([4,2],array_column($fleets[$own->id]['ships'],'quantity'));
        self::assertSame(['Basique','Intermédiaire'],array_column($fleets[$own->id]['ships'],'tier'));
        self::assertSame(321.0,$fleets[$own->id]['resources']['metal']['stock']);
        self::assertSame(77.0,$fleets[$own->id]['resources']['hydrogen']['stock']);
        self::assertArrayNotHasKey('nano',$fleets[$own->id]['resources']);
        $em->flush();
        self::assertSame($before,$em->getConnection()->fetchAllAssociative('SELECT id, current_stock, last_updated_at FROM planet_resource WHERE planet_id = ? ORDER BY id',[$home->id]));
        $client->loginUser($owner->player);
        $crawler=$client->request('GET','/planetes');
        self::assertResponseIsSuccessful();
        $buildingPoints = static::getContainer()->get(\App\Service\Player\LeaderboardService::class)->scoreFor($owner)['building_points'];
        self::assertSelectorTextSame('#planet-'.$home->id.' .registre-points strong', number_format($buildingPoints, 0, ',', ' '));
        self::assertSelectorNotExists('#planet-'.$away->id);
        self::assertSelectorExists('.empire-details[popover="auto"][role="region"]');
        self::assertSelectorExists('button.empire-name[popovertarget]');
        self::assertSelectorNotExists('.empire-details:not(.resource-economy) summary');
        self::assertSelectorCount(1,'.resource-economy summary');
        self::assertSelectorTextSame('#resource-economy-electricity summary','Détail des consommations');
        self::assertSelectorTextSame('#resource-economy-electricity caption','Consommation par production — tous rangs cumulés');
        $trigger=$crawler->filter('button.empire-name[popovertarget]')->first();
        $panel=$crawler->filter('#'.$trigger->attr('popovertarget'));
        self::assertCount(1,$panel);
        self::assertSame('Vaisseaux et ressources de '.$home->name,$panel->attr('aria-label'));
        self::assertStringContainsString($home->name,$trigger->text());
        self::assertSelectorTextNotContains('.empire-details','9999');
        $client->click($crawler->selectLink('Flotte de l’empire')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '.fleet-composition-table th[scope=row]');
        self::assertSelectorTextContains('.fleet-composition-table', 'Chasseur de patrouille');
        self::assertSelectorTextNotContains('.fleet-composition-table', 'Bombardier');
        self::assertSelectorNotExists('.fleet-composition-table input');
        $client->request('GET', '/planetes/flotte?colony='.$away->id);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET','/planetes/'.$away->id);
        self::assertResponseStatusCodeSame(404);
        $ownerId = $owner->id;
        $db = $em->getConnection();
        $readsForTable = function (int $count) use ($client, $db): int {
            $before = (int) $db->fetchNumeric("SHOW SESSION STATUS LIKE 'Com_select'")[1];
            $client->request('GET', '/planetes?view=table');
            $reads = (int) $db->fetchNumeric("SHOW SESSION STATUS LIKE 'Com_select'")[1] - $before;
            self::assertResponseIsSuccessful();
            self::assertSelectorCount($count, '.colony-comparison tbody tr');
            return $reads;
        };
        $single = $readsForTable(1);
        $repo = static::getContainer()->get(\App\Repository\GameRepository::class);
        $owner = $em->find(\App\Entity\PlayerUniverse::class, $ownerId);
        $worlds = array_slice($repo->planets($owner->universe, freeOnly: true), 0, 7);
        self::assertCount(7, $worlds);
        foreach ($worlds as $world) {
            $world->acquireBy($owner, new \DateTimeImmutable());
            static::getContainer()->get(\App\Service\Colony\ResourceService::class)->initialize($world, true);
        }
        $em->flush();
        // Une petite marge couvre les lectures du bandeau et les données de présentation du compte.
        self::assertLessThanOrEqual($single + 4, $readsForTable(8));
        $secondUniverse = $em->getRepository(Universe::class)->findOneBy(['slug' => 'turbo-1']);
        $player = $em->find(\App\Entity\Player::class, $owner->player->id);
        static::getContainer()->get(UniverseService::class)->select($player, $secondUniverse->id);
        $client->loginUser($player);
        $client->request('GET', '/flottes/empire');
        self::assertResponseRedirects('/planetes/flotte', 301);
        $client->request('GET', '/planetes/flotte?membership='.$owner->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Votre empire ne possède encore aucune unité.');
        self::assertSelectorNotExists('.fleet-composition-table');
    }
}
