<?php

namespace App\Service\Fleet;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class EspionageMissionRandom
{
    public function __construct(#[Autowire('%kernel.secret%')] private readonly string $secret) {}

    /** L'identifiant immuable isole chaque vol. Une reprise après rollback retrouve sa propre série. */
    public function forMission(int $fleetId): Randomizer
    {
        $seed = hash_hmac('sha256', 'espionnage:v1:'.$fleetId, $this->secret, true);
        return new Randomizer(new Xoshiro256StarStar($seed));
    }
}
