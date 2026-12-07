<?php
namespace App\MessageHandler;

use App\Message\NativeNpcDue;
use App\Service\Universe\NpcDevelopment;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class NativeNpcDueHandler
{
    public function __construct(private NpcDevelopment $development) {}

    public function __invoke(NativeNpcDue $message): void
    {
        $this->development->advance($message->planetId, $message->token);
    }
}
