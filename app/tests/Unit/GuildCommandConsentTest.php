<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\{Fleet, GuildCommandConsent, GuildCommandPlan, GuildHallConvoy, Planet, PlayerUniverse};
use App\Service\Guild\GuildCommandBerth;
use PHPUnit\Framework\TestCase;

final class GuildCommandConsentTest extends TestCase
{
    public function testOnlyTheExistingPrivateBerthMatchesAndOnlyItsOwnerCanWithdraw(): void
    {
        $now = new \DateTimeImmutable('@1900000000');
        $plan = new GuildCommandPlan(1, 2, 3, 4, 5, 6, 7, $now);
        $consent = new GuildCommandConsent($plan, 8, 9, 10, 'active', $now);
        $fleet = new Fleet();
        $fleet->id = 8;
        $fleet->playerUniverse = new PlayerUniverse();
        $fleet->playerUniverse->id = 9;
        $fleet->homePlanet = new Planet();
        $fleet->homePlanet->id = 10;
        $fleet->status = GuildCommandBerth::DOCKED;
        $fleet->mission = GuildHallConvoy::MISSION;
        $fleet->dispatchToken = 'old';
        self::assertFalse($consent->matchesBerth($fleet));
        $fleet->dispatchToken = 'active';
        self::assertTrue($consent->matchesBerth($fleet));
        self::assertFalse($consent->withdraw(7, $now));
        self::assertTrue($consent->withdraw(9, $now));
        self::assertFalse($consent->withdraw(9, $now));
        self::assertFalse($consent->matchesBerth($fleet));
    }

    public function testAnOpenedPlanDoesNotAcceptChangesToConsent(): void
    {
        $now = new \DateTimeImmutable('@1900000000');
        $plan = new GuildCommandPlan(1, 2, 3, 4, 5, 6, 7, $now);
        $consent = new GuildCommandConsent($plan, 8, 9, 10, 'active', $now);
        $plan->launchedAt = $now;

        self::assertFalse($consent->withdraw(9, $now));
        $this->expectException(\InvalidArgumentException::class);
        new GuildCommandConsent($plan, 11, 12, 13, 'another', $now);
    }

    public function testFuelCannotBeReservedOrSettledTwice(): void
    {
        $now = new \DateTimeImmutable('@1900000000');
        $plan = new GuildCommandPlan(1, 2, 3, 4, 5, 6, 7, $now);
        $consent = new GuildCommandConsent($plan, 8, 9, 10, 'active', $now);
        $consent->reserveHallFuel(12.75);
        self::assertSame(12.75, $consent->openHallFuelReservation());
        self::assertFalse($consent->withdraw(9, $now));
        try {
            $consent->reserveHallFuel(2.0);
            self::fail('Le reçu ne doit pas être remplacé.');
        } catch (\DomainException) {
            self::assertSame(12.75, $consent->openHallFuelReservation());
        }
        $plan->launchedAt = $now;
        self::assertSame(4.5, $consent->settleHallFuel(8.25, $now));
        self::assertSame(0.0, $consent->openHallFuelReservation());
        $this->expectException(\DomainException::class);
        $consent->settleHallFuel(8.25, $now);
    }

    public function testLaunchSnapshotBelongsToOneNewDispatchOnly(): void
    {
        $now = new \DateTimeImmutable('@1900000000');
        $plan = new GuildCommandPlan(1, 2, 3, 4, 5, 6, 7, $now);
        $consent = new GuildCommandConsent($plan, 8, 9, 10, 'berth', $now);
        $snapshot = ['hall_return' => ['seconds' => 15], 'colony_return' => ['seconds' => 53], 'dock' => ['seconds' => 21]];
        self::assertNull($consent->sortieSnapshotFor('outbound'));
        $consent->reserveHallFuel(12.5);
        $consent->recordSortie('outbound', $snapshot);
        self::assertNull($consent->sortieSnapshotFor('berth'));
        self::assertSame($snapshot, $consent->sortieSnapshotFor('outbound'));
        $this->expectException(\DomainException::class);
        $consent->recordSortie('replacement', $snapshot);
    }

    public function testReturnHasItsOwnTokenAndClosesWithTheSameFuelReceipt(): void
    {
        $now = new \DateTimeImmutable('@1900000000');
        $plan = new GuildCommandPlan(1, 2, 3, 4, 5, 6, 7, $now);
        $consent = new GuildCommandConsent($plan, 8, 9, 10, 'berth', $now);
        $snapshot = ['hall_return' => ['seconds' => 15], 'colony_return' => ['seconds' => 53], 'dock' => ['seconds' => 21]];
        $consent->reserveHallFuel(12.5);
        $consent->recordSortie('outbound', $snapshot);
        $plan->launchedAt = $now;

        foreach ([['other', 'return', 2.75], ['outbound', 'berth', 2.75], ['outbound', 'outbound', 2.75], ['outbound', 'return', 13.0]] as [$outbound, $return, $spent]) {
            try {
                $consent->recordSortieReturn($outbound, $return, false, $spent);
                self::fail('Le reçu doit rejeter ce retour.');
            } catch (\DomainException) {
                self::assertNull($consent->openSortieReturnFor('return'));
            }
        }
        $consent->recordSortieReturn('outbound', 'return', false, 2.75);
        self::assertNull($consent->openSortieReturnFor('outbound'));
        self::assertSame($snapshot + ['return' => ['to_hall' => false, 'spent_outbound' => 2.75]], $consent->openSortieReturnFor('return'));
        try {
            $consent->recordSortieReturn('outbound', 'second-return', true, 3.0);
            self::fail('Un deuxième retour ne doit pas remplacer le premier.');
        } catch (\DomainException) {
            self::assertNull($consent->openSortieReturnFor('second-return'));
        }
        self::assertSame(3.0, $consent->settleHallFuel(9.5, $now));
        self::assertNull($consent->openSortieReturnFor('return'));
    }

    public function testFuelCannotBeSettledWithoutReservationOrWithInvalidAmounts(): void
    {
        $now = new \DateTimeImmutable('@1900000000');
        $plan = new GuildCommandPlan(1, 2, 3, 4, 5, 6, 7, $now);
        $consent = new GuildCommandConsent($plan, 8, 9, 10, 'active', $now);
        try {
            $consent->settleHallFuel(0.0, $now);
            self::fail('Aucun carburant n\'a été réservé.');
        } catch (\DomainException) {
            self::assertSame(0.0, $consent->openHallFuelReservation());
        }
        $consent->reserveHallFuel(1.5);
        foreach ([NAN, INF, -0.5, 1.75] as $invalid) {
            try {
                $consent->settleHallFuel($invalid, $now);
                self::fail('Le montant de règlement est invalide.');
            } catch (\DomainException) {
                self::assertSame(1.5, $consent->openHallFuelReservation());
            }
        }
    }
}
