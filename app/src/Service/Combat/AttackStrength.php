<?php
declare(strict_types=1);

namespace App\Service\Combat;

final class AttackStrength
{
    public const UNRESTRICTED_FROM = 500_000;

    public static function allows(int $attacker, int $defender, int $attackerMilitary, int $defenderMilitary, float $initialRatio): bool
    {
        return $defender >= self::UNRESTRICTED_FROM
            || $attacker <= max(1, $defender) * ($defender < 50_000 ? max(1, $initialRatio) : 10)
            || $defenderMilitary > intdiv($attackerMilitary, 2);
    }
}
