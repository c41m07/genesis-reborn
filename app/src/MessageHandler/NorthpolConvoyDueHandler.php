<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\NorthpolConvoyDue;
use App\Service\Northpol\NorthpolConvoyWork;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class NorthpolConvoyDueHandler
{
    public function __construct(private NorthpolConvoyWork $work) {}

    public function __invoke(NorthpolConvoyDue $message): void
    {
        $this->work->process($message);
    }
}
