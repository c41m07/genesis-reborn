<?php
namespace App\Tests\Service;

use App\Entity\{Galaxy,Planet,SolarSystem,Universe};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{CatalogueDetails,CatalogueInsights};
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CatalogueDetailsTest extends KernelTestCase
{
    private GameCatalog $catalog;
    private CatalogueDetails $details;
    private Planet $planet;

    protected function setUp():void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $params = $entityManager->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }
        $schema = new \Doctrine\ORM\Tools\SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->catalog=self::getContainer()->get(GameCatalog::class);
        $this->details=self::getContainer()->get(CatalogueDetails::class);
        $universe=new Universe();$universe->slug='omega-1';
        $galaxy=new Galaxy();$galaxy->universe=$universe;
        $system=new SolarSystem();$system->galaxy=$galaxy;
        $this->planet=new Planet();$this->planet->solarSystem=$system;$this->planet->position=5;
    }

    private function describe(string $group,string $slug,string $tier='basic',int $target=1,array $buildings=[],array $tech=[]):array
    {
        return $this->details->describe($this->catalog->getTierForUniverse($this->planet->solarSystem->galaxy->universe,$group,$slug,$tier),$group,$target,$this->planet,$buildings,$tech);
    }

    public function testEveryCatalogueRankHasUsefulDetailsAndRequirements():void
    {
        $count=0;
        foreach(['buildings','technologies','ships','defenses'] as $group)foreach($this->catalog->all($group) as $base)foreach(GameCatalog::availableTiers($base) as $tier){
            $details=$this->describe($group,$base['slug'],$tier);
            self::assertNotEmpty($details['intro'],$base['slug']);self::assertNotEmpty($details['scope']);self::assertNotEmpty($details['sections']);
            foreach($details['sections'] as $section){self::assertNotEmpty($section['title']);self::assertTrue($section['rows']!==[]||$section['paragraphs']!==[]);}
            if (in_array($group, ['ships', 'defenses'], true)) {
                $definition = $this->catalog->getTierForUniverse($this->planet->solarSystem->galaxy->universe, $group, $base['slug'], $tier);
                $mobile = $group === 'ships' && ($definition['mobile'] ?? true);
                $labels = array_column($details['performance'], 'label');
                self::assertCount(7 + (($definition['base_attack'] ?? 0) > 0 ? 1 : 0) + (isset($definition['secondary_attack']) ? 1 : 0) + ($mobile ? 7 : 0), $labels);
                self::assertSame($mobile, in_array('Vitesse locale', $labels, true));
                self::assertSame($mobile, in_array('Vitesse intersystème', $labels, true));
            }
            ++$count;
        }
        self::assertSame(157,$count);
    }

    public function testEspionageCatalogueExplainsTheConfiguredRisksAndDefensiveCap():void
    {
        foreach([['ships','probe'],['technologies','signature_masking'],['technologies','intelligence_countermeasures'],['technologies','tactical_intelligence']] as [$group,$slug]) {
            $details=$this->describe($group,$slug);
            $text=implode(' ',array_merge(...array_column($details['sections'],'paragraphs')));
            foreach(['Basique : 50 %','Intermédiaire : 40 %','Supérieur : 30 %','moyenne est pondérée','tranche complète de 5 sondes','limite de 20 points','quel que soit son rang','10 / 30 / 50 %','essais Alpha'] as $expected) self::assertStringContainsString($expected,$text);
        }
    }

    public function testHelpExplainsSecondarySalvosAndIntergalacticDeliveries(): void
    {
        $paragraphs = function (string $group, string $slug): string {
            $details = $this->describe($group, $slug);
            return implode(' ', array_merge(...array_column($details['sections'], 'paragraphs')));
        };

        self::assertStringContainsString('armes principales et secondaires', $paragraphs('technologies', 'rapid_fire_cycle'));
        self::assertStringContainsString('Le Séquenceur de salves peut accorder des tirs bonus aux deux armes', $paragraphs('ships', 'battleship'));
        $transport = $paragraphs('ships', 'transport');
        self::assertStringContainsString('vos colonies dans une autre galaxie', $transport);
        self::assertStringContainsString('corridor ouvert', $transport);
    }

    public function testMilitarySheetIncludesResearchAndLocalFortressWithoutChangingBaseStats():void
    {
        $max=['basic'=>25,'intermediate'=>25,'superior'=>25];
        $details=$this->describe('ships','battleship',tech:['weapons_engineering'=>$max]);
        $stats=array_column($details['performance'],null,'label');
        self::assertEqualsWithDelta($stats['Attaque principale par tir']['base']*1.25,$stats['Attaque principale par tir']['effective'],1e-8);
        self::assertEqualsWithDelta($stats['Attaque secondaire']['base']*1.25,$stats['Attaque secondaire']['effective'],1e-8);
        $details=$this->describe('defenses','ground_turret_anti_light',buildings:['fortress'=>['basic'=>10,'intermediate'=>10,'superior'=>10]],tech:['structural_armor'=>$max]);
        $stats=array_column($details['performance'],null,'label');
        self::assertEqualsWithDelta($stats['Structure']['base']*1.25*1.25,$stats['Structure']['effective'],1e-8);
    }

    public function testFactoryBenefitCardsShowTheNewProductionRanksAndConsumption():void
    {
        $insights=self::getContainer()->get(CatalogueInsights::class);
        $universe=$this->planet->solarSystem->galaxy->universe;
        $plant=$this->catalog->getTierForUniverse($universe,'buildings','power_plant','superior');
        $rows=array_column($insights->benefits($plant,'buildings',1,$this->planet,[],[]),null,'label');
        self::assertEqualsWithDelta(2454.3,$rows['Production d’électricité']['after']-$rows['Production d’électricité']['before'],1e-8);
        $reactor=$this->catalog->getTierForUniverse($universe,'buildings','mine_antimatter','superior');
        $rows=array_column($insights->benefits($reactor,'buildings',1,$this->planet,[],[]),null,'label');
        self::assertEqualsWithDelta(204.525,$rows['Production d’antimatière']['after']-$rows['Production d’antimatière']['before'],1e-8);
        self::assertEqualsWithDelta(818.1,$rows['Consommation d’hydrogène']['after']-$rows['Consommation d’hydrogène']['before'],1e-8);
        self::assertEqualsWithDelta(202.5 * 1.0003125,$rows['Consommation électrique']['after']-$rows['Consommation électrique']['before'],1e-8);
    }

    public function testFactoryBenefitsExcludeLevelsAlreadyQueued():void
    {
        $insights=self::getContainer()->get(CatalogueInsights::class);
        $twig=self::getContainer()->get(\Twig\Environment::class);
        $universe=$this->planet->solarSystem->galaxy->universe;
        $levels=['mine_metal'=>['basic'=>10,'intermediate'=>4,'superior'=>2]];
        foreach(['basic'=>[360,180],'intermediate'=>[540,270],'superior'=>[810,405]] as $tier=>[$production,$consumption]){
            $definition=$this->catalog->getTierForUniverse($universe,'buildings','mine_metal',$tier);
            $rows=array_column($insights->benefits($definition,'buildings',$levels['mine_metal'][$tier]+3,$this->planet,$levels,[]),null,'label');
            $output=$rows['Production de métal'];$use=$rows['Consommation électrique'];
            $growth = ['basic'=>1.0025, 'intermediate'=>1.005, 'superior'=>1.01][$tier];
            $electricGrowth = ['basic'=>1.00125, 'intermediate'=>1.000625, 'superior'=>1.0003125][$tier];
            $target = $levels['mine_metal'][$tier] + 3;
            $production *= $target * $growth ** $target - ($target - 1) * $growth ** ($target - 1);
            $consumption *= $target * $electricGrowth ** $target - ($target - 1) * $electricGrowth ** ($target - 1);
            self::assertEqualsWithDelta($production,$output['after']-$output['before'],1e-8,$tier);
            self::assertEqualsWithDelta($consumption,$use['after']-$use['before'],1e-8,$tier);
            self::assertSame('+'.number_format($production, 2, ',', ' ').' / h',trim($twig->render('ui/catalogue_benefit_value.html.twig',['benefit'=>$output])));
            self::assertSame('−'.rtrim(rtrim(number_format($consumption, 2, ',', ' '), '0'), ',').' / h',trim($twig->render('ui/catalogue_benefit_value.html.twig',['benefit'=>$use])));
        }
        self::assertSame(['mine_metal'=>['basic'=>10,'intermediate'=>4,'superior'=>2]],$levels);
    }

    public function testResearchBenefitsExcludeLevelsAlreadyQueued():void
    {
        $insights=self::getContainer()->get(CatalogueInsights::class);
        $universe=$this->planet->solarSystem->galaxy->universe;
        foreach($this->catalog->all('technologies') as $slug=>$base)foreach(GameCatalog::availableTiers($base) as $tier){
            $definition=$this->catalog->getTierForUniverse($universe,'technologies',$slug,$tier);
            $levels=[$slug=>['basic'=>1,'intermediate'=>1,'superior'=>1]];
            $completed=$levels;$completed[$slug][$tier]=3;
            $expected=$insights->benefits($definition,'technologies',4,$this->planet,[],$completed);
            $queued=$insights->benefits($definition,'technologies',4,$this->planet,[],$levels);
            self::assertNotEmpty($expected,$slug.'/'.$tier);
            self::assertSame($expected,$queued,$slug.'/'.$tier.' : seul le passage de 3 à 4 doit être affiché.');
        }
    }

    public function testShipCharacteristicsIncludeResearchForTheSelectedRank():void
    {
        $max=['basic'=>25,'intermediate'=>25,'superior'=>25];
        $tech=array_fill_keys(['weapons_engineering','structural_armor','shield_harmonics','weapon_calibration','target_acquisition','evasive_navigation','signature_reduction','vector_propulsion','modular_cargo_bays','cryogenic_reserves','rapid_fire_cycle'],$max);
        $insights=self::getContainer()->get(CatalogueInsights::class);
        $definition=$this->catalog->getTierForUniverse($this->planet->solarSystem->galaxy->universe,'ships','destroyer','intermediate');
        $rows=array_column($insights->benefits($definition,'ships',1,$this->planet,[],$tech),null,'label');
        foreach(['Attaque principale par tir'=>876.25,'Structure'=>3000.0,'Bouclier'=>1125.0,'Précision'=>115.0,'Suivi de cible'=>80.5,'Esquive'=>9.6,'Signature'=>33.75,'Attaque secondaire'=>187.5,'Chance de tir bonus'=>50.0] as $label=>$expected){
            self::assertEqualsWithDelta($expected,$rows[$label]['value'],1e-8,$label);
        }
        foreach(['Vitesse locale'=>'speed_system','Vitesse intersystème'=>'speed_galaxy','Capacité de fret'=>'cargo_capacity','Réservoir d’hydrogène'=>'fuel_capacity'] as $label=>$stat)self::assertEqualsWithDelta($definition[$stat]*($stat === 'fuel_capacity' ? 2.5 : 1.25),$rows[$label]['value'],1e-8,$label);
        self::assertSame('2–4 par round',$rows['Tirs principaux']['text']);
        self::assertEqualsWithDelta(2628.75, $rows['Attaque principale par tir']['summary']['value'], 1e-8, 'Le résumé utilise les dégâts par tir après recherches, sans les tirs bonus.');
        self::assertSame('6–6 par round',$rows['Tirs secondaires']['text']);
        self::assertSame(50,$rows['Écart de précision secondaire']['value']);
        self::assertSame(701,$definition['base_attack'],'Le catalogue de base ne doit pas être modifié.');
        $twig=self::getContainer()->get(\Twig\Environment::class);
        $html=$twig->render('ui/catalogue_benefits.html.twig',['card'=>['maximum'=>false,'benefits'=>array_values($rows),'details'=>['unlocks'=>[]],'target'=>1],'group'=>'ships','d'=>$definition,'show_locked_items'=>false]);
        self::assertStringContainsString('876,25',$html);
        self::assertStringContainsString('Vos recherches sont incluses',$html);
        self::assertStringNotContainsString('Prix unitaire', $html);
        $quoted = $twig->render('ui/catalogue_benefits.html.twig', [
            'card' => ['maximum' => false, 'benefits' => array_values($rows), 'costs' => ['metal' => 987, 'nano' => 0], 'scorePoints' => 42],
            'group' => 'ships', 'd' => $definition,
            'resources' => ['metal' => ['label' => 'Métal'], 'nano' => ['label' => 'Nano']],
        ]);
        self::assertStringNotContainsString('prix unitaire', strtolower($quoted));
        self::assertStringNotContainsString('987', $quoted);
        self::assertStringContainsString('Points pour une unité', $quoted);
        self::assertStringContainsString('876,25', $quoted);
    }

    public function testShipSummaryAveragesPrimaryShotsWithoutChangingThePerShotDetail(): void
    {
        $insights = self::getContainer()->get(CatalogueInsights::class);
        $definition = $this->catalog->withTier($this->catalog->get('ships', 'fighter'), 'basic');
        $definition['base_attack'] = 100;
        $definition['shots_min'] = 2;
        $definition['shots_max'] = 3;
        $definition['secondary_attack'] = 999;
        $definition['secondary_shots_min'] = 6;
        $definition['secondary_shots_max'] = 6;
        $benefits = $insights->benefits($definition, 'ships', 1, $this->planet, [], []);
        $rows = array_column($benefits, null, 'label');
        self::assertSame(100, $rows['Attaque principale par tir']['value']);
        self::assertEqualsWithDelta(250, $rows['Attaque principale par tir']['summary']['value'], 1e-8);
        $twig = self::getContainer()->get(\Twig\Environment::class);
        $card = ['benefits' => $benefits, 'filter_category' => 'light'];
        $html = $twig->render('ui/core_construction_benefit.html.twig', ['card' => $card, 'd' => $definition]);
        self::assertStringContainsString('Attaque moyenne', $html);
        self::assertStringContainsString('250 par round', $html);
        self::assertStringNotContainsString('999', $html);
    }

    public function testDefenseSummaryUsesResearchedDamageAndPrimaryShotsOnly(): void
    {
        $definition = $this->catalog->withTier($this->catalog->get('defenses', 'ground_turret_anti_light'), 'basic');
        $definition['shots_max'] = 4;
        $rankLevels = ['basic' => 25, 'intermediate' => 25, 'superior' => 25];
        $tech = ['weapons_engineering' => $rankLevels, 'rapid_fire_cycle' => $rankLevels];
        $insights = self::getContainer()->get(CatalogueInsights::class);
        $standard = array_column($insights->benefits($definition, 'defenses', 1, $this->planet, [], $tech), null, 'label');
        // En configuration standard, la recherche d'armement ne s'applique qu'aux vaisseaux.
        self::assertSame(45, $standard['Attaque principale par tir']['value']);
        self::assertEqualsWithDelta(157.5, $standard['Attaque principale par tir']['summary']['value'], 1e-8);

        // Une définition d'univers qui vise aussi les défenses suit exactement le moteur de combat.
        $this->planet->solarSystem->galaxy->universe->gameSettings = [
            'catalog_overrides' => ['technologies' => ['weapons_engineering' => ['effect' => ['targets' => 'all_combat_units']]]],
        ];
        $benefits = $insights->benefits($definition, 'defenses', 1, $this->planet, [], $tech);
        $rows = array_column($benefits, null, 'label');
        self::assertSame(45, $definition['base_attack']);
        self::assertEqualsWithDelta(56.25, $rows['Attaque principale par tir']['value'], 1e-8);
        self::assertSame('3–4 par round', $rows['Tirs principaux']['text']);
        self::assertEqualsWithDelta(196.875, $rows['Attaque principale par tir']['summary']['value'], 1e-8);
        $html = self::getContainer()->get(\Twig\Environment::class)->render('ui/core_construction_benefit.html.twig', [
            'card' => ['benefits' => $benefits, 'filter_category' => 'light'],
            'd' => $definition,
        ]);
        self::assertStringContainsString('Attaque moyenne', $html);
        self::assertStringContainsString('196,88 par round', $html);
        self::assertStringNotContainsString('56,25', $html);
    }

    public function testShipCharacteristicsWithoutResearchKeepBaseValuesAndUnarmedShipsDoNotGainShots():void
    {
        $insights=self::getContainer()->get(CatalogueInsights::class);
        $definition=$this->catalog->getTierForUniverse($this->planet->solarSystem->galaxy->universe,'ships','fighter','superior');
        $rows=array_column($insights->benefits($definition,'ships',1,$this->planet,[],[]),null,'label');
        self::assertSame(54,$rows['Attaque principale par tir']['value']);
        self::assertSame(338,$rows['Structure']['value']);
        self::assertSame(113,$rows['Bouclier']['value']);
        self::assertSame(0.0,$rows['Chance de tir bonus']['value']);
        self::assertSame(0,$rows['Structure']['decimals']);
        $probe=$this->catalog->getTierForUniverse($this->planet->solarSystem->galaxy->universe,'ships','probe','basic');
        $rows=array_column($insights->benefits($probe,'ships',1,$this->planet,[],['rapid_fire_cycle'=>['basic'=>25,'intermediate'=>25,'superior'=>25]]),null,'label');
        self::assertSame('Aucun',$rows['Tirs principaux']['text']);
        self::assertArrayNotHasKey('Chance de tir bonus',$rows);
    }

    public function testColonizationDetailsShowLinearGainAndUniverseCap():void
    {
        $details=$this->describe('technologies','colonial_expansion');
        $section=$details['sections'][0];$rows=array_column($section['rows'],null,'label');
        self::assertSame(1,$rows['Limite totale actuelle']['value']);self::assertSame(2,$rows['Limite après ce niveau']['value']);
        self::assertStringContainsString('+1 emplacement',implode(' ',$section['paragraphs']));
        $this->planet->solarSystem->galaxy->universe->gameSettings=['limits'=>['max_planets'=>2]];
        $all=['colonial_expansion'=>['basic'=>4,'intermediate'=>4,'superior'=>3]];
        $section=$this->describe('technologies','colonial_expansion','superior',4,tech:$all)['sections'][0];
        self::assertSame(2,$section['rows'][1]['value']);
        self::assertStringContainsString('plafond de cet univers est atteint',implode(' ',$section['paragraphs']));
        $d=$this->catalog->withTier($this->catalog->get('technologies','colonial_expansion'),'superior');
        $benefit=self::getContainer()->get(CatalogueInsights::class)->benefits($d,'technologies',4,$this->planet,[],$all)[0];
        self::assertSame(2,$benefit['before']);self::assertSame(2,$benefit['after']);
    }

    public function testColonizationLinearRankCaps():void
    {
        $effect=$this->catalog->get('technologies','colonial_expansion')['effect'];
        self::assertSame(1,GameCatalog::colonyLimit(['basic'=>0,'intermediate'=>0,'superior'=>0],$effect,31));
        self::assertSame(2,GameCatalog::colonyLimit(['basic'=>1],$effect,31));
        self::assertSame(6,GameCatalog::colonyLimit(['basic'=>5],$effect,31));
        self::assertSame(16,GameCatalog::colonyLimit(['basic'=>5,'intermediate'=>10],$effect,31));
        self::assertSame(31,GameCatalog::colonyLimit(['basic'=>5,'intermediate'=>10,'superior'=>15],$effect,31));
        self::assertSame(9,GameCatalog::colonyLimit(['basic'=>5,'intermediate'=>10,'superior'=>15],$effect,9));
    }

    public function testInitialUnlocksMatchTheExactResearchRank():void
    {
        $basic=$this->describe('technologies','signature_masking')['unlocks'];
        self::assertNotEmpty(array_filter($basic,static fn(array $u):bool=>$u['slug']==='signature_reduction'&&$u['tier']==='basic'&&$u['requiredLevel']===2));
        self::assertEmpty(array_filter($basic,static fn(array $u):bool=>$u['slug']==='signature_reduction'&&$u['tier']!=='basic'));
        $intermediate=$this->describe('technologies','signature_masking','intermediate')['unlocks'];
        self::assertNotEmpty(array_filter($intermediate,static fn(array $u):bool=>$u['slug']==='signature_reduction'&&$u['tier']==='intermediate'&&$u['requiredLevel']===2));
        self::assertEmpty(array_filter($intermediate,static fn(array $u):bool=>$u['slug']==='signature_reduction'&&$u['tier']!=='intermediate'));
    }

    public function testCounterTargetNamesAreGenericAndIndependentOfShipRank():void
    {
        $reference=null;
        foreach(GameCatalog::TIERS as $tier){
            $details=$this->describe('ships','corvette',$tier);
            $sections=array_values(array_filter($details['sections'],static fn(array $s):bool=>$s['title']==='Contres et faiblesses'));
            self::assertCount(1,$sections);
            self::assertSame(['Chasseur','Capital'],array_column($sections[0]['rows'],'label'));
            self::assertStringContainsString('Chasseur standard, le Chasseur furtif et l’Intercepteur',implode(' ',$sections[0]['paragraphs']));
            if($reference===null)$reference=$sections[0]['rows'];else self::assertSame($reference,$sections[0]['rows']);
            self::assertStringNotContainsString('Vaisseau de commandement',json_encode($sections[0]));
            self::assertStringNotContainsString('approche silencieuse',json_encode($sections[0]));
        }
    }

    public function testAllInitialRequirementsAreReachableWithinRankCaps():void
    {
        foreach(['buildings','technologies','ships','defenses'] as $group)foreach($this->catalog->all($group) as $base)foreach(GameCatalog::availableTiers($base) as $tier){
            $details=$this->describe($group,$base['slug'],$tier);
            self::assertEmpty(array_filter($details['requirements'],static fn(array $r):bool=>$r['unreachable']),$group.'/'.$base['slug'].'/'.$tier);
            self::assertSame($details['requirements'],$this->describe($group,$base['slug'],$tier,25)['requirements']);
        }
        $blocked=$this->describe('ships','probe','superior')['requirements'];
        self::assertSame([1],array_column($blocked,'required'));
        self::assertSame(['Supérieur'],array_column($blocked,'tier'));
    }

    public function testStorageShowsActualProtectionAndProbeDocumentsMissionConsumption():void
    {
        $section = $this->describe('buildings', 'storage_metal', 'intermediate', 1)['sections'][0];
        self::assertStringContainsString('10 % de la capacité totale', implode(' ', $section['paragraphs']));
        $definition = $this->catalog->getTierForUniverse($this->planet->solarSystem->galaxy->universe, 'buildings', 'storage_metal', 'intermediate');
        $insights = self::getContainer()->get(CatalogueInsights::class);
        $rows = array_column($insights->benefits($definition, 'buildings', 1, $this->planet, [], []), null, 'short_label');
        self::assertEqualsWithDelta(12562.5, $rows['Seuil protégé']['after'] - $rows['Seuil protégé']['before'], .000001);
        $probe=$this->describe('ships','probe');$all=implode(' ',array_merge(...array_column($probe['sections'],'paragraphs')));
        self::assertStringContainsString('Toutes les sondes envoyées en espionnage sont consommées',$all);
        self::assertStringContainsString('sans escorte',$all);
    }
}
