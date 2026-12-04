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
        self::assertSame(10, $estimate['lost']);
        self::assertSame(0, $estimate['survivors']);
        self::assertSame([['label' => 'fighter', 'tier' => 'basic', 'engaged' => 10, 'lost' => 10, 'survivors' => 0]], $estimate['loss_details']);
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
        self::assertSame(0, $estimate['lost']);
        self::assertSame(10, $estimate['survivors']);
        self::assertSame([], $estimate['loss_details']);
        $state['round'] = 9;
        $state['round_due'] = $at->getTimestamp() + 60;
        self::assertEquals(100, $service->estimate($state, $ships, $at)['damage']);
        self::assertSame([2 => 1, 5 => 0], VoraclysCombat::breathAllocation([5 => 1, 2 => 1], 50));
    }

    public function testLossesAreSplitByRankAndInterceptionWithoutRoundsLosesNothing(): void
    {
        $service = new VoraclysDamageForecast(new GameCatalog(dirname(__DIR__, 2).'/config/game'), new CombatSimulator());
        $at = new \DateTimeImmutable('2026-12-03T12:00:00Z');
        $state = ['phase' => 'pursuit', 'health' => 100, 'impact_at' => $at->getTimestamp() + 361,
            'rules' => ['breath_percent' => 20, 'max_health' => 10000000]];
        $fighter = ['slug' => 'fighter', 'base_attack' => 10, 'precision' => 65, 'tracking' => 0,
            'shots_min' => 1, 'shots_max' => 1, 'costs' => ['metal' => 12]];
        $ships = [
            $fighter + ['label' => 'Chasseur', 'tier' => 'intermediate', 'quantity' => 10],
            $fighter + ['label' => 'Chasseur orbital', 'tier' => 'superior', 'quantity' => 20],
        ];
        $estimate = $service->estimate($state, $ships, $at, interception: true, travelSeconds: 180);
        self::assertSame(3, $estimate['rounds']);
        self::assertEqualsWithDelta(810, $estimate['damage'], 0.00001);
        self::assertSame(6, $estimate['lost']);
        self::assertSame(24, $estimate['survivors']);
        self::assertSame([2, 4], array_column($estimate['loss_details'], 'lost'));
        self::assertSame(['intermediate', 'superior'], array_column($estimate['loss_details'], 'tier'));

        $estimate = $service->estimate($state, $ships, $at, interception: true, travelSeconds: 320);
        self::assertSame(0, $estimate['rounds']);
        self::assertSame(0, $estimate['lost']);
        self::assertSame(30, $estimate['survivors']);
        self::assertSame([], $estimate['loss_details']);
    }

    public function testSeriesUsesTenIndependentTrialsWithConsistentReports(): void
    {
        $service = new VoraclysDamageForecast(new GameCatalog(dirname(__DIR__, 2).'/config/game'), new CombatSimulator());
        $at = new \DateTimeImmutable('2026-12-03T12:00:00Z');
        $state = ['phase' => 'pursuit', 'health' => 100, 'impact_at' => $at->getTimestamp() + 361,
            'rules' => ['breath_percent' => 20, 'max_health' => 810]];
        $fighter = ['slug' => 'fighter', 'base_attack' => 10, 'precision' => 65, 'tracking' => 0,
            'shots_min' => 1, 'shots_max' => 1, 'costs' => ['metal' => 12]];
        $ships = [
            $fighter + ['label' => 'Chasseur', 'tier' => 'intermediate', 'quantity' => 10],
            $fighter + ['label' => 'Chasseur orbital', 'tier' => 'superior', 'quantity' => 20],
        ];
        $series = $service->series($state, $ships, $at, interception: true, travelSeconds: 180);
        self::assertSame($series, $service->series($state, $ships, $at, interception: true, travelSeconds: 180));
        self::assertSame(range(1, 10), array_column($series['trials'], 'number'));
        self::assertSame(10, array_sum($series['outcomes']));
        self::assertGreaterThan(0, $series['outcomes']['victory']);
        self::assertGreaterThan(0, $series['outcomes']['survived']);
        self::assertEquals(10 * $series['outcomes']['victory'], $series['win_percent']);
        foreach ($series['trials'] as $trial) {
            self::assertSame(30, $trial['lost'] + $trial['survivors']);
            self::assertSame($trial['lost'], array_sum(array_column($trial['units'], 'lost')));
            self::assertSame($trial['lost'], array_sum(array_column($trial['round_history'], 'lost')));
            self::assertLessThanOrEqual(3, $trial['rounds']);
            self::assertLessThanOrEqual(810, $trial['damage']);
            if ($trial['outcome'] === 'victory') {
                self::assertEquals(810, $trial['damage']);
                self::assertNull($trial['round_history'][array_key_last($trial['round_history'])]['retaliation']);
            }
        }

        // Pas de projection d'une perte sur un trajet sans round disponible.
        $noContact = $service->series($state, $ships, $at, interception: true, travelSeconds: 320);
        self::assertSame(10, $noContact['outcomes']['no_contact']);
        self::assertEquals(0, $noContact['win_percent']);
        self::assertSame(0, $noContact['max_lost']);

        // Le même devis accepte un million d’unités sans journal par tir.
        $state['rules']['max_health'] = 1_000_000_000;
        $large = $service->series($state, [$fighter + ['quantity' => 1_000_000]], $at, interception: true, travelSeconds: 180);
        foreach ($large['trials'] as $trial) {
            self::assertSame(1_000_000, $trial['lost'] + $trial['survivors']);
            self::assertCount(1, $trial['units']);
            self::assertLessThanOrEqual(3, count($trial['round_history']));
        }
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
