<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\{Galaxy, NorthpolEdition, NorthpolWave, Planet, SolarSystem, Universe};
use App\Service\Fleet\{FleetNavigation, MovementCalculator};
use App\Service\Northpol\NorthpolRoute;
use PHPUnit\Framework\TestCase;

final class NorthpolRouteTest extends TestCase
{
    public function testTheQuoteCanReachTheEventExactlyAtCutoff(): void
    {
        [$route, $wave, $planet] = $this->scenario();
        $result = $route->quote($wave, $planet, $this->ships(), 1, 1, 'proportional', new \DateTimeImmutable('2026-12-18T12:29:00+01:00'));

        self::assertSame('2026-12-18T11:30:00+00:00', $result['arrival']->format(DATE_ATOM));
        self::assertSame([12, 4, 0, 0, null], $result['navigation']['target']);
        self::assertSame(60, $result['navigation']['seconds']);
        self::assertEquals(10, $result['movement']['total_fuel']);
        self::assertEquals($result['movement']['one_way_fuel'], array_sum(array_column($result['navigation']['legs'], 'fuel')));
    }

    public function testOneSecondLateIsRefused(): void
    {
        [$route, $wave, $planet] = $this->scenario();
        $this->expectExceptionMessage('après le début de la vague');

        $route->quote($wave, $planet, $this->ships(), 1, 1, 'proportional', new \DateTimeImmutable('2026-12-18T11:29:01Z'));
    }

    public function testTheQuoteRejectsAnUnfundableRoundTripCapacity(): void
    {
        [$route, $wave, $planet] = $this->scenario();
        $this->expectExceptionMessage('carburant aller-retour');

        $route->quote($wave, $planet, $this->ships(9), 1, 1, 'proportional', new \DateTimeImmutable('2026-12-18T11:29:00Z'));
    }

    /** @return array{NorthpolRoute, NorthpolWave, Planet} */
    private function scenario(): array
    {
        $world = new Universe();
        $world->id = 1;
        $galaxy = new Galaxy();
        $galaxy->id = 4;
        $galaxy->universe = $world;
        $system = new SolarSystem();
        $system->id = 12;
        $system->galaxy = $galaxy;
        $system->coordX = 0;
        $system->coordY = 0;
        $planet = new Planet();
        $planet->solarSystem = $system;
        $planet->position = 9;
        $start = new \DateTimeImmutable('2026-12-18T11:30:00Z');
        $edition = new NorthpolEdition($world, $start, $start->modify('+6 days'), $start->modify('+7 days'), $system);
        $wave = new NorthpolWave($edition, 1, $start, $start->modify('+10 minutes'));

        return [new NorthpolRoute(new MovementCalculator(), new FleetNavigation()), $wave, $planet];
    }

    private function ships(int $capacity = 10): array
    {
        return [[
            'slug' => 'fighter',
            'tier' => 'basic',
            'quantity' => 1,
            'speed_system' => 600,
            'speed_galaxy' => 600,
            'fuel_travel_system' => 0.5,
            'fuel_travel_galaxy' => 0.6,
            'fuel_orbit' => 0.0,
            'cargo_capacity' => 0,
            'fuel_capacity' => $capacity,
        ]];
    }
}
