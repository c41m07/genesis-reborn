<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{GameEvent, OutboxMessage};
use App\Manager\GameManager;
use App\Message\VoraclysDue;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** La décision de jeu, son prochain jeton et le travail à publier partagent la transaction de l’appelant. */
final readonly class VoraclysSchedule
{
    public function __construct(private GameManager $manager, private ClockInterface $clock) {}

    public function armLocked(GameEvent $event, ?int $deadline, ?int $publishAt = null): void
    {
        // Un rapport ou une livraison peut déjà avoir déclenché un flush Doctrine durant le round.
        // Remplacer la valeur JSON entière détache l’état du dernier instantané de l’UnitOfWork.
        $state = $event->parameters['voraclys'];
        $state['due'] = $deadline;
        $state['token'] = null;
        if ($deadline !== null) {
            $message = new OutboxMessage();
            $message->kind = VoraclysDue::KIND;
            $message->targetId = $event->id;
            $message->dueAt = new \DateTimeImmutable('@'.($publishAt ?? $deadline));
            $state['token'] = $message->token = Uuid::v4()->toRfc4122();
            $this->manager->save($message);
        }
        $event->parameters = array_replace($event->parameters, ['voraclys' => $state]);
    }

    public function nextLocked(GameEvent $event): void
    {
        $state = $event->parameters['voraclys'];
        $deadlines = array_filter([$state['round_due'] ?? null, $state['bite_due'] ?? null, $state['impact_at'] ?? null], 'is_int');
        $this->armLocked($event, $deadlines ? min($deadlines) : null);
    }

    public function postponeBiteLocked(GameEvent $event, int $seconds): void
    {
        $state = &$event->parameters['voraclys'];
        if ($seconds <= 0 || $state['phase'] !== 'siege' || $state['bite'] !== 1 || $state['bite_due'] <= $this->clock->now()->getTimestamp()) {
            throw new \DomainException('La deuxième morsure ne peut plus être retardée.');
        }
        $state['bite_due'] += $seconds;
        $this->nextLocked($event);
    }
}
