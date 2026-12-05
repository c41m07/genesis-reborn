<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Fleet;
use App\Service\Fleet\IntergalacticMapProjection;
use App\Service\Guild\GuildRelayProjection;
use PHPUnit\Framework\TestCase;

final class IntergalacticMapProjectionTest extends TestCase
{
    public function testCentralGatesArePublicAndOnlyTheOwnerSeesTheCrossing(): void
    {
        $fleet = new Fleet();
        $fleet->status = 'returning';
        $fleet->travelSeconds = 100;
        $fleet->navigation = ['return_legs' => [
            ['kind' => 'crossing', 'seconds' => 40, 'from' => [-2, 2, 0, 0, null], 'to' => [-1, 1, 0, 0, null], 'start_fraction' => .6],
            ['kind' => 'hyperspace', 'seconds' => 60, 'from' => [-1, 1, 0, 0, null], 'to' => [10, 1, 3, 0, null]],
        ]];
        $map = new IntergalacticMapProjection();
        $crossing = $map->project($fleet, null, [], true)['transitRanges'][0];
        self::assertTrue($crossing['centralGates']);
        self::assertSame([2, 1, .6, 1.0], [$crossing['fromGalaxyId'], $crossing['toGalaxyId'], $crossing['fromFraction'], $crossing['toFraction']]);
        self::assertSame([], $map->project($fleet, null, [], false)['mapLegs']);
        $visible = $map->project($fleet, 1, [10 => true], false);
        self::assertSame([], $visible['transitRanges']);
        self::assertSame([-1], array_column($visible['mapLegs'], 'fromSystemId'));
    }

    public function testTheCrossingHasNoMapPointAndDiscoveredLegsStayInTheirOwnGalaxy(): void
    {
        $fleet = new Fleet();
        $fleet->status = 'traveling';
        $fleet->navigation = [
            'version' => 2, 'seconds' => 100,
            'legs' => [
                ['kind' => 'hyperspace', 'seconds' => 25, 'from' => [10, 1, 0, 0, null], 'to' => [11, 1, 3, 0, null]],
                ['kind' => 'crossing', 'seconds' => 50, 'from' => [11, 1, 3, 0, null], 'to' => [12, 2, 0, 0, null]],
                ['kind' => 'normal', 'seconds' => 25, 'from' => [12, 2, 0, 0, null], 'to' => [12, 2, 0, 0, 5]],
            ],
        ];
        $map = new IntergalacticMapProjection();
        self::assertSame(['mapLegs' => [], 'localLegs' => [], 'transitRanges' => []], $map->project($fleet, 1, [10 => true], false));
        $overview = $map->project($fleet, null, [], true);
        self::assertSame([10, 12], array_column($overview['mapLegs'], 'fromSystemId'));
        self::assertSame([['start' => .25, 'end' => .75, 'fromGalaxyId' => 1, 'toGalaxyId' => 2]], $overview['transitRanges']);
        $foreign = $map->project($fleet, null, [12 => true], false);
        self::assertSame([], $foreign['transitRanges']);
        self::assertSame([12], array_column($foreign['mapLegs'], 'fromSystemId'));
        $departure = $map->project($fleet, 1, [], true);
        $arrival = $map->project($fleet, 2, [], true);
        self::assertSame([10], array_column($departure['mapLegs'], 'fromSystemId'));
        self::assertSame([11], array_column($departure['mapLegs'], 'toSystemId'));
        self::assertSame([['start' => .25, 'end' => .75]], $departure['transitRanges']);
        self::assertSame([12], array_column($arrival['mapLegs'], 'fromSystemId'));
        self::assertSame([12], array_column($arrival['mapLegs'], 'toSystemId'));
        self::assertSame([12], array_column($arrival['localLegs'], 'systemId'));
    }

    public function testTheActiveRecallKeepsBothFractionsRatherThanReplayingTheOutboundRoute(): void
    {
        $fleet = new Fleet();
        $fleet->status = 'returning';
        $fleet->travelSeconds = 15;
        $fleet->mission = 'transport';
        $fleet->arrivalAt = new \DateTimeImmutable('@1015');
        $fleet->navigation = [
            'active' => ['status' => 'returning', 'progress' => 0.0, 'at' => 1000],
            'version' => 2, 'seconds' => 100,
            'legs' => [['kind' => 'normal', 'seconds' => 100, 'from' => [12, 2, 0, 0, 5], 'to' => [12, 2, 0, 0, null]]],
            'return_legs' => [['kind' => 'normal', 'seconds' => 15, 'from' => [10, 1, 0, 0, null], 'to' => [10, 1, 0, 0, 3],
                'start_fraction' => .25, 'end_fraction' => .75]],
            'return_target' => [10, 1, 0, 0, 5],
        ];
        $map = new IntergalacticMapProjection();
        self::assertSame([], $map->project($fleet, 2, [], true)['mapLegs']);
        self::assertSame([[
            'systemId' => 10, 'from' => 10, 'to' => 3, 'start' => 0.0, 'end' => 1.0,
            'fromFraction' => .25, 'toFraction' => .75,
        ]], $map->project($fleet, 1, [], true)['localLegs']);
        self::assertNull(GuildRelayProjection::contact($fleet, 12, new \DateTimeImmutable('@1000')));
        $contact = GuildRelayProjection::contact($fleet, 10, new \DateTimeImmutable('@1000'));
        self::assertNotNull($contact);
        self::assertSame(8.25, $contact['from']);
        self::assertSame(4.75, $contact['to']);
    }
}
