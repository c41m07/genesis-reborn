<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Northpol\NorthpolOutcome;
use PHPUnit\Framework\TestCase;

final class NorthpolOutcomeTest extends TestCase
{
    public function testFinalWaveCountsLikeAnyOtherAndDefeatStillCountsForThePlayer(): void
    {
        $outcome = new NorthpolOutcome();
        $waves = array_fill(1, 12, true);
        $waves[2] = $waves[4] = $waves[6] = false;

        self::assertSame(2, $outcome->rewardTier($waves, [2, 4]));
        self::assertSame(3, $outcome->rewardTier($waves, [2, 4, 6]));
        self::assertSame(4, $outcome->rewardTier($waves, [2, 4, 6, 8, 12]));
        $waves[12] = false;
        self::assertNull($outcome->rewardTier($waves, [1, 2, 3, 4]));
    }

    public function testDuplicateUnrecognizedAndMissingContributionsDoNotAwardLoot(): void
    {
        $outcome = new NorthpolOutcome();

        self::assertNull($outcome->rewardTier(array_fill(1, 12, true), []));
        self::assertNull($outcome->rewardTier(array_fill(1, 12, true), [1, 1, 0, 13]));
        self::assertNull($outcome->rewardTier(array_fill(1, 11, true), [1, 2, 3, 4]));
    }
}
