<?php

declare(strict_types=1);

namespace App\Message;

final readonly class VoraclysDue
{
    public const string KIND = 'voraclys_due';

    public function __construct(public int $eventId, public string $token) {}
}
