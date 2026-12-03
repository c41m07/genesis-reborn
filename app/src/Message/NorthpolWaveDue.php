<?php

declare(strict_types=1);

namespace App\Message;

final readonly class NorthpolWaveDue
{
    public const string KIND = 'northpol_wave_due';

    public function __construct(public int $waveId, public string $token) {}
}
