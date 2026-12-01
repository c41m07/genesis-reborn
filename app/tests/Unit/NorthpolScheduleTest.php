<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Northpol\NorthpolSchedule;
use PHPUnit\Framework\TestCase;

final class NorthpolScheduleTest extends TestCase
{
    public function testDecemberScheduleStoresTwelveParisWavesAndConvoyInUtc(): void
    {
        $schedule = NorthpolSchedule::startingOn('2026-12-18', 600);

        self::assertSame(range(1, 12), array_keys($schedule->waves));
        self::assertSame([
            '18 11:30', '18 19:30', '19 11:30', '19 19:30', '20 11:30', '20 19:30',
            '21 11:30', '21 19:30', '22 11:30', '22 19:30', '23 11:30', '23 19:30',
        ], array_map(static fn (\DateTimeImmutable $at): string => $at->format('d H:i'), array_values($schedule->waves)));
        self::assertSame('2026-12-24T08:00:00+00:00', $schedule->dispatchAt->format(DATE_ATOM));
        self::assertSame('2026-12-24T23:00:00+00:00', $schedule->deliveryAt->format(DATE_ATOM));
    }

    public function testCustomEditionAcrossDaylightSavingKeepsParisHours(): void
    {
        $schedule = NorthpolSchedule::startingOn(
            '2026-03-26',
            600,
            new \DateTimeImmutable('2026-04-04T10:00:00+02:00'),
            new \DateTimeImmutable('2026-04-05T00:00:00+02:00'),
        );

        self::assertSame('2026-03-28T11:30:00+00:00', $schedule->waves[5]->format(DATE_ATOM));
        self::assertSame('2026-03-29T10:30:00+00:00', $schedule->waves[7]->format(DATE_ATOM));
        self::assertSame('2026-04-04T08:00:00+00:00', $schedule->dispatchAt->format(DATE_ATOM));
        self::assertSame('2026-04-04T22:00:00+00:00', $schedule->deliveryAt->format(DATE_ATOM));
    }

    public function testInvalidCivilDateIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-02-30', 600);
    }

    public function testDispatchAtTheLastWaveIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-12-18', 600, new \DateTimeImmutable('2026-12-23T19:30:00Z'));
    }

    public function testDispatchDuringTheLastCombatIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-12-18', 600, new \DateTimeImmutable('2026-12-23T19:31:00Z'));
    }

    public function testDispatchAtTheLastRoundOfTheConfiguredWindowIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-12-18', 900, new \DateTimeImmutable('2026-12-23T19:45:00Z'));
    }

    public function testDispatchImmediatelyAfterLastRoundIsAccepted(): void
    {
        $departure = new \DateTimeImmutable('2026-12-23T19:45:01Z');
        $schedule = NorthpolSchedule::startingOn('2026-12-18', 900, $departure);

        self::assertSame($departure->getTimestamp(), $schedule->dispatchAt->getTimestamp());
    }

    public function testEmptyCombatWindowIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-12-18', 0);
    }

    public function testDeliveryAtTheDepartureIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $sameInstant = new \DateTimeImmutable('2026-12-24T08:00:00Z');
        NorthpolSchedule::startingOn('2026-12-18', 600, $sameInstant, $sameInstant);
    }
}
