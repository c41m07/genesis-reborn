<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Fleet;
use App\Service\Guild\GuildCommandSortieFuel;
use PHPUnit\Framework\TestCase;

final class GuildCommandSortieFuelTest extends TestCase
{
    public function testOnlyThePrivateReserveAndRealFreightRemainAfterTheTrip(): void
    {
        $fleet = new Fleet();
        $fleet->reservedFuel = 27.25;
        $fleet->cargo = ['hydrogen' => 30.25, 'metal' => 15];
        GuildCommandSortieFuel::burnSegment($fleet, 20.0, 7.5, 7.25);
        self::assertSame(19.75, $fleet->reservedFuel);
        self::assertSame(3.0, $fleet->freight()['hydrogen']);
        GuildCommandSortieFuel::burnSegment($fleet, 12.5, 10.0, 7.25);
        GuildCommandSortieFuel::unload($fleet, 2.5, 7.25);
        self::assertSame(7.25, $fleet->reservedFuel);
        self::assertSame(['hydrogen' => 10.25, 'metal' => 15], $fleet->cargo);
    }

    public function testInconsistentOrRepeatedSegmentCannotConsumeThePrivateReserve(): void
    {
        $fleet = new Fleet();
        $fleet->reservedFuel = 17.0;
        $fleet->cargo = ['hydrogen' => 17.0];
        GuildCommandSortieFuel::burnSegment($fleet, 10.0, 8.0, 7.0);
        try {
            GuildCommandSortieFuel::burnSegment($fleet, 10.0, 8.0, 7.0);
            self::fail('Le même segment ne doit pas repasser sur des quantités devenues périmées.');
        } catch (\DomainException) {
            self::assertSame(9.0, $fleet->reservedFuel);
            self::assertSame(9.0, $fleet->cargo['hydrogen']);
        }
        $this->expectException(\DomainException::class);
        GuildCommandSortieFuel::burnSegment($fleet, 2.0, 3.0, 7.0);
    }
}
