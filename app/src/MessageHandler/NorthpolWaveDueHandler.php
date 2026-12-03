<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\NorthpolWaveDue;
use App\Service\Northpol\NorthpolWaveWork;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class NorthpolWaveDueHandler
{
    public function __construct(private NorthpolWaveWork $work) {}

    public function __invoke(NorthpolWaveDue $message): void
    {
        $this->work->process($message->waveId, $message->token);
    }
}
