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

    public function testOrbitReservesFuelForTheWholeStayAndEnforcesItsLimit(): void
    {
        [$route, $wave, $planet] = $this->scenario();
        $now = $wave->startsAt->modify('-1 minute');
        $ships = $this->ships(200);
        $ships[0]['fuel_orbit'] = 1;
        $quote = $route->quote($wave, $planet, $ships, 1, 1, 'proportional', $now, orbitHours: 168);
        self::assertEquals(178, $quote['movement']['total_fuel']);
        self::assertEquals($wave->startsAt->modify('+168 hours'), $quote['orbitEnd']);
        $this->expectExceptionMessage('168 heures');
        $route->quote($wave, $planet, $ships, 1, 1, 'proportional', $now, orbitHours: 169);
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

    public function testTheSameFleetCanBarelyReachTheNextWaveAfterAnEqualDurationReturn(): void
    {
        [$route, $first, $planet] = $this->scenario();
        $next = new NorthpolWave($first->edition, 2, $first->startsAt->modify('+2 hours'), $first->endsAt->modify('+2 hours'));
        $oneWay = 55 * 60;
        $returnedAt = $first->endsAt->modify('+'.$oneWay.' seconds');
        $exact = $route->quote($next, $planet, $this->ships(), 1, 55, 'proportional', $returnedAt);
        self::assertSame($oneWay, $exact['movement']['seconds']);
        self::assertEquals($next->startsAt, $exact['arrival']);
        self::assertEquals($returnedAt, $exact['latestDeparture']);

        $slowerReturn = $first->endsAt->modify('+1 hour');
        $missed = $route->quote($next, $planet, $this->ships(), 1, 60, 'proportional', $slowerReturn, enforceCutoff: false);
        self::assertEquals($next->startsAt->modify('+10 minutes'), $missed['arrival']);
        $this->expectExceptionMessage('après le début de la vague');
        $route->quote($next, $planet, $this->ships(), 1, 60, 'proportional', $slowerReturn);
    }

    public function testASlowerUnitMovesTheLatestDepartureEarlierOnADistantRoute(): void
    {
        [$route, $wave, $planet] = $this->scenario();
        $departingSystem = clone $planet->solarSystem;
        $departingSystem->id = 32;
        $departingSystem->coordX = 12;
        $departingSystem->coordY = 9;
        $planet->solarSystem = $departingSystem;
        $fast = $this->ships(100000);
        $heavy = array_replace($fast[0], ['slug' => 'capital', 'speed_system' => 80, 'speed_galaxy' => 300]);
        $now = $wave->startsAt->modify('-2 days');
        $light = $route->quote($wave, $planet, $fast, 1, 1, 'proportional', $now);
        $mixed = $route->quote($wave, $planet, [...$fast, $heavy], 1, 1, 'proportional', $now);
        self::assertGreaterThan(0, $light['movement']['hyper_distance']);
        self::assertGreaterThan($light['movement']['seconds'], $mixed['movement']['seconds']);
        self::assertLessThan($light['latestDeparture'], $mixed['latestDeparture']);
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
