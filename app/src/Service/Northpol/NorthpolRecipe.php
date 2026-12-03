<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use Symfony\Component\DependencyInjection\Attribute\When;

/** Plans volontairement faciles pour exercer le parcours, sans barème de production. */
#[When(env: 'dev')]
#[When(env: 'test')]
final class NorthpolRecipe
{
    /** @return array<int,array{raiders:list<array<string,mixed>>,modifiers:array<string,array<string,int|float>>,rounds:int,seed:int,recharge:float,minimumDamage:float}> */
    public static function plans(): array
    {
        $raider = [
            'slug' => 'raider', 'tier' => 'basic', 'quantity' => 1,
            'hp' => 1, 'shield' => 0, 'base_attack' => 1,
            'precision' => 100, 'tracking' => 500, 'evasion' => 0, 'signature' => 100,
            'shots_min' => 1, 'shots_max' => 1,
        ];

        return array_fill(1, NorthpolSchedule::WAVE_COUNT, [
            'raiders' => [$raider], 'modifiers' => [], 'rounds' => 10,
            'seed' => 37, 'recharge' => 5.0, 'minimumDamage' => 1.0,
        ]);
    }

    /** @return array<int,array{resources:array<string,int>}> */
    public static function packages(): array
    {
        return [
            2 => ['resources' => ['metal' => 80]],
            3 => ['resources' => ['metal' => 120]],
            4 => ['resources' => ['metal' => 180]],
        ];
    }
}
