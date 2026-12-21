<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Universe;
use App\Service\Catalog\GameCatalog;
use App\Service\Combat\TechnologyEffectCalculator;
use App\Service\Fleet\{IntergalacticNavigation, MovementCalculator};
use App\Service\Queue\OperationCalculator;
use PHPUnit\Framework\TestCase;

final class ResearchBalanceTest extends TestCase
{
    private function catalog(): GameCatalog
    {
        return new GameCatalog(dirname(__DIR__, 2).'/config/game');
    }

    public function testEveryResearchHasExactlyOneProfile(): void
    {
        $catalog = $this->catalog();
        $families = array_merge(...array_column($catalog->rules()['research_balance_profiles'], 'families'));
        self::assertCount(count(array_unique($families)), $families);
        self::assertEqualsCanonicalizing(array_keys($catalog->all('technologies')), $families);
    }

    public function testIntergalacticNavigationPreservesThePrerequisiteValueAndUsesItsOwnRecipe(): void
    {
        $catalog = $this->catalog();
        $calculator = new OperationCalculator($catalog);
        $universe = new Universe();
        $universe->slug = 'research-test';
        $universe->name = 'Recherche';
        foreach ([5, 6] as $requiredLevel) {
            $universe->gameSettings = ['catalog_overrides' => ['technologies' => [
                'intergalactic_navigation' => ['tier_unlock_requirements' => ['basic' => ['technologies' => [
                    ['slug' => 'vector_propulsion', 'tier' => 'superior', 'level' => $requiredLevel],
                ]]]],
            ]]];
            $config = $catalog->forUniverse($universe);
            $nav = $catalog->getTierForUniverse($universe, 'technologies', 'intergalactic_navigation', 'basic');
            $engine = $catalog->getTierForUniverse($universe, 'technologies', 'vector_propulsion', 'superior');
            $materials = $catalog->costs($engine, $requiredLevel, 1, 'technologies', $config['catalog']);
            self::assertNotSame($catalog->costs($engine, $requiredLevel - 1, 1, 'technologies', $config['catalog']), $materials);
            $navigationMaterials = $catalog->costs($nav, 1, 1, 'technologies', $config['catalog']);
            $value = \App\Service\Balance\CostDistributionCandidate::value(...);
            self::assertSame($value($materials), $value($navigationMaterials));
            self::assertNotSame($materials, $navigationMaterials);
            self::assertGreaterThan(0, $navigationMaterials['antimatter']);
            if ($requiredLevel === 5) {
                self::assertSame(['metal' => 44425, 'nano' => 33319, 'antimatter' => 11106, 'hydrogen' => 55535], $navigationMaterials);
            }
            $quote = $calculator->calculate($nav, 'technologies', 1, 1, [], $config);
            self::assertSame($navigationMaterials + ['electricity' => 72000], $quote['costs']);
            self::assertSame(43200, $quote['duration']);
            self::assertSame($quote['costs'], $calculator->calculateQueuePlan($nav, 'technologies', 1, 1, [], $config, [])['costs']);
        }
    }

    public function testNavigationUsesMajorResearchGrowthEvenWithALegacyLevelOverride(): void
    {
        $catalog = $this->catalog();
        $calculator = new OperationCalculator($catalog);
        $world = new Universe();
        $world->slug = 'omega-1';
        foreach ([1, 10] as $oldCap) {
            $world->gameSettings['catalog_overrides']['technologies'][Universe::NAVIGATION]['max_level'] = $oldCap;
            $nav = $catalog->getTierForUniverse($world, 'technologies', Universe::NAVIGATION, 'basic');
            self::assertSame(5, $nav['max_level']);
        }
        foreach ([2 => 58321, 78733, 106289, 143490] as $level => $seconds) {
            $plan = $calculator->calculateQueuePlan($nav, 'technologies', $level, 1, [], $catalog->forUniverse($world), []);
            self::assertSame($seconds, $plan['duration']);
            self::assertSame(100 * (int) ceil($seconds / 60), $plan['costs']['electricity']);
            $cost = $plan['costs'];
            $value = 2 * $cost['metal'] + 4 * $cost['nano'] + 8 * $cost['antimatter'] + $cost['hydrogen'];
            self::assertSame((int) ceil(366509 * 1.35 ** ($level - 1)), $value);
        }
    }

    public function testLinearGainsGrowWithRankWithoutIncreasingOrdinaryCaps(): void
    {
        $catalog = $this->catalog();
        $definition = $catalog->get('technologies', 'modular_cargo_bays');
        self::assertEqualsWithDelta(0.002, $catalog->technologyBonus($definition, ['basic' => 1], .25), 1e-9);
        self::assertEqualsWithDelta(0.0032, $catalog->technologyBonus($definition, ['intermediate' => 1], .25), 1e-9);
        self::assertEqualsWithDelta(0.0048, $catalog->technologyBonus($definition, ['superior' => 1], .25), 1e-9);
        self::assertSame(.25, $catalog->technologyBonus($definition, ['basic' => 500, 'intermediate' => 25, 'superior' => 25], .25));
    }

    public function testCryoCapAndTravelReductionAreSharedAcrossOrdinaryAndCrossingRoutes(): void
    {
        $catalog = $this->catalog();
        $universe = new Universe();
        $universe->slug = 'research-test';
        $universe->name = 'Recherche';
        $effect = new TechnologyEffectCalculator($catalog);
        $ship = $catalog->withTier($catalog->get('ships', 'transport'), 'basic') + ['quantity' => 1];
        $tech = $catalog->get('technologies', 'cryogenic_reserves');
        foreach ([[25, 0, 0, .15, .0], [25, 25, 0, .50, .10], [25, 25, 10, .90, .26], [25, 25, 25, 1.50, .50]] as [$b, $i, $s, $capacity, $reduction]) {
            $levels = ['basic' => $b, 'intermediate' => $i, 'superior' => $s];
            self::assertEqualsWithDelta($capacity, $catalog->technologyBonus($tech, $levels, 1.50), 1e-9);
            self::assertEqualsWithDelta($reduction, $catalog->travelFuelResearchReduction($tech, $levels), 1e-9);
        }
        $boosted = $effect->applyToShips([$ship], ['cryogenic_reserves' => ['basic' => 25, 'intermediate' => 25, 'superior' => 25]], $universe);
        self::assertSame(40000.0, $boosted[0]['fuel_capacity']);
        self::assertSame($ship['cargo_capacity'], $boosted[0]['cargo_capacity']);
        $movement = new MovementCalculator();
        $plain = $movement->quoteDistances(100, 800, false, [$ship], .5, 1, 'proportional', 3);
        $after = $movement->quoteDistances(100, 800, false, $boosted, .5, 1, 'proportional', 3);
        self::assertSame($plain['orbit_fuel'], $after['orbit_fuel']);
        self::assertEqualsWithDelta($plain['one_way_fuel'] / 2, $after['one_way_fuel'], 1e-9);

        $a = [11, 1, 0, 0, 5];
        $b = [22, 2, 0, 0, 5];
        $corridor = ['id' => 84, 'revision' => 2, 'near' => [11, 1, 0, 0, null], 'far' => [22, 2, 0, 0, null], 'distance' => 500.0];
        $navigation = new IntergalacticNavigation();
        $plain = $navigation->quote($a, $b, $corridor, [$ship], 1, 1, 'proportional', 2);
        $after = $navigation->quote($a, $b, $corridor, $boosted, 1, 1, 'proportional', 2);
        self::assertEqualsWithDelta($plain['one_way_fuel'] / 2, $after['one_way_fuel'], 1e-9);
        self::assertSame($plain['seconds'], $after['seconds']);
        self::assertSame($plain['orbit_fuel'], $after['orbit_fuel']);
    }

    public function testLaboratoryStillSpeedsUpTheNewDurations(): void
    {
        $catalog = $this->catalog();
        $tech = $catalog->withTier($catalog->get('technologies', 'cryogenic_reserves'), 'superior');
        $operations = new OperationCalculator($catalog);
        $universe = ['multipliers' => ['research_time' => 1]];
        $lab = ['lab' => ['basic' => 25, 'intermediate' => 25, 'superior' => 25]];
        $plain = $operations->calculate($tech, 'technologies', 10, 1, [], $universe);
        $fast = $operations->calculate($tech, 'technologies', 10, 1, $lab, $universe);
        self::assertSame(2593, $fast['duration']);
        self::assertGreaterThan($fast['duration'], $plain['duration']);
        foreach (array_keys(GameCatalog::MATERIAL_WEIGHTS) as $material) {
            self::assertSame($plain['costs'][$material], $fast['costs'][$material]);
        }
    }
}
