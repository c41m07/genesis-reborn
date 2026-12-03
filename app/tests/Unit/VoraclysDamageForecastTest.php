<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Catalog\GameCatalog;
use App\Service\Combat\CombatSimulator;
use App\Service\Voraclys\{VoraclysCombat, VoraclysDamageForecast};
use PHPUnit\Framework\TestCase;

final class VoraclysDamageForecastTest extends TestCase
{
    public function testFireBreathRecoveryAndCocoonUseTheTargetObservedAtQuoteTime(): void
    {
        $service = new VoraclysDamageForecast(new GameCatalog(dirname(__DIR__, 2).'/config/game'), new CombatSimulator());
        $at = new \DateTimeImmutable('2026-12-03T12:00:00Z');
        $state = ['phase' => 'resting', 'health' => 80, 'resting_since' => $at->modify('-1 hour')->getTimestamp(),
            'rules' => ['breath_percent' => 100, 'max_health' => 10000, 'cocoon_health' => 1000]];
        $ships = [['slug' => 'fighter', 'quantity' => 10, 'base_attack' => 10, 'precision' => 65, 'tracking' => 0,
            'shots_min' => 1, 'shots_max' => 1, 'costs' => ['metal' => 12]]];
        $estimate = $service->estimate($state, $ships, $at);
        self::assertEquals(8100, $estimate['health']);
        self::assertEquals(150, $estimate['damage']);
        self::assertEqualsWithDelta(100 * 150 / 8100, $estimate['percent'], 0.00001);
        self::assertSame(3, $estimate['rounds']);
        self::assertSame($estimate, $service->estimate($state, $ships, $at));
        $state['rules']['fleet_attacks'] = \App\Service\Voraclys\VoraclysRules::FLEET_ATTACKS;
        $withRetaliations = $service->estimate($state, $ships, $at);
        self::assertEquals(50, $withRetaliations['damage']);
        self::assertSame(1, $withRetaliations['rounds']);
        $state['phase'] = 'cocoon';
        $ships[0]['extra_shot_chances'] = [1];
        $estimate = $service->estimate($state, $ships, $at);
        self::assertEquals(800, $estimate['health']);
        self::assertEquals(800, $estimate['damage']);
        self::assertEquals(100, $estimate['percent']);
        self::assertSame(8, $estimate['rounds']);
        $state['round'] = 9;
        $state['round_due'] = $at->getTimestamp() + 60;
        self::assertEquals(100, $service->estimate($state, $ships, $at)['damage']);
        self::assertSame([2 => 1, 5 => 0], VoraclysCombat::breathAllocation([5 => 1, 2 => 1], 50));
    }

    public function testSmallHitsCanShareTargetsWhileTheBreathConcentratesItsLosses(): void
    {
        $counts = ['fighter' => [1 => 200], 'cruiser' => [2 => 200], 'capital' => [3 => 200]];
        $values = ['fighter' => 100, 'cruiser' => 200, 'capital' => 400];
        foreach ([25, 12] as $hits) {
            $draw = static fn () => new \Random\Randomizer(new \Random\Engine\Mt19937(17));
            $losses = VoraclysCombat::volleyLosses($counts, $values, 10, $hits, $draw());
            self::assertSame(20, array_sum($losses));
            self::assertGreaterThan(1, count(array_filter($losses)));
            self::assertSame($losses, VoraclysCombat::volleyLosses(array_reverse($counts, true), $values, 10, $hits, $draw()));
        }
        self::assertSame([3 => 20], VoraclysCombat::volleyLosses($counts, $values, 10, 1));
    }
}
