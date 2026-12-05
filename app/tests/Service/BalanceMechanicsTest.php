<?php
namespace App\Tests\Service;

use App\Entity\Universe;
use App\Service\Catalog\GameCatalog;
use App\Service\Combat\TechnologyEffectCalculator;
use App\Service\Queue\OperationCalculator;
use PHPUnit\Framework\TestCase;

final class BalanceMechanicsTest extends TestCase
{
    // Références : ln(1 + 2 × investissement pondéré) / ln(3), poids 1/1,25/1,5625.
    // Plafonds communs aux trois rangs ; profils de combat R14 et coûts du catalogue courant.
    private function catalog(): GameCatalog
    {
        return new GameCatalog(dirname(__DIR__, 2) . '/config/game');
    }

    private function universe(): Universe
    {
        $universe = new Universe();
        $universe->slug = 'omega-1';
        $universe->name = 'Omega';

        return $universe;
    }

    public function testSelectedCombatResearchChangesShipStatistics(): void
    {
        $catalog = $this->catalog();
        $universe = $this->universe();
        $fighter = $catalog->getForUniverse($universe, 'ships', 'fighter');
        $result = (new TechnologyEffectCalculator($catalog))->applyToShips(
            [$fighter],
            ['target_acquisition' => 5, 'weapon_calibration' => 3, 'shield_harmonics' => 5, 'weapons_engineering' => 5, 'vector_propulsion' => 5],
            $universe,
        )[0];

        self::assertEqualsWithDelta(75.82595236, $result['tracking'], 0.000001);
        self::assertEqualsWithDelta(55.36924866, $result['precision'], 0.000001);
        self::assertEqualsWithDelta(50.91772484, $result['shield'], 0.000001);
        self::assertEqualsWithDelta(24.44050792, $result['base_attack'], 0.000001);
        self::assertEqualsWithDelta(154.78988352, $result['speed_system'], 0.000001);
    }

    public function testWeaponDamageAtCompletedResearchTiers(): void
    {
        $catalog = $this->catalog();
        $universe = $this->universe();
        $fighter = $catalog->getForUniverse($universe, 'ships', 'fighter');
        $calculator = new TechnologyEffectCalculator($catalog);

        // Dégâts réellement appliqués au chasseur pour chaque palier annoncé au joueur.
        foreach ([
            [[0, 0, 0], 0.0],
            [[25, 0, 0], 7.98],
            [[25, 25, 0], 16.00],
            [[25, 25, 25], 25.0],
        ] as [$levels, $expectedPercent]) {
            $research = ['weapons_engineering' => array_combine(GameCatalog::TIERS, $levels)];
            $ship = $calculator->applyToShips([$fighter], $research, $universe)[0];
            $percent = 100 * ($ship['base_attack'] / $fighter['base_attack'] - 1);
            self::assertEqualsWithDelta($expectedPercent, $percent, 0.005);
        }
    }

    public function testSelectedShipyardAndFabricationResearchAffectQueuePlan(): void
    {
        $catalog = $this->catalog();
        $universe = $catalog->forUniverse($this->universe());
        $fighter = $universe['catalog']['ships']['fighter'];
        $plan = (new OperationCalculator($catalog))->calculate(
            $fighter,
            'ships',
            1,
            1,
            ['shipyard' => 10],
            $universe,
            ['naval_engineering' => 5],
        );

        self::assertSame(156, $plan['duration']);
        self::assertSame(['metal'=>1398,'nano'=>758,'antimatter'=>0,'hydrogen'=>0,'electricity'=>300],$plan['costs']);
    }

    public function testTierCostProfilesContainOnlyNonnegativeMaterials(): void
    {
        $catalog = $this->catalog();
        foreach (['buildings', 'technologies', 'ships', 'defenses'] as $group) {
            foreach ($catalog->all($group) as $definition) {
                foreach (GameCatalog::availableTiers($definition) as $tier) {
                    $costs = $catalog->costs($catalog->withTier($definition, $tier));
                    self::assertSame(['metal', 'nano', 'antimatter', 'hydrogen'], array_keys($costs));
                    foreach ($costs as $amount) {
                        self::assertGreaterThanOrEqual(0, $amount);
                    }
                }
            }
        }
    }

    public function testTierCostProfilesScaleTheReferenceBudget(): void
    {
        $catalog=$this->catalog();$fighter=$catalog->get('ships','fighter');$expected=[
            'basic'=>['metal'=>1440,'nano'=>780,'antimatter'=>0,'hydrogen'=>0],
            'intermediate'=>['metal'=>1726,'nano'=>600,'antimatter'=>75,'hydrogen'=>1052],
            'superior'=>['metal'=>1970,'nano'=>797,'antimatter'=>129,'hydrogen'=>1220],
        ];
        foreach($expected as $tier=>$costs)self::assertSame($costs,$catalog->costs($catalog->withTier($fighter,$tier)));
    }

    public function testTierCostsRoundEachResourceUpWithoutCreatingZeroCosts(): void
    {
        $catalog=$this->catalog();self::assertSame(['metal'=>1,'nano'=>0,'antimatter'=>0,'hydrogen'=>0],$catalog->costs(['_tier'=>'intermediate','costs'=>['metal'=>0.1,'energy'=>0]]));
    }

    public function testHigherShipRanksImproveCombatStatsAndPreserveTheBaseShotRange(): void
    {
        $catalog=$this->catalog();$universe=$this->universe();$intermediate=$catalog->getTierForUniverse($universe,'ships','fighter','intermediate');$superior=$catalog->getTierForUniverse($universe,'ships','fighter','superior');
        self::assertSame(225,$intermediate['hp']);self::assertSame(75,$intermediate['shield']);self::assertSame(36,$intermediate['base_attack']);self::assertSame(20,$intermediate['signature']);self::assertSame(55,$intermediate['precision']);self::assertSame(75,$intermediate['tracking']);self::assertSame(60,$intermediate['evasion']);
        self::assertSame(338,$superior['hp']);self::assertSame(113,$superior['shield']);self::assertSame(54,$superior['base_attack']);self::assertSame(20,$superior['signature']);self::assertSame(55,$superior['precision']);self::assertSame(75,$superior['tracking']);self::assertSame(60,$superior['evasion']);
        foreach([$intermediate,$superior] as $unit){self::assertSame(2,$unit['shots_min']);self::assertSame(3,$unit['shots_max']);self::assertArrayNotHasKey('extra_shot_chances',$unit);}
    }

    public function testRanksShareDiminishingBonusesAndOneExtraShotChance(): void
    {
        $catalog=$this->catalog();$universe=$this->universe();$fighter=$catalog->getForUniverse($universe,'ships','fighter');
        $result=(new TechnologyEffectCalculator($catalog))->applyToShips([$fighter],['weapon_calibration'=>['basic'=>10,'intermediate'=>5,'superior'=>5],'rapid_fire_cycle'=>['basic'=>25,'intermediate'=>25,'superior'=>25]],$universe)[0];
        self::assertEqualsWithDelta(57.96429821,$result['precision'],0.000001);
        self::assertSame([0.5],$result['extra_shot_chances']);
    }

    public function testTierDurationsScaleWithoutChangingResearchLevelGrowth(): void
    {
        $catalog = $this->catalog();
        $universe = $catalog->forUniverse($this->universe());
        $calculator = new OperationCalculator($catalog);
        $operations = [
            ['buildings', 'mine_metal'],
            ['technologies', 'vector_propulsion'],
            ['ships', 'fighter'],
        ];
        $factors = ['intermediate' => 1.25, 'superior' => 1.5625];

        foreach ($operations as [$group, $slug]) {
            $definition = $universe['catalog'][$group][$slug];
            $basic = $calculator->calculate(
                $catalog->withTier($definition, 'basic'),
                $group,
                1,
                1,
                [],
                $universe,
            )['duration'];

            foreach ($factors as $tier => $factor) {
                $duration = $calculator->calculate(
                    $catalog->withTier($definition, $tier),
                    $group,
                    1,
                    1,
                    [],
                    $universe,
                )['duration'];
                self::assertSame((int) ceil($basic * $factor), $duration, $group.'/'.$slug.' '.$tier);
            }
        }

        $research = $universe['catalog']['technologies']['vector_propulsion'];
        self::assertSame(2700, $calculator->calculate($catalog->withTier($research, 'basic'), 'technologies', 1, 1, [], $universe)['duration']);
        self::assertSame(3375, $calculator->calculate($catalog->withTier($research, 'intermediate'), 'technologies', 1, 1, [], $universe)['duration']);
        self::assertSame(4219, $calculator->calculate($catalog->withTier($research, 'superior'), 'technologies', 1, 1, [], $universe)['duration']);
    }

    public function testTechnologyRankUnlocksRequireOnlyTheRequestedRank(): void
    {
        $catalog=$this->catalog();$checker=new \App\Service\Requirement\RequirementChecker($catalog);$definition=$catalog->get('technologies','vector_propulsion');$rankedTech=['engineering_foundations'=>['basic'=>4,'intermediate'=>10],'naval_engineering'=>['basic'=>5]];$rankedBuildings=['lab'=>['basic'=>4,'intermediate'=>10]];
        self::assertNotEmpty($checker->check($checker->forTier($definition,'intermediate'),$rankedBuildings,$rankedTech));
        $rankedTech['naval_engineering']['intermediate']=3;$rankedTech['vector_propulsion']['basic']=5;self::assertSame([],$checker->check($checker->forTier($definition,'intermediate'),$rankedBuildings,$rankedTech));
        self::assertNotEmpty($checker->check($checker->forTier($definition,'superior'),$rankedBuildings,$rankedTech));
        self::assertSame([],$checker->check($checker->forTier($definition,'superior'),['lab'=>['superior'=>4]],['naval_engineering'=>['superior'=>3],'vector_propulsion'=>['intermediate'=>5]]));
    }

    public function testOnlyTheFirstTwoStorageRanksHaveALevelCap(): void
    {
        $catalog = $this->catalog();
        $caps = ['basic' => 5, 'intermediate' => 5, 'superior' => null];

        foreach ($catalog->all('buildings') as $building) {
            if (!isset($building['production_resource']) && !isset($building['storage_resource'])) {
                continue;
            }
            foreach ($caps as $tier => $cap) {
                $definition = $catalog->withTier($building, $tier);
                $expected = isset($building['storage_resource']) ? $cap : null;
                $profile = $building['slug'].'/'.$tier;
                if ($expected === null) {
                    self::assertArrayNotHasKey('max_level', $definition, $profile);
                } else {
                    self::assertSame($expected, $definition['max_level'], $profile);
                }
            }
        }
    }

    public function testLaboratoryLevelOneAppliesTheSharedDiminishingResearchTimeReduction(): void
    {
        $catalog = $this->catalog();
        $universe = $catalog->forUniverse($this->universe());
        $research = $universe['catalog']['technologies']['colonial_expansion'];
        $plan = (new OperationCalculator($catalog))->calculate($research, 'technologies', 1, 1, ['lab' => 1], $universe);

        self::assertSame(28385, $plan['duration']);
    }

    public function testResearchNamesAreDistinctAndEveryCombatShipHasOneSpecialistTurret(): void
    {
        $catalog = $this->catalog();
        $researchLabels = array_column($catalog->all('technologies'), 'label');
        self::assertCount(count(array_unique($researchLabels)), $researchLabels, 'Les libellés de recherche doivent être distincts.');

        $expected = [
            'ground_turret_anti_light' => ['interceptor','fighter','heavy_fighter','stealth_fighter'],
            'ground_turret_anti_escort' => ['corvette','frigate','destroyer'],
            'ground_turret_anti_heavy' => ['cruiser','battleship'],
            'ground_turret_anti_capital' => ['capital'],
        ];
        $defenses = $catalog->all('defenses');
        $combat = $catalog->get('combat_modifiers', 'modifiers');
        self::assertCount(4, $defenses);
        self::assertSame([], array_diff(array_keys($expected), array_keys($defenses)));
        foreach ($expected as $slug => $ships) {
            self::assertSame($ships, $defenses[$slug]['countered_ships']);
            self::assertContains($defenses[$slug]['weapon_type'], ['laser','plasma']);
            foreach ($ships as $ship) self::assertSame(1.3, $combat[$slug][$ship]);
        }
    }


    public function testFirstResearchLevelChangesOperationDurationCostsAndShipStats(): void
    {
        $catalog = $this->catalog();
        $universe = $catalog->forUniverse($this->universe());
        $calculator = new OperationCalculator($catalog);

        $building = $universe['catalog']['buildings']['mine_metal'];
        $baseBuild = $calculator->calculate($building, 'buildings', 1, 1, [], $universe);
        $fasterBuild = $calculator->calculate($building, 'buildings', 1, 1, [], $universe, ['engineering_foundations' => ['basic' => 1]]);
        self::assertSame((int) ceil($baseBuild['duration'] * .99), $fasterBuild['duration']);

        $baseBuildingCosts = $baseBuild['costs'];
        $discountedBuildingCosts = $calculator->calculate($building, 'buildings', 1, 1, [], $universe, ['nanomaterial_synthesis' => ['basic' => 1]])['costs'];
        self::assertLessThan(array_sum($baseBuildingCosts), array_sum($discountedBuildingCosts));

        $ship = $universe['catalog']['ships']['fighter'];
        $baseShipCosts = $calculator->calculate($ship, 'ships', 1, 1, [], $universe)['costs'];
        $discountedShipCosts = $calculator->calculate($ship, 'ships', 1, 1, [], $universe, ['naval_engineering' => ['basic' => 1]])['costs'];
        self::assertLessThan(array_sum($baseShipCosts), array_sum($discountedShipCosts));

        $fighter = $catalog->getForUniverse($this->universe(), 'ships', 'fighter');
        $improved = (new TechnologyEffectCalculator($catalog))->applyToShips([$fighter], ['weapon_calibration' => ['basic' => 1]], $this->universe())[0];
        self::assertEqualsWithDelta(55.12511114, $improved['precision'], .000001);
    }

}
