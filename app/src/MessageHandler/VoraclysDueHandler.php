<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\VoraclysDue;
use App\Service\Voraclys\VoraclysHunt;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class VoraclysDueHandler
{
    public function __construct(private VoraclysHunt $hunt) {}

    public function __invoke(VoraclysDue $message): void
    {
        $this->hunt->advance($message->eventId, $message->token);
    }
}
