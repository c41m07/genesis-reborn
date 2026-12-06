<?php
declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Combat\AttackStrength;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttackStrengthTest extends TestCase
{
    public static function scores(): iterable
    {
        yield '5:1 exact' => [249_995, 49_999, 100, 50, true];
        yield '5:1 dépassé' => [249_996, 49_999, 100, 50, false];
        yield 'premier point à 10:1' => [500_000, 50_000, 100, 0, true];
        yield '10:1 dépassé' => [500_001, 50_000, 100, 0, false];
        yield 'dernier point protégé' => [5_000_000, 499_999, 100, 50, false];
        yield 'exception militaire stricte' => [5_000_000, 499_999, 101, 51, true];
        yield 'fin du ratio' => [15_000_000, 500_000, 1_000_000, 0, true];
        yield 'exemple 14 M contre 6 M' => [14_000_000, 6_000_000, 1_000_000, 234, true];
    }

    #[DataProvider('scores')]
    public function testLimits(int $attacker, int $defender, int $militaryA, int $militaryD, bool $allowed): void
    {
        self::assertSame($allowed, AttackStrength::allows($attacker, $defender, $militaryA, $militaryD, 5));
    }
}
