<?php
namespace App\Tests\Service;

use App\Service\Combat\CombatReportPresenter;
use PHPUnit\Framework\TestCase;

final class CombatReportPresenterTest extends TestCase
{
    public function testOccupationVerdictUsesTheActualCampRatherThanTheDefenderRole(): void
    {
        $snapshot=['participants'=>[
            ['fleet_id'=>10,'player_universe_id'=>7,'role'=>'defender','camp'=>'occupant-7','units'=>[]],
            ['fleet_id'=>20,'player_universe_id'=>8,'role'=>'defender','camp'=>'npc-owner-8','units'=>[]],
        ]];
        $presenter=new CombatReportPresenter();
        $snapshot['occupation_result']=['winner_camp'=>'npc-owner-8','holding_camp'=>null,'outcome'=>'defender_wins'];
        $view=$presenter->present($snapshot,[],7);self::assertTrue($view['viewer_defends']);self::assertSame('loss',$view['viewer_verdict']);
        $snapshot['occupation_result']['winner_camp']='occupant-7';self::assertSame('win',$presenter->present($snapshot,[],7)['viewer_verdict']);
        $snapshot['occupation_result']=['winner_camp'=>null,'holding_camp'=>'occupant-7','outcome'=>'defender_wins'];
        self::assertSame('hold',$presenter->present($snapshot,[],7)['viewer_verdict']);
        unset($snapshot['occupation_result']);self::assertNull($presenter->present($snapshot,[],7)['viewer_verdict']);
    }
    public function testRoundsKeepTiersReinforcementsAndDestructionsSeparate(): void
    {
        $snapshot = ['participants' => [
            ['fleet_id' => 10, 'player_universe_id' => 7, 'role' => 'attacker', 'camp' => 'a', 'units' => [['slug' => 'fighter', 'quantity' => 2, 'tier' => 'intermediate']]],
            ['fleet_id' => 20, 'player_universe_id' => 8, 'role' => 'attacker', 'camp' => 'a', 'arrival_round' => 2, 'units' => [['slug' => 'frigate', 'quantity' => 1]]],
            ['fleet_id' => 30, 'player_universe_id' => 9, 'role' => 'defender', 'camp' => 'defenders', 'units' => [['slug' => 'fighter', 'quantity' => 2]]],
        ], 'losses' => ['30:fighter' => 2, '10:fighter:intermediate' => 1]];
        $a = '10:attacker:fighter:intermediate:1';
        $b = '30:defender:fighter:1';
        $rounds = [
            ['number' => 1, 'shots' => [
                ['attacker' => $a, 'target' => $b, 'hit' => false, 'destroyed' => false],
                ['attacker' => $a, 'target' => $b, 'weapon' => 'anti_light', 'hit' => true, 'destroyed' => true],
                ['attacker' => $b, 'target' => $a, 'hit' => true, 'destroyed' => true],
            ]],
            ['number' => 2, 'shots' => [
                ['attacker' => '20:attacker:frigate:1', 'target' => '30:defender:fighter:2', 'hit' => true, 'destroyed' => true],
            ]],
        ];
        $view = (new CombatReportPresenter())->present($snapshot, $rounds, 7);
        $compactRounds = [
            ['number' => 1, 'groups' => [
                '10:fighter:intermediate' => ['shots' => 2, 'hits' => 1, 'lost' => 1],
                '30:fighter' => ['shots' => 1, 'hits' => 1, 'lost' => 1],
            ]],
            ['number' => 2, 'groups' => [
                '20:frigate' => ['shots' => 1, 'hits' => 1, 'lost' => 0],
                '30:fighter' => ['shots' => 0, 'hits' => 0, 'lost' => 1],
            ]],
        ];
        self::assertSame($view, (new CombatReportPresenter())->present($snapshot, $compactRounds, 7));
        self::assertSame($view, (new CombatReportPresenter())->present($snapshot, [$rounds[0], $compactRounds[1]], 7));
        $first = $view['round_details'][0];
        self::assertCount(1, $first['own']);
        self::assertSame([2, 1, 1, 2, 1, 1, 50.0], array_map(static fn (string $key) => $first['own'][0][$key], ['start', 'round_lost', 'end', 'shots', 'hits', 'misses', 'accuracy']));
        self::assertCount(2, $view['round_details'][1]['own']);
        self::assertSame('Flotte alliée', $view['round_details'][1]['own'][1]['label']);
        self::assertSame(1, $view['round_details'][1]['enemy'][0]['start']);
        self::assertSame(0, $view['round_details'][1]['enemy'][0]['end']);
        self::assertNull($view['round_details'][1]['own'][0]['accuracy']);
        self::assertSame(1, $view['rows'][0]['lost']);
        self::assertSame(['initial' => 3, 'lost' => 1, 'remaining' => 2], $view['totals']['own']);
        self::assertSame(['initial' => 2, 'lost' => 2, 'remaining' => 0], $view['totals']['enemy']);
        self::assertCount(2, $view['rows_by_side']['own']);
        self::assertSame(3, $first['shots_count']);
        self::assertSame(2, $first['lost_count']);
    }

    public function testDefenderSeesOwnDefensesOnLeftAndReconstructionAfterLosses(): void
    {
        $snapshot = ['participants' => [
            ['fleet_id' => 10, 'player_universe_id' => 7, 'role' => 'attacker', 'camp' => 'a', 'units' => [['slug' => 'fighter', 'quantity' => 1]]],
            ['fleet_id' => 20, 'player_universe_id' => 8, 'role' => 'attacker', 'camp' => 'b', 'units' => [['slug' => 'fighter', 'quantity' => 1]]],
        ], 'defenses' => [['id' => 3, 'slug' => 'laser', 'tier' => 'superior', 'quantity' => 10]],
            'losses' => ['planet:3:laser:superior' => 10], 'defense_rebuilt' => ['laser:superior' => 3]];
        $round = ['number' => 1, 'shots' => [
            ['attacker' => 'planet:3:static_defense:laser:superior:1', 'target' => '10:attacker:fighter:1', 'hit' => true, 'destroyed' => false],
        ]];
        $view = (new CombatReportPresenter())->present($snapshot, [$round], 99);
        self::assertCount(1, $view['round_details'][0]['own']);
        self::assertCount(2, $view['round_details'][0]['enemy']);
        self::assertSame(1, $view['round_details'][0]['own'][0]['hits']);
        self::assertSame(3, $view['reconstruction'][0]['rebuilt']);
        self::assertSame(7, $view['reconstruction'][0]['permanent']);
        self::assertSame(['initial' => 10, 'lost' => 10, 'remaining' => 0], $view['totals']['own']);
        $attackerView = (new CombatReportPresenter())->present($snapshot, [$round], 7);
        self::assertCount(1, $attackerView['round_details'][0]['own']);
        self::assertCount(2, $attackerView['round_details'][0]['enemy']);
    }

    public function testPlayerLossesKeepAlliesAndRebuiltDefensesSeparate(): void
    {
        $snapshot = ['participants' => [
            ['fleet_id' => 10, 'player_universe_id' => 7, 'role' => 'attacker', 'camp' => 'a', 'units' => [
                ['slug' => 'fighter', 'quantity' => 2, 'tier' => 'intermediate', 'report_replacement_cost' => ['metal' => 40, 'nano' => 20]],
            ]],
            ['fleet_id' => 20, 'player_universe_id' => 8, 'role' => 'attacker', 'camp' => 'a', 'units' => [
                ['slug' => 'fighter', 'quantity' => 4],
            ]],
            ['fleet_id' => 30, 'player_universe_id' => 9, 'role' => 'defender', 'units' => [
                ['slug' => 'fighter', 'quantity' => 8, 'report_replacement_cost' => ['metal' => 10]],
            ]],
        ], 'defenses' => [
            ['id' => 40, 'slug' => 'laser', 'quantity' => 6, 'report_replacement_cost' => ['metal' => 100]],
        ], 'losses' => ['10:fighter:intermediate' => 1, '20:fighter' => 4, '30:fighter' => 3, 'planet:40:laser' => 5],
            'defense_rebuilt' => ['laser:basic' => 2], 'defense_owner' => 9];

        $presenter = new CombatReportPresenter();
        $attacker = $presenter->present($snapshot, [], 7);
        self::assertSame(['ships' => 1, 'permanent_defenses' => 0, 'replacement' => ['metal' => 40, 'nano' => 20]], $attacker['player_losses']['personal']);
        self::assertSame(['ships' => 3, 'permanent_defenses' => 3, 'replacement' => ['metal' => 330]], $attacker['player_losses']['opponent']);
        self::assertSame(4, $attacker['formations']['attackers']['ship:fighter']['tiers']['basic']['initial']);
        self::assertSame(2, $attacker['formations']['attackers']['ship:fighter']['tiers']['intermediate']['initial']);
        $defender = $presenter->present($snapshot, [], 9);
        self::assertSame($attacker['player_losses']['opponent'], $defender['player_losses']['personal']);
        self::assertNull($defender['player_losses']['opponent']['replacement']);
    }

    public function testHistoricalReportDoesNotInventRoundStatistics(): void
    {
        $snapshot = ['participants' => [['pve_npc' => true, 'planet_id' => 3, 'role' => 'defender', 'units' => [['slug' => 'fighter', 'quantity' => 2]]]], 'losses' => ['npc:3:fighter' => 2]];
        $view = (new CombatReportPresenter())->present($snapshot, [], 7);
        self::assertSame([], $view['round_details']);
        self::assertSame(2, $view['rows'][0]['lost']);
        self::assertSame(['initial' => 2, 'lost' => 2, 'remaining' => 0], $view['totals']['own']);
    }

    public function testLargeReportKeepsTheFullCountsWithoutMaterializingEveryUnit(): void
    {
        $snapshot = [
            'participants' => [],
            'defenses' => [['id' => 9, 'slug' => 'turret', 'quantity' => 500_000]],
            'losses' => ['1:fighter' => 20_000, 'planet:9:turret' => 200],
        ];
        for ($fleetId = 1; $fleetId <= 10; ++$fleetId) {
            $attacks = $fleetId <= 5;
            $snapshot['participants'][] = [
                'fleet_id' => $fleetId,
                'player_universe_id' => $attacks ? 7 : 8,
                'role' => $attacks ? 'attacker' : 'defender',
                'camp' => $attacks ? 'attackers' : 'defenders',
                'units' => [['slug' => 'fighter', 'quantity' => 1_000_000]],
                'arrival_round' => match ($fleetId) { 5 => 2, 10 => 3, default => 1 },
            ];
        }
        $rounds = [['number' => 1, 'groups' => [
            '1:fighter' => ['shots' => 1_000_000, 'hits' => 400_000, 'lost' => 20_000],
            'planet:9:turret' => ['shots' => 500_000, 'hits' => 300_000, 'lost' => 200],
        ]]];

        $view = (new CombatReportPresenter())->present($snapshot, $rounds, 7);

        self::assertSame(5_000_000, $view['totals']['own']['initial']);
        self::assertSame(5_500_000, $view['totals']['enemy']['initial']);
        self::assertSame(1_500_000, $view['round_details'][0]['shots_count']);
        self::assertSame(20_200, $view['round_details'][0]['lost_count']);
        self::assertCount(4, $view['round_details'][0]['own']);
        self::assertCount(5, $view['round_details'][0]['enemy']);
    }

    public function testEmptyHistoricalReportKeepsEmptyCampsAndNoRoundSummary(): void
    {
        $view = (new CombatReportPresenter())->present([], [], 7);
        self::assertSame(['own' => [], 'enemy' => []], $view['rows_by_side']);
        self::assertSame(['initial' => 0, 'lost' => 0, 'remaining' => 0], $view['totals']['own']);
        self::assertSame([], $view['round_details']);
    }
}
