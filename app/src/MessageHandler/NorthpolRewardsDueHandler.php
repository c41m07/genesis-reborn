<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\NorthpolRewardsDue;
use App\Service\Northpol\NorthpolRewardsWork;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class NorthpolRewardsDueHandler
{
    public function __construct(private NorthpolRewardsWork $work) {}

    public function __invoke(NorthpolRewardsDue $message): void
    {
        $this->work->process($message);
    }
}
