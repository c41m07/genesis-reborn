<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\GuildCommandPlan;
use App\Service\Guild\GuildCommandSortieManifest;
use PHPUnit\Framework\TestCase;

final class GuildCommandSortieManifestTest extends TestCase
{
    public function testCommonArrivalAndStableConfirmationForTheExactSelection(): void
    {
        $plan = new GuildCommandPlan(1, 2, 3, 4, 5, 6, 7, new \DateTimeImmutable('@1900000000'));
        $plan->id = 12;
        $berths = [8 => [10, 11, 'berth-a'], 9 => [13, 14, 'berth-b']];
        $routes = [8 => self::route(45, 3.25, 100), 9 => self::route(90, 7.5, 100)];
        $first = GuildCommandSortieManifest::fromLockedRoutes($plan, $routes, $berths, 0.8);
        self::assertSame(90, $first['duration']);
        self::assertSame(10.75, $first['reserved_hall_fuel']);
        self::assertSame(100, $first['routes'][8]['outbound']['navigation']['active']['at']);

        $laterRoutes = [9 => self::route(90, 7.5, 105), 8 => self::route(45, 3.25, 105)];
        $later = GuildCommandSortieManifest::fromLockedRoutes($plan, $laterRoutes, array_reverse($berths, true), 0.8);
        self::assertSame($first['confirmation'], $later['confirmation']);

        $laterRoutes[8]['colony_return']['navigation']['seconds']++;
        self::assertNotSame($first['confirmation'], GuildCommandSortieManifest::fromLockedRoutes($plan, $laterRoutes, $berths, 0.8)['confirmation']);
        $laterRoutes[8]['colony_return']['navigation']['seconds']--;
        $laterRoutes[8]['composition'][0]['quantity']++;
        self::assertNotSame($first['confirmation'], GuildCommandSortieManifest::fromLockedRoutes($plan, $laterRoutes, $berths, 0.8)['confirmation']);
        $berths[8][2] = 'replacement';
        self::assertNotSame($first['confirmation'], GuildCommandSortieManifest::fromLockedRoutes($plan, $routes, $berths, 0.8)['confirmation']);
    }

    private static function route(int $seconds, float $fuel, int $at): array
    {
        $leg = ['navigation' => ['seconds' => $seconds, 'active' => ['at' => $at]]];

        return [
            'outbound' => $leg,
            'hall_return' => $leg,
            'colony_return' => $leg,
            'reserved_hall_fuel' => $fuel,
            'composition' => [['slug' => 'fighter', 'tier' => 'basic', 'quantity' => 2]],
        ];
    }
}
