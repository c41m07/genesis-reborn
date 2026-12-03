<?php
namespace App\Tests\Integration;

use App\Entity\{GameEvent,Planet,PlanetBuilding,PlanetResource,Universe};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ResourceService;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter,UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class ResourceBalanceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em=self::getContainer()->get(EntityManagerInterface::class);
        $params=$this->em->getConnection()->getParams();
        if(($params['host']??'')!=='database-test'||($params['dbname']??'')!=='genesis_v2_test') throw new \RuntimeException('Base de test non isolée.');
        $tool=new SchemaTool($this->em);$metadata=$this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);$tool->createSchema($metadata);
        $this->clock=new MockClock('2026-11-02T11:00:00Z');
        self::getContainer()->set('clock',$this->clock);
        self::getContainer()->get(UniverseImporter::class)->import();
    }

    private function planet(): Planet
    {
        $data=new RegistrationData();$data->email='balance@example.test';$data->username='Balance';$data->plainPassword='A-test-password-2026';
        $player=self::getContainer()->get(RegistrationService::class)->register($data);
        $universe=$this->em->getRepository(Universe::class)->findOneBy(['slug'=>'omega-1']);
        self::getContainer()->get(UniverseService::class)->select($player,$universe->id);
        $planet=$this->em->getRepository(Planet::class)->findOneBy(['owner'=>$player->currentPlayerUniverse]);
        $this->position($planet,5);return $planet;
    }

    private function position(Planet $planet,int $position): void
    {
        if($planet->position===$position) return;
        $previous=$planet->position;
        $other=$this->em->getRepository(Planet::class)->findOneBy(['solarSystem'=>$planet->solarSystem,'position'=>$position]);
        $planet->position=0;$this->em->flush();
        if($other!==null) {$other->position=$previous;$this->em->flush();}
        $planet->position=$position;$this->em->flush();
    }

    private function rows(Planet $planet): array
    {
        $rows=[];foreach($this->em->getRepository(PlanetResource::class)->findBy(['planet'=>$planet]) as $row) $rows[$row->resourceType]=$row;
        return $rows;
    }

    public function testFutureHomeStocksAndReferenceHourlyProduction(): void
    {
        $planet=$this->planet();$resources=self::getContainer()->get(ResourceService::class);$rows=$this->rows($planet);
        foreach($rows as $row) {
            self::assertSame(10000.0,$row->currentStock);
            self::assertSame(10000.0,$resources->capacity($planet,$row->resourceType,[]));
            $row->currentStock=0;
        }
        $this->em->flush();
        $rates=['metal'=>10,'electricity'=>0,'antimatter'=>0,'hydrogen'=>0,'nano'=>10];
        foreach($resources->snapshot($planet) as $slug=>$row) self::assertEqualsWithDelta($rates[$slug],$row['rate']*3600,1e-8);
        $this->clock->sleep(3600);
        foreach($resources->snapshot($planet) as $slug=>$row) self::assertEqualsWithDelta($rates[$slug],$row['stock'],1e-8);
        // La consultation seule ne réécrit pas les lignes de ressources.
        foreach($rows as $row) {$this->em->refresh($row);self::assertSame(0.0,$row->currentStock);}
        $resources->initialize($planet);
        foreach($rows as $row) self::assertSame(0.0,$row->currentStock);
    }

    public function testFullHydrogenTankReportsZeroUntilDemandExceedsProduction(): void
    {
        $planet = $this->planet();
        $resources = self::getContainer()->get(ResourceService::class);
        $rows = $this->rows($planet);
        $rows['antimatter']->currentStock = 0;
        $refinery = new PlanetBuilding();
        $refinery->planet = $planet;
        $refinery->slug = 'mine_hydrogen';
        $refinery->level = 10;
        $this->em->persist($refinery);
        $reactor = new PlanetBuilding();
        $reactor->planet = $planet;
        $reactor->slug = 'mine_antimatter';
        $reactor->level = 4;
        $this->em->persist($reactor);
        $this->em->flush();

        $balanced = $resources->snapshot($planet, true)['hydrogen'];
        self::assertSame($balanced['capacity'], $balanced['stock']);
        self::assertGreaterThan(0.0, $balanced['consumption']);
        self::assertSame(0.0, $balanced['rate']);
        self::assertNull($balanced['estimateSeconds']);

        $reactor->level = 30;
        $this->em->flush();
        $deficit = $resources->snapshot($planet, true)['hydrogen'];
        self::assertLessThan(0.0, $deficit['rate']);
        self::assertGreaterThan(0, $deficit['estimateSeconds']);
    }

    public function testPassiveIncomeCanFundAFirstMineButDoesNotCreateElectricity(): void
    {
        $planet=$this->planet();$resources=self::getContainer()->get(ResourceService::class);
        foreach($this->rows($planet) as $row) $row->currentStock=0;
        $this->em->flush();$this->clock->sleep(48*3600);
        $snapshot=$resources->snapshot($planet,true);
        self::assertArrayNotHasKey('sources',$resources->snapshot($planet)['metal']);
        self::assertEqualsWithDelta(480,$snapshot['metal']['stock'],1e-7);
        self::assertEqualsWithDelta(480,$snapshot['nano']['stock'],1e-7);
        foreach(['electricity','antimatter','hydrogen'] as $slug) {
            self::assertSame(0.0,$snapshot[$slug]['stock']);
            self::assertSame(0.0,$snapshot[$slug]['rate']);
        }
        $resources->consume($planet,['metal'=>384,'nano'=>208]);
        self::assertEqualsWithDelta(10,$snapshot['metal']['sources']['base']*3600,1e-7);
    }

    public function testGrossProductionAndInputsRemainVisibleAcrossSaturationAndShortages(): void
    {
        $planet=$this->planet();$resources=self::getContainer()->get(ResourceService::class);$rows=$this->rows($planet);
        foreach(['mine_metal','mine_antimatter'] as $slug) {$building=new PlanetBuilding();$building->planet=$planet;$building->slug=$slug;$building->level=1;$this->em->persist($building);}
        foreach($rows as $row) $row->currentStock=in_array($row->resourceType,['electricity','hydrogen'],true)?5000:0;
        $this->em->flush();$active=$resources->snapshot($planet,true);
        self::assertEqualsWithDelta(370.9,$active['metal']['potentialGross']*3600,1e-7);
        self::assertEqualsWithDelta(370.9,$active['metal']['gross']*3600,1e-7);
        self::assertEqualsWithDelta(90.225,$active['antimatter']['potentialGross']*3600,1e-7);
        self::assertEqualsWithDelta(90.1125,$active['antimatter']['productionInputs']['electricity']['gross']*3600,1e-7);
        self::assertEqualsWithDelta(360.9,$active['antimatter']['productionInputs']['hydrogen']['gross']*3600,1e-7);
        foreach($active['antimatter']['productionInputs'] as $input) self::assertSame($input['gross'],$input['actual']);
        self::assertNotNull($active['metal']['estimateSeconds']);
        self::assertEqualsWithDelta(270.3375,$active['electricity']['consumptionPotential']*3600,1e-7);
        self::assertEqualsWithDelta(360.9,$active['hydrogen']['consumptionPotential']*3600,1e-7);
        self::assertArrayHasKey('mine_antimatter',$active['hydrogen']['consumerSources']);
        self::assertArrayHasKey('mine_metal',$active['electricity']['consumerSources']);
        foreach(['metal','antimatter'] as $slug) $rows[$slug]->currentStock=10000;
        $this->em->flush();$full=$resources->snapshot($planet,true);
        foreach(['metal','antimatter'] as $slug) {
            self::assertSame($active[$slug]['potentialGross'],$full[$slug]['potentialGross']);
            self::assertSame(0.0,$full[$slug]['rate']);self::assertNull($full[$slug]['estimateSeconds']);
            foreach($full[$slug]['productionInputs'] as $fuel=>$input) {self::assertSame($active[$slug]['productionInputs'][$fuel]['gross'],$input['gross']);self::assertSame(0.0,$input['actual']);}
        }
        self::assertSame($active['electricity']['consumptionPotential'],$full['electricity']['consumptionPotential']);
        self::assertSame(0.0,$full['electricity']['consumerSources']['mine_metal']['actual']);
        foreach($rows as $row) $row->currentStock=0;
        $this->em->flush();$shortage=$resources->snapshot($planet,true);
        self::assertEqualsWithDelta(46.09,$shortage['metal']['rate']*3600,1e-7);
        self::assertSame(0.0,$shortage['antimatter']['gross']);
        self::assertSame($active['metal']['potentialGross'],$shortage['metal']['potentialGross']);
        self::assertSame($active['antimatter']['productionInputs']['hydrogen']['gross'],$shortage['antimatter']['productionInputs']['hydrogen']['gross']);
        self::assertSame(0.0,$shortage['antimatter']['productionInputs']['hydrogen']['actual']);
        self::assertArrayNotHasKey('productionInputs',$resources->snapshot($planet)['antimatter']);
    }

    public function testNanoProductionAndElectricityConsumptionByRank(): void
    {
        $planet = $this->planet();
        $resources = self::getContainer()->get(ResourceService::class);

        foreach (['basic' => 180, 'intermediate' => 270, 'superior' => 405] as $tier => $rate) {
            $growth = ['basic' => 1.0025, 'intermediate' => 1.005, 'superior' => 1.01][$tier];
            $levels = ['mine_nano' => [$tier => 1]];
            self::assertEqualsWithDelta($rate * $growth + 10, $resources->rate($planet, 'nano', 0, $levels) * 3600, 1e-7);
            $electricityGrowth = ['basic' => 1.00125, 'intermediate' => 1.000625, 'superior' => 1.0003125][$tier];
            self::assertEqualsWithDelta($rate * $electricityGrowth, $resources->factoryConsumption($planet, 'mine_nano', $levels)['electricity'] * 3600, 1e-7);
        }
    }

    public function testAntimatterRequiresEightTimesTheElectricityOfHydrogenByRank(): void
    {
        $planet = $this->planet();
        $resources = self::getContainer()->get(ResourceService::class);

        foreach (['basic' => 90, 'intermediate' => 135, 'superior' => 202.5] as $tier => $hourlyAntimatter) {
            $growth = ['basic' => 1.0025, 'intermediate' => 1.005, 'superior' => 1.01][$tier];
            $levels = ['mine_antimatter' => [$tier => 1], 'mine_hydrogen' => [$tier => 1]];
            $antimatterProduction = $resources->rate($planet, 'antimatter', 0, $levels);
            $hydrogenProduction = $resources->rate($planet, 'hydrogen', 0, $levels);
            $reactorConsumption = $resources->factoryConsumption($planet, 'mine_antimatter', $levels);
            $refineryConsumption = $resources->factoryConsumption($planet, 'mine_hydrogen', $levels);

            self::assertEqualsWithDelta($hourlyAntimatter * $growth, $antimatterProduction * 3600, 1e-7, $tier);
            $electricityGrowth = ['basic' => 1.00125, 'intermediate' => 1.000625, 'superior' => 1.0003125][$tier];
            self::assertEqualsWithDelta($hourlyAntimatter * $electricityGrowth, $reactorConsumption['electricity'] * 3600, 1e-7, $tier);
            self::assertEqualsWithDelta(4 * $hourlyAntimatter * $growth, $reactorConsumption['hydrogen'] * 3600, 1e-7, $tier);

            // L’électricité de la raffinerie est imputée à l’hydrogène utilisé par le piège.
            $electricityPerHydrogen = $refineryConsumption['electricity'] / $hydrogenProduction;
            $totalElectricity = $reactorConsumption['electricity'] + $reactorConsumption['hydrogen'] * $electricityPerHydrogen;
            self::assertEqualsWithDelta(8 * $electricityPerHydrogen, $totalElectricity / $antimatterProduction, 1e-7, $tier);
        }
    }

    public function testMixedRankMineDebitsTheElectricityShownForItsInstalledLevels(): void
    {
        $planet = $this->planet();
        $resources = self::getContainer()->get(ResourceService::class);
        $rows = $this->rows($planet);
        $rows['metal']->currentStock = 0;
        $rows['electricity']->currentStock = 5000;
        foreach (GameCatalog::TIERS as $tier) {
            $building = new PlanetBuilding();
            $building->planet = $planet;
            $building->slug = 'mine_metal';
            $building->tier = $tier;
            $building->level = 25;
            $this->em->persist($building);
        }
        $this->em->flush();

        $hourlyElectricity = 4642.75472955 + 6856.26356897 + 10204.39890526;
        $snapshot = $resources->snapshot($planet, true);
        self::assertEqualsWithDelta($hourlyElectricity, $snapshot['electricity']['consumption'] * 3600, 1e-7);

        $this->clock->sleep(60);
        $resources->materialize($planet);
        $this->em->flush();
        $this->em->refresh($rows['electricity']);
        self::assertEqualsWithDelta(5000 - $hourlyElectricity / 60, $rows['electricity']->currentStock, 1e-7);
    }

    public function testOfflinePeriodUsesCurrentRatesWithoutAnActivationDate(): void
    {
        $planet=$this->planet();$resources=self::getContainer()->get(ResourceService::class);
        $rows=$this->rows($planet);
        foreach($rows as $row) $row->currentStock=0;
        $this->em->flush();$this->clock->sleep(7200);
        $expected=['metal'=>20,'electricity'=>0,'antimatter'=>0,'hydrogen'=>0,'nano'=>20];
        $snapshot=$resources->snapshot($planet);
        foreach($expected as $slug=>$stock) {
            self::assertEqualsWithDelta($stock,$snapshot[$slug]['stock'],1e-7,$slug);
            self::assertSame(10000.0,$snapshot[$slug]['capacity']);
        }
        $resources->materialize($planet);$this->em->flush();
        $resources->materialize($planet);
        foreach($expected as $slug=>$stock) self::assertEqualsWithDelta($stock,$rows[$slug]->currentStock,1e-7);
        $this->clock->sleep(3600);
        self::assertEqualsWithDelta(30,$resources->snapshot($planet)['metal']['stock'],1e-7);
    }

    public function testSurplusRemainsSpendableAndCannotBeErasedByRefundsOrDeposits(): void
    {
        $planet=$this->planet();$resources=self::getContainer()->get(ResourceService::class);
        foreach($this->rows($planet) as $row) $row->currentStock=25000;
        $this->em->flush();$this->clock->sleep(7200);
        $snapshot=$resources->snapshot($planet);
        self::assertEqualsWithDelta(25000,$snapshot['metal']['stock'],1e-7);
        foreach($snapshot as $row) {self::assertGreaterThan(10000,$row['stock']);self::assertSame(0.0,$row['rate']);}
        $rows=$resources->materialize($planet);$this->em->flush();
        $resources->consume($planet,['metal'=>1000]);
        self::assertEqualsWithDelta(24000,$rows['metal']->currentStock,1e-7);
        $resources->refund($planet,['metal'=>1000],1);
        self::assertEqualsWithDelta(24000,$rows['metal']->currentStock,1e-7);
        $deposit=$resources->deposit($planet,['metal'=>500]);
        self::assertSame(0.0,$deposit['delivered']['metal']);self::assertSame(500.0,$deposit['overflow']['metal']);
        self::assertEqualsWithDelta(24000,$rows['metal']->currentStock,1e-7);
        $resources->consume($planet,['metal'=>15000]);$this->em->flush();$this->clock->sleep(3600);
        self::assertEqualsWithDelta(9010,$resources->snapshot($planet)['metal']['stock'],1e-7);
    }

    public function testStorageBuildingBonusesKeepTheirExistingTierFactors(): void
    {
        $planet=$this->planet();$resources=self::getContainer()->get(ResourceService::class);
        self::assertEqualsWithDelta(494438.75,$resources->capacity($planet,'metal',['storage_metal'=>['basic'=>2,'intermediate'=>1,'superior'=>1]]),1e-7);
        self::assertSame(10000.0,$resources->capacity($planet,'nano',[]));
        self::assertEqualsWithDelta(1314875.861428, $resources->capacity($planet, 'metal', ['storage_metal' => ['basic'=>5, 'intermediate'=>5, 'superior'=>1]]), 1e-5);
        $levels = ['mine_metal' => ['basic'=>50, 'intermediate'=>25, 'superior'=>1]];
        $industrial = $resources->rate($planet, 'metal', 0, $levels) - $resources->rate($planet, 'metal', 0, []);
        self::assertEqualsWithDelta(36504.330989, $industrial * 3600, 1e-5);
    }

    public function testPositionUniverseAndEventMultipliersStillApplyToNewPassiveRates(): void
    {
        $planet=$this->planet();$this->position($planet,1);
        $universe=$planet->owner->universe;$universe->gameSettings['multipliers']['resource_production']=2;
        $event=new GameEvent();$event->name='Production de test';$event->type='production_bonus';$event->status='active';$event->universe=$universe;
        $event->startsAt=$this->clock->now()->modify('-1 hour');$event->endsAt=$this->clock->now()->modify('+1 hour');$event->parameters=['percentage'=>50];
        $this->em->persist($event);$this->em->flush();
        $resources=self::getContainer()->get(ResourceService::class);
        foreach(['metal'=>36,'electricity'=>0,'antimatter'=>0,'hydrogen'=>0,'nano'=>36] as $slug=>$hourly) self::assertEqualsWithDelta($hourly,$resources->rate($planet,$slug,0,[])*3600,1e-7,$slug);
    }

    public function testDefaultRulesApplyImmediatelyAndDoNotResetExistingRows(): void
    {
        $planet=$this->planet();$resources=self::getContainer()->get(ResourceService::class);$rows=$this->rows($planet);
        self::assertSame(10000.0,$rows['metal']->currentStock);
        self::assertSame(10000.0,$resources->capacity($planet,'metal',[]));
        self::assertEqualsWithDelta(10,$resources->rate($planet,'metal',0,[])*3600,1e-8);
        $rows['metal']->currentStock=12345;$this->em->flush();$resources->initialize($planet);
        self::assertSame(12345.0,$rows['metal']->currentStock);
    }
}
