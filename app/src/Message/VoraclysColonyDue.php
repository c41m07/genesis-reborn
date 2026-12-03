<?php

declare(strict_types=1);

namespace App\Message;

final readonly class VoraclysColonyDue
{
    public const string KIND = 'voraclys_colony_due';

    public function __construct(public int $planetId, public string $token) {}
}
