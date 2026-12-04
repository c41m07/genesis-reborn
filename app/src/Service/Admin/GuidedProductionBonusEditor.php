<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\{AdminAuditLog, GameEvent, Player};
use App\Manager\GameManager;
use App\Service\Event\GameEventService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class GuidedProductionBonusEditor
{
    public function __construct(
        private GuidedEventTextEditor $guidedEvents,
        private GameEventService $events,
        private GameManager $manager,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {}

    public function canEdit(GameEvent $event): bool
    {
        return $event->type === 'production_bonus' && $this->guidedEvents->canEdit($event);
    }

    public function revision(GameEvent $event): string
    {
        return hash('sha256', serialize([
            $event->endsAt->getTimestamp(),
            $event->parameters['percentage'],
            $event->parameters['production_effective_from'] ?? null,
        ]));
    }

    public function edit(Player $actor, GameEvent $event, string $revision, string $percentage, string $endsAt, string $reason, bool $confirmed): bool
    {
        if (!is_numeric($percentage) || !is_finite((float) $percentage) || (float) $percentage < 0.01 || (float) $percentage > 500) {
            throw new \DomainException('Le bonus doit être compris entre 0,01 et 500 %.');
        }
        $percentage = (float) $percentage;
        $reason = trim($reason);
        $format = strlen($endsAt) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
        $end = \DateTimeImmutable::createFromFormat('!'.$format, $endsAt, new \DateTimeZone('UTC'));
        if (!$end || $end->format($format) !== $endsAt) {
            throw new \DomainException('Renseignez une date et une heure de fin valides.');
        }
        if (!$confirmed || $reason === '' || mb_strlen($reason) > 1000) {
            throw new \DomainException('Indiquez le motif (1 000 caractères maximum) et confirmez la modification.');
        }

        $result = $this->manager->transaction(function () use ($actor, $event, $revision, $percentage, $end, $reason): bool|string {
            // Le retrait verrouille l’acteur avant l’événement. Une lecture partagée
            // garde ses droits stables et reste compatible avec l’audit d’une annulation.
            $this->em->refresh($actor, LockMode::PESSIMISTIC_READ);
            if (!in_array('ROLE_ADMIN', $actor->getRoles(), true) || $actor->lockedAt !== null) {
                return 'Droits administrateur requis.';
            }
            $this->manager->lockCurrent($event);
            if (!$this->canEdit($event)) {
                return 'Ce bonus de production n’est plus modifiable.';
            }

            // Toute la chronologie de la production utilise des secondes entières.
            $effectiveAt = new \DateTimeImmutable('@'.$this->clock->now()->getTimestamp());
            if ($end <= $effectiveAt) {
                return 'La date de fin doit rester à venir.';
            }
            $previousPercentage = (float) $event->parameters['percentage'];
            if ($previousPercentage === $percentage && $event->endsAt == $end) {
                return false;
            }
            if (!hash_equals($this->revision($event), $revision)) {
                return 'Les réglages du bonus ont changé. Rouvrez l’événement avant de réessayer.';
            }
            if ($percentage !== $previousPercentage) {
                $this->events->freezeProductionUntil($event, $effectiveAt);
                $event->parameters['production_effective_from'] = $effectiveAt->getTimestamp();
                $event->parameters['percentage'] = $percentage;
            }

            $log = new AdminAuditLog();
            $log->actor = $actor;
            $log->action = 'game_event_updated';
            $log->targetType = 'game_event';
            $log->targetId = $event->id;
            $log->createdAt = $effectiveAt;
            $log->details = [
                'name' => $event->name,
                'reason' => $reason,
                'previous_percentage' => $previousPercentage,
                'percentage' => $percentage,
                'previous_ends_at' => $event->endsAt->format(DATE_ATOM),
                'ends_at' => $end->format(DATE_ATOM),
            ];
            $event->endsAt = $end;
            $this->manager->save($log);

            return true;
        });
        if (is_string($result)) {
            throw new \DomainException($result);
        }

        return $result;
    }
}
