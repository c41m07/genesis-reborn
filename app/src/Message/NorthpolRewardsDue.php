<?php

declare(strict_types=1);

namespace App\Message;

final readonly class NorthpolRewardsDue
{
    public const string KIND = 'northpol_rewards_due';

    public function __construct(public int $editionId, public string $token) {}
}
