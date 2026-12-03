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
            '17 23:30', '18 01:30', '18 03:30', '18 05:30', '18 07:30', '18 09:30',
            '18 11:30', '18 13:30', '18 15:30', '18 17:30', '18 19:30', '18 21:30',
        ], array_map(static fn (\DateTimeImmutable $at): string => $at->format('d H:i'), array_values($schedule->waves)));
        self::assertSame('2026-12-18T21:40:00+00:00', $schedule->dispatchAt->format(DATE_ATOM));
        self::assertSame('2026-12-18T21:40:00+00:00', $schedule->deliveryAt->format(DATE_ATOM));
    }

    public function testCustomEditionAcrossDaylightSavingKeepsParisHours(): void
    {
        $schedule = NorthpolSchedule::startingOn(
            '2026-03-26',
            600,
            new \DateTimeImmutable('2026-04-04T10:00:00+02:00'),
            new \DateTimeImmutable('2026-04-05T00:00:00+02:00'),
        );

        self::assertSame('2026-03-26T07:30:00+00:00', $schedule->waves[5]->format(DATE_ATOM));
        self::assertSame('2026-03-26T11:30:00+00:00', $schedule->waves[7]->format(DATE_ATOM));
        self::assertSame('2026-04-04T08:00:00+00:00', $schedule->dispatchAt->format(DATE_ATOM));
        self::assertSame('2026-04-04T22:00:00+00:00', $schedule->deliveryAt->format(DATE_ATOM));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['2026-03-29'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['2026-10-25'])]
    public function testClockChangeCannotFitTheTwelveCivilSlotsTwoHoursApart(string $day): void
    {
        $this->expectExceptionMessage('changement d’heure');
        NorthpolSchedule::startingOn($day, 600);
    }

    public function testInvalidCivilDateIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-02-30', 600);
    }

    public function testDispatchAtTheLastWaveIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-12-18', 600, new \DateTimeImmutable('2026-12-18T21:30:00Z'));
    }

    public function testDispatchDuringTheLastCombatIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-12-18', 600, new \DateTimeImmutable('2026-12-18T21:31:00Z'));
    }

    public function testDispatchAtTheLastRoundOfTheConfiguredWindowIsImmediatelyDeliverable(): void
    {
        $schedule = NorthpolSchedule::startingOn('2026-12-18', 900);
        self::assertEquals(new \DateTimeImmutable('2026-12-18T21:45:00Z'), $schedule->dispatchAt);
        self::assertEquals($schedule->dispatchAt, $schedule->deliveryAt);
    }

    public function testDispatchImmediatelyAfterLastRoundIsAccepted(): void
    {
        $departure = new \DateTimeImmutable('2026-12-18T21:45:01Z');
        $schedule = NorthpolSchedule::startingOn('2026-12-18', 900, $departure);

        self::assertSame($departure->getTimestamp(), $schedule->dispatchAt->getTimestamp());
    }

    public function testEmptyCombatWindowIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        NorthpolSchedule::startingOn('2026-12-18', 0);
    }

    public function testDeliveryBeforeTheDepartureIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $sameInstant = new \DateTimeImmutable('2026-12-24T08:00:00Z');
        NorthpolSchedule::startingOn('2026-12-18', 600, $sameInstant, $sameInstant->modify('-1 second'));
    }
}
