<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\VoraclysColonyDue;
use App\Service\Voraclys\VoraclysColonyEffects;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class VoraclysColonyDueHandler
{
    public function __construct(private VoraclysColonyEffects $effects) {}

    public function __invoke(VoraclysColonyDue $message): void
    {
        $this->effects->process($message->planetId, $message->token);
    }
}
