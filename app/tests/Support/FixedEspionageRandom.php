<?php

namespace App\Tests\Support;

use App\Service\Fleet\EspionageMissionRandom;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class FixedEspionageRandom extends EspionageMissionRandom
{
    public int $calls = 0;

    public function __construct(private readonly int $seed) {}

    public function forMission(int $fleetId): Randomizer
    {
        ++$this->calls;
        return new Randomizer(new Mt19937($this->seed));
    }
}
