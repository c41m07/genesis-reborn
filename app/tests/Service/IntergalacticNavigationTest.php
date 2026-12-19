<?php

namespace App\Tests\Service;

use App\Service\Fleet\{IntergalacticNavigation, MovementCalculator};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IntergalacticNavigationTest extends TestCase
{
    private const A = [11, 1, 0, 0, 5];
    private const B = [22, 2, 0, 0, 5];

    /** Chiffres synthétiques pour la lisibilité des assertions, pas un barème de jeu. */
    private function corridor(): array
    {
        return ['id' => 84, 'revision' => 2, 'near' => [11, 1, 0, 0, null], 'far' => [22, 2, 0, 0, null], 'distance' => 120.0];
    }

    private function ships(): array
    {
        return [
            [
                'slug' => 'transport',
                'tier' => 'basic',
                'quantity' => 2,
                'speed_system' => 3600,
                'speed_galaxy' => 7200,
                'fuel_travel_system' => 1.0,
                'fuel_travel_galaxy' => 2.0,
                'fuel_orbit' => 3.0,
                'cargo_capacity' => 1200,
                'fuel_capacity' => 30,
            ],
        ];
    }

    public function testOnlyCrossingTimeChangesAndOldRoutesKeepTheReference(): void
    {
        $nav = new IntergalacticNavigation();
        $corridor = ['distance' => 205.0] + $this->corridor();
        $quote = fn (array $route, float $time = 1.0) => $nav->quote(self::A, self::B, $route, $this->ships(), 1, $time, 'proportional');
        $reference = $quote($corridor);
        foreach ([1 => 1, 0.75, 0.5625, 0.421875, 0.31640625] as $level => $factor) {
            $route = $corridor + ['navigation_level' => $level];
            $out = $quote($route);
            self::assertSame((int) ceil(100 + 102.5 * $factor), $out['seconds']);
            self::assertSame(60, $quote($route, 0.01)['seconds']);
            foreach (['total_fuel', 'distance', 'freight_capacity'] as $field) {
                self::assertSame($reference[$field], $out[$field]);
            }
            $legs = $out['route']['legs'];
            self::assertEqualsWithDelta(102.5 * $factor / 50, $legs[1]['seconds'] / $legs[0]['seconds'], 1e-10);
            self::assertEqualsWithDelta($out['seconds'], array_sum(array_column($legs, 'seconds')), 1e-10);
            $return = $nav->returnQuote($out['route'], $out['total_fuel'], $out['total_fuel']);
            self::assertSame($out['seconds'], $return['seconds']);
            $recovery = $nav->recoveryQuote($out['route'], self::B, self::A, $this->ships(), 1, 1, 'proportional', 5000, 5000);
            self::assertSame($out['seconds'], $recovery['seconds']);
        }
    }

    public function testSameMapCoordinatesDoNotRemoveTheCrossingAndTheQuoteIsSymmetric(): void
    {
        $navigation = new IntergalacticNavigation();
        $out = $navigation->quote(self::A, self::B, $this->corridor(), $this->ships(), 1, 1, 'proportional', 1);
        $back = $navigation->quote(self::B, self::A, $this->corridor(), $this->ships(), 1, 1, 'proportional', 1);

        self::assertSame(160, $out['seconds']);
        self::assertSame(680.0, $out['one_way_fuel']);
        self::assertSame(6.0, $out['orbit_fuel']);
        self::assertSame(1366.0, $out['total_fuel']);
        self::assertSame(1094.0, $out['freight_capacity']);
        foreach (['seconds', 'one_way_fuel', 'total_fuel', 'freight_capacity'] as $field) {
            self::assertSame($out[$field], $back[$field], $field);
        }
        self::assertSame(['normal', 'crossing', 'normal'], array_column($out['route']['legs'], 'kind'));
        self::assertSame($this->corridor()['near'], $out['route']['legs'][1]['from']);
        self::assertSame($this->corridor()['far'], $out['route']['legs'][1]['to']);
        self::assertSame($this->corridor()['near'], $back['route']['legs'][1]['to']);
        self::assertSame($this->corridor()['far'], $back['route']['legs'][1]['from']);
        self::assertEqualsWithDelta(160.0, array_sum(array_column($out['route']['legs'], 'seconds')), 1e-10);
        self::assertEqualsWithDelta(680.0, array_sum(array_column($out['route']['legs'], 'fuel')), 1e-10);
    }

    public function testCorridorRevisionChangesTheSignatureEvenWhenThePriceDoesNot(): void
    {
        $navigation = new IntergalacticNavigation();
        $corridor = $this->corridor();
        $out = $navigation->quote(self::A, self::B, $corridor, $this->ships(), 1, 1, 'proportional');

        [$corridor['near'], $corridor['far']] = [$corridor['far'], $corridor['near']];
        $same = $navigation->quote(self::A, self::B, $corridor, $this->ships(), 1, 1, 'proportional');
        self::assertSame($out['route_signature'], $same['route_signature']);

        $corridor['revision']++;
        $changed = $navigation->quote(self::A, self::B, $corridor, $this->ships(), 1, 1, 'proportional');
        self::assertSame($out['total_fuel'], $changed['total_fuel']);
        self::assertNotSame($out['route_signature'], $changed['route_signature']);
    }

    public function testBothLocalSpiralsUseTheirOwnSystemsAndOnlyOneMinimumIsApplied(): void
    {
        $navigation = new IntergalacticNavigation();
        $origin = [99, 1, 3, 0, 7];
        $exploration = [88, 2, 3, 0, null];
        $out = $navigation->quote($origin, $exploration, $this->corridor(), $this->ships(), 0.8, 0.01, 'inverse');
        $back = $navigation->quote($exploration, $origin, $this->corridor(), $this->ships(), 0.8, 0.01, 'inverse');

        self::assertSame(60, $out['seconds']);
        self::assertSame(['normal', 'hyperspace', 'crossing', 'hyperspace'], array_column($out['route']['legs'], 'kind'));
        self::assertSame($origin, $out['route']['legs'][0]['from']);
        self::assertSame($exploration, $out['route']['legs'][3]['to']);
        self::assertSame($out['one_way_fuel'], $back['one_way_fuel']);
        self::assertSame($out['seconds'], $back['seconds']);
        self::assertEqualsWithDelta(60.0, array_sum(array_column($out['route']['legs'], 'seconds')), 1e-10);
    }

    public static function recallMoments(): iterable
    {
        yield 'départ immédiat' => [0, 0.0, []];
        yield 'avant la traversée' => [25, 50.0, ['normal']];
        yield 'pendant la traversée' => [80, 340.0, ['crossing', 'normal']];
        yield 'après la traversée' => [125, 610.0, ['normal', 'crossing', 'normal']];
    }

    #[DataProvider('recallMoments')]
    public function testRecallDoesNotRequireAnOpenCorridor(int $elapsed, float $fuel, array $types): void
    {
        $navigation = new IntergalacticNavigation();
        $quote = $navigation->quote(self::A, self::B, $this->corridor(), $this->ships(), 1, 1, 'proportional');
        $snapshot = $navigation->freeze($quote, new \DateTimeImmutable('2026-12-04T12:00:00Z'));
        $restored = json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
        // Aucun état courant d'ouverture, ni nouvelle lecture de la destination.
        $recall = $navigation->recall($restored, $elapsed / $quote['seconds'], $quote['total_fuel'], $quote['total_fuel'] + 2000.0);

        self::assertSame(2, $restored['version']);
        self::assertEqualsWithDelta($fuel, $recall['spent_now'], 1e-10);
        self::assertEqualsWithDelta($fuel, $recall['return_fuel'], 1e-10);
        self::assertEqualsWithDelta(1360.0 - 2 * $fuel, $recall['unused_fuel'], 1e-10);
        self::assertSame(max(1, $elapsed), $recall['seconds']);
        self::assertSame($types, array_column($recall['return_legs'], 'kind'));
        self::assertSame(self::A, $recall['return_target']);
        if ($elapsed === 80) {
            self::assertSame(0.5, $recall['return_legs'][0]['start_fraction']);
            self::assertSame($this->corridor()['far'], $recall['return_legs'][0]['from']);
            self::assertSame($this->corridor()['near'], $recall['return_legs'][0]['to']);
        }
    }

    public function testOrdinaryReturnDoesNotChargeTheOutboundLegAgain(): void
    {
        $navigation = new IntergalacticNavigation();
        $quote = $navigation->quote(self::A, self::B, $this->corridor(), $this->ships(), 1, 1, 'proportional');
        $return = $navigation->returnQuote($quote['route'], 680.0, 9999.0);

        self::assertSame(680.0, $return['return_fuel']);
        self::assertSame(0.0, $return['unused_fuel']);
        self::assertSame(160, $return['seconds']);
        self::assertSame(self::B, $return['return_legs'][0]['from']);
        self::assertSame(self::A, $return['return_legs'][2]['to']);
    }

    public function testLostPortCanReplanAcrossTheOriginalCorridorUsingOnlyReservedFuel(): void
    {
        $navigation = new IntergalacticNavigation();
        $quote = $navigation->quote(self::A, self::B, $this->corridor(), $this->ships(), 1, 1, 'proportional');
        $alternate = [11, 1, 0, 0, 9];
        $return = $navigation->recoveryQuote($quote['route'], self::B, $alternate, $this->ships(), 1, 1, 'proportional', 680.0, 9999.0);
        self::assertSame(600.0, $return['return_fuel']);
        self::assertSame(80.0, $return['unused_fuel']);
        self::assertSame(120, $return['seconds']);
        self::assertSame($alternate, $return['route']['target']);

        $this->expectExceptionMessage('Le fret d’hydrogène n’est pas utilisé.');
        $navigation->recoveryQuote($quote['route'], self::B, $alternate, $this->ships(), 1, 1, 'proportional', 599.0, 9999.0);
    }

    public function testRecallToEitherSideOfTheSameCrossingUsesOnlyTheRemainingFraction(): void
    {
        $navigation = new IntergalacticNavigation();
        $out = $navigation->quote(self::A, self::B, $this->corridor(), $this->ships(), 1, 1, 'proportional');
        $progress = 95 / $out['seconds']; // 50s to the anchor, then 3/4 into the crossing.
        $a = $navigation->recallToPort($out['route'], $progress, [11, 1, 0, 0, 9], $this->ships(), 1, 1, 'proportional', 1360.0, 2000.0);
        $b = $navigation->recallToPort($out['route'], $progress, [22, 2, 0, 0, 9], $this->ships(), 1, 1, 'proportional', 1360.0, 2000.0);

        self::assertEqualsWithDelta(460.0, $a['spent_now'], 1e-10);
        self::assertEqualsWithDelta(460.0, $b['spent_now'], 1e-10);
        self::assertEqualsWithDelta(380.0, $a['return_fuel'], 1e-10);
        self::assertEqualsWithDelta(140.0, $b['return_fuel'], 1e-10);
        self::assertSame(55, $a['seconds']); // Remainder has no second departure minimum.
        self::assertSame(25, $b['seconds']);
        self::assertEqualsWithDelta(0.25, $a['return_legs'][0]['start_fraction'], 1e-10);
        self::assertEqualsWithDelta(0.75, $b['return_legs'][0]['start_fraction'], 1e-10);
        self::assertSame($this->corridor()['near'], $a['return_legs'][0]['to']);
        self::assertSame($this->corridor()['far'], $b['return_legs'][0]['to']);

        $this->expectExceptionMessage('le fret d’hydrogène n’est pas utilisé');
        // 139 available, despite more than enough hydrogen stored as freight.
        $navigation->recallToPort($out['route'], $progress, [22, 2, 0, 0, 9], $this->ships(), 1, 1, 'proportional', 599.0, 99_999.0);
    }

    public function testRecallCanDockAtAnIntermediateSlotWithoutWaitingForLegEnd(): void
    {
        $navigation = new IntergalacticNavigation();
        $out = $navigation->quote(self::A, self::B, $this->corridor(), $this->ships(), 1, 1, 'proportional');
        $target = [11, 1, 0, 0, 8];
        $recall = $navigation->recallToPort($out['route'], 10 / $out['seconds'], $target, $this->ships(), 1, 1, 'proportional', 1360.0, 1360.0);
        self::assertSame(20, $recall['seconds']);
        self::assertEqualsWithDelta(40.0, $recall['return_fuel'], 1e-10);
        self::assertCount(1, $recall['return_legs']);
        self::assertSame(0.6, $recall['return_legs'][0]['end_fraction']);
        self::assertSame($target, $recall['return_target']);
    }

    public function testUnrelatedGalaxyCannotUseFrozenCorridor(): void
    {
        $navigation = new IntergalacticNavigation();
        $quote = $navigation->quote(self::A, self::B, $this->corridor(), $this->ships(), 1, 1, 'proportional');

        $this->expectExceptionMessage('La colonie de repli n’est pas reliée par le trajet accepté.');
        $navigation->recoveryQuote($quote['route'], self::B, [33, 3, 0, 0, 5], $this->ships(), 1, 1, 'proportional', 1000, 1000);
    }

    public function testDurationBeyondPersistenceLimitIsRejectedRatherThanTruncated(): void
    {
        $this->expectExceptionMessage('Durée ou carburant du trajet hors limites.');
        (new IntergalacticNavigation())->quote(
            self::A,
            self::B,
            [...$this->corridor(), 'distance' => 1.0e20],
            $this->ships(),
            1,
            1,
            'proportional',
        );
    }

    public function testCorridorHasNoImplicitDefaultAndV1StillRejectsANewIntergalacticTrip(): void
    {
        $navigation = new IntergalacticNavigation();
        try {
            $navigation->quote(self::A, self::B, [...$this->corridor(), 'distance' => 0.0], $this->ships(), 1, 1, 'proportional');
            self::fail('Un corridor sans paramètre ne doit pas produire de devis.');
        } catch (\DomainException $error) {
            self::assertSame('Traversée intergalactique non configurée.', $error->getMessage());
        }

        $this->expectExceptionMessage('Les voyages inter-galaxies ne sont pas encore définis.');
        (new MovementCalculator())->quote(self::A, self::B, $this->ships(), 1, 1, 'proportional');
    }
}
