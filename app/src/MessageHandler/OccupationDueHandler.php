<?php
namespace App\MessageHandler;

use App\Message\OccupationDue;
use App\Service\Combat\{OccupationCaptureService,OccupationScheduler};
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class OccupationDueHandler
{
    public function __construct(private OccupationCaptureService $captures,private OccupationScheduler $scheduler) {}

    public function __invoke(OccupationDue $message): void
    {
        if(!$this->scheduler->enabledForOccupation($message->occupationId)) return;
        $this->captures->captureIfEnabled($message->occupationId, $message->dispatchToken);
    }
}
