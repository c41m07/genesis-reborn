<?php

declare(strict_types=1);

namespace App\Message;

final readonly class NorthpolConvoyDue
{
    public const string DEPARTURE = 'northpol_convoy_departure';
    public const string DELIVERY = 'northpol_convoy_delivery';

    public function __construct(public int $rewardId, public string $token, public string $phase) {}
}
