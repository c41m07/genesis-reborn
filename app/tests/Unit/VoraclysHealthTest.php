<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Voraclys\VoraclysHealth;
use PHPUnit\Framework\TestCase;

final class VoraclysHealthTest extends TestCase
{
    public function testRecoveryUsesElapsedTimeAndNeverRevivesOrHealsDuringCombat(): void
    {
        $rest = new \DateTimeImmutable('2026-10-25T02:30:00+02:00');
        $oneHourLater = new \DateTimeImmutable('2026-10-25T02:30:00+01:00');
        self::assertSame(41.0, VoraclysHealth::percentageAt(40, $rest, $oneHourLater));
        self::assertSame(40.5, VoraclysHealth::percentageAt(40, $rest, $rest->modify('+30 minutes')));
        self::assertSame(40.0, VoraclysHealth::percentageAt(40, $rest, $rest->modify('-1 minute')));
        self::assertSame(100.0, VoraclysHealth::percentageAt(99.5, $rest, $oneHourLater));
        self::assertSame(40.0, VoraclysHealth::percentageAt(40, null, $oneHourLater));
        self::assertSame(0.0, VoraclysHealth::percentageAt(0, $rest, $oneHourLater));
    }
}
