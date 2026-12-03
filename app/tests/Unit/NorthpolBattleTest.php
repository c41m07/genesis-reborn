<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Combat\{CombatSimulator, CompactCombatEngine};
use App\Service\Northpol\NorthpolBattle;
use PHPUnit\Framework\TestCase;

final class NorthpolBattleTest extends TestCase
{
    public function testActualDamageAddsBothFleetsButNotAnUnarmedTransport(): void
    {
        $scenario = new NorthpolBattle(new CombatSimulator());
        $armed = $this->unit('fighter', 1, 200, 15);
        $unarmed = $this->unit('cargo', 1, 200, 0);
        $fleets = [
            ['fleetId' => 12, 'membershipId' => 2, 'units' => [$armed]],
            ['fleetId' => 48, 'membershipId' => 3, 'units' => [$unarmed]],
            ['fleetId' => 10, 'membershipId' => 2, 'units' => [$armed]],
        ];
        $raiders = [$this->unit('raider', 1, 1000, 5)];
        $result = $scenario->resolve($fleets, $raiders, [], 5, 721, 5.0);

        self::assertTrue($result['victory']);
        $damagingFleets = [];
        $damage = 0.0;
        foreach ($result['battle']['rounds'] as $round) {
            foreach ($round['shots'] as $shot) {
                $owner = explode(':', $shot['attacker'], 2)[0];
                if (in_array($owner, ['10', '12'], true) && $shot['damage'] > 0) {
                    $damagingFleets[$owner] = true;
                    $damage += $shot['damage'];
                }
            }
        }
        self::assertCount(2, $damagingFleets);
        self::assertSame([2 => $damage], $result['damageByMembership']);
        self::assertSame($result, $scenario->resolve(array_reverse($fleets), $raiders, [], 5, 721, 5.0));
    }

    public function testAnUnopposedAttackIsNotAVictoryOrAContribution(): void
    {
        $scenario = new NorthpolBattle(new CombatSimulator());
        $result = $scenario->resolve([], [$this->unit('raider', 1, 30, 2)], [], 5, 7, 5.0);

        self::assertFalse($result['victory']);
        self::assertSame([], $result['damageByMembership']);
    }

    public function testADuplicateFleetCannotFireTwice(): void
    {
        $scenario = new NorthpolBattle(new CombatSimulator());
        $fleet = ['fleetId' => 12, 'membershipId' => 2, 'units' => [$this->unit('fighter', 1, 50, 5)]];
        $this->expectException(\DomainException::class);

        $scenario->resolve([$fleet, $fleet], [$this->unit('raider', 1, 50, 5)], [], 5, 7, 5.0);
    }

    public function testCompactCombatCreditsTheMemberNotTheFleet(): void
    {
        $binary = getenv('NORTHPOL_TEST_COMBAT_ENGINE_BINARY') ?: '/usr/local/bin/genesis-combat-engine';
        if (!is_executable($binary)) {
            self::markTestSkipped('Moteur de combat compact indisponible.');
        }

        $scenario = new NorthpolBattle(new CombatSimulator(new CompactCombatEngine($binary)));
        $result = $scenario->resolve(
            [
                ['fleetId' => 12, 'membershipId' => 2, 'units' => [$this->unit('fighter', 1, 200, 15)]],
                ['fleetId' => 48, 'membershipId' => 3, 'units' => [$this->unit('cargo', 5001, 200, 0)]],
                ['fleetId' => 10, 'membershipId' => 2, 'units' => [$this->unit('fighter', 1, 200, 15)]],
            ],
            [$this->unit('raider', 1, 1000, 5)],
            [],
            5,
            721,
            5.0,
        );

        self::assertTrue($result['victory']);
        $rounds = $result['battle']['rounds'];
        self::assertArrayHasKey('damage_by_score_owner', $rounds[0]);
        $damage = array_sum(array_map(static fn (array $round): float => (float) ($round['damage_by_owner'][10] ?? 0)
            + (float) ($round['damage_by_owner'][12] ?? 0), $rounds));
        self::assertGreaterThan(0.0, $damage);
        self::assertSame([2], array_keys($result['damageByMembership']));
        self::assertEqualsWithDelta($damage, $result['damageByMembership'][2], 1e-8);
    }

    public function testOnlyDestroyedPiratesCountAtTheirFrozenMaterialPrice(): void
    {
        $battle = new NorthpolBattle(new CombatSimulator());
        $pirate = $this->unit('fighter', 8, 200, 15) + ['replacement_cost' => ['metal' => 7, 'nano' => 3]];
        self::assertSame([], $battle->destroyedPirateValue([$pirate], ['25:fighter' => 4]));
        self::assertSame(['metal' => 21, 'nano' => 9], $battle->destroyedPirateValue([$pirate], ['northpol_raiders:fighter' => 3, '25:fighter' => 4]));
    }

    private function unit(string $slug, int $count, int $hp, int $attack): array
    {
        $shots = $attack === 0 ? 0 : 1;

        return [
            'slug' => $slug, 'tier' => 'basic', 'quantity' => $count, 'hp' => $hp, 'shield' => 0,
            'base_attack' => $attack, 'precision' => 100, 'tracking' => 30, 'evasion' => 0,
            'signature' => 30, 'shots_min' => $shots, 'shots_max' => $shots,
        ];
    }
}
