<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\{AdminAuditLog, BoostEvent, GameEvent, Player};
use App\Manager\GameManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class PublishedChallengeEditor
{
    public const MAX_NAME = 120;
    public const MAX_DESCRIPTION = 5000;

    public function __construct(private EntityManagerInterface $em, private GameManager $manager, private ClockInterface $clock) {}

    public function canEdit(BoostEvent $event): bool
    {
        if ((!$this->guided($event) && !str_starts_with($event->eventKey, 'weekly-'))
            || isset($event->configuration['archived_at']) || $event->closedAt !== null) {
            return false;
        }

        return match ($event->status) {
            'scheduled' => $event->startedAt === null
                && ($this->guided($event) ? $event->endsAt !== null && $event->endsAt > $this->clock->now() : $event->endsAt === null),
            'active' => $event->startedAt !== null && $event->endsAt !== null && $event->endsAt > $this->clock->now(),
            default => false,
        };
    }

    public function canExtend(BoostEvent $event): bool
    {
        return $this->guided($event) && $event->format === 'collective' && $event->rewardMode === 'all_contributors'
            && $event->endsAt !== null && $this->canEdit($event);
    }

    public function revision(BoostEvent $event): string
    {
        return hash('sha256', serialize([
            $event->status, $event->startedAt?->getTimestamp(), $event->endsAt?->getTimestamp(),
            $event->configuration['name'] ?? null, $event->configuration['description'] ?? null,
        ]));
    }

    public function edit(Player $actor, BoostEvent $event, string $revision, string $name, string $description, string $end, string $reason, bool $confirmed): bool
    {
        $name = trim($name);
        $description = trim($description);
        $reason = trim($reason);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME || mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new \DomainException('Titre obligatoire (120 caractères maximum), description limitée à 5 000 caractères.');
        }
        if (!$confirmed || $reason === '' || mb_strlen($reason) > 1000) {
            throw new \DomainException('Indiquez le motif (1 000 caractères maximum) et confirmez la modification.');
        }
        $deadline = null;
        if ($end !== '') {
            $format = strlen($end) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
            $deadline = \DateTimeImmutable::createFromFormat('!'.$format, $end, new \DateTimeZone('UTC'));
            if (!$deadline || $deadline->format($format) !== $end) {
                throw new \DomainException('Renseignez une nouvelle échéance valide.');
            }
        }

        $result = $this->manager->transaction(function () use ($actor, $event, $revision, $name, $description, $deadline, $reason): bool|string {
            // Même ordre que l’annulation de défi ou de rotation ; le relais verrouille
            // lui aussi l’univers puis l’occurrence avant de la démarrer ou clôturer.
            $this->manager->lockCurrent($actor);
            if (!in_array('ROLE_ADMIN', $actor->getRoles(), true) || $actor->lockedAt !== null) {
                return 'Droits administrateur requis.';
            }
            $this->manager->lockCurrent($event->universe);
            $this->manager->lockCurrent($event);
            if (!$this->canEdit($event)) {
                return 'Cette occurrence n’est plus modifiable.';
            }

            $previous = $event->configuration;
            $end = $event->endsAt;
            if ($deadline !== null && $deadline != $end
                && (!$this->canExtend($event) || $deadline <= $end
                    || $deadline->getTimestamp() - $event->scheduledAt->getTimestamp() > 2592000
                    || ($event->universe->endsAt !== null && $deadline > $event->universe->endsAt))) {
                return 'La fin ne peut qu’être repoussée, dans la limite de trente jours au total et du calendrier de l’univers.';
            }
            $changed = $description !== ($previous['description'] ?? '');
            if ($name === ($previous['name'] ?? null) && !$changed && ($deadline === null || $deadline == $end)) {
                return false;
            }
            if (!hash_equals($this->revision($event), $revision)) {
                return 'Le défi a changé. Rouvrez sa fiche avant de réessayer.';
            }

            if ($this->guided($event)) {
                $announcement = $this->lockAnnouncement($event);
                // Le texte de publication finit par l’objectif et la récompense annoncée :
                // conserver ce pied généré, sans le faire éditer ni dépendre du modèle actuel.
                $prefix = ($previous['description'] ?? '')."\nDéfi collectif : ";
                if ($announcement === null || !str_starts_with($announcement->description, $prefix)) {
                    return 'L’annonce liée est manquante ou incohérente. Aucune modification n’a été appliquée.';
                }
                $announcement->name = $name;
                $announcement->description = $description."\nDéfi collectif : ".substr($announcement->description, strlen($prefix));
                if ($deadline !== null) {
                    $announcement->endsAt = $deadline;
                }
            }

            $event->configuration['name'] = $name;
            $event->configuration['description'] = $description;
            if ($deadline !== null && $deadline != $end) {
                $event->endsAt = $deadline;
                $event->durationSeconds = $deadline->getTimestamp() - $event->scheduledAt->getTimestamp();
            }

            $log = new AdminAuditLog();
            $log->actor = $actor;
            $log->action = 'boost_event_edited';
            $log->targetType = 'boost_event';
            $log->targetId = $event->id;
            $log->createdAt = $this->clock->now();
            $log->details = [
                'reason' => $reason,
                'previous_name' => $previous['name'] ?? '',
                'name' => $name,
                'description_changed' => $changed,
                'previous_ends_at' => $end?->format(DATE_ATOM),
                'ends_at' => $event->endsAt?->format(DATE_ATOM),
                'universe_id' => $event->universe->id,
            ];
            $this->manager->save($log);

            return true;
        });
        if (is_string($result)) {
            throw new \DomainException($result);
        }

        return $result;
    }

    private function guided(BoostEvent $event): bool
    {
        return (bool) ($event->configuration['guided'] ?? false);
    }

    private function lockAnnouncement(BoostEvent $event): ?GameEvent
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            "SELECT id FROM game_event WHERE universe_id = :universe AND type = 'announcement'
             AND JSON_EXTRACT(parameters, '$.challenge_id') = :challenge LIMIT 2",
            ['universe' => $event->universe->id, 'challenge' => $event->id],
            ['universe' => ParameterType::INTEGER, 'challenge' => ParameterType::INTEGER],
        );
        if (count($ids) !== 1) {
            return null;
        }

        $announcement = $this->em->find(GameEvent::class, (int) $ids[0]);
        if ($announcement === null) {
            return null;
        }
        $this->manager->lockCurrent($announcement);

        return $announcement->universe?->id === $event->universe->id
            && $announcement->type === 'announcement' && $announcement->visibleToPlayers
            && in_array($announcement->status, ['planned', 'active'], true)
            && !isset($announcement->parameters['archived_at'])
            && ($announcement->parameters['challenge_id'] ?? null) === $event->id
            && $announcement->endsAt == $event->endsAt ? $announcement : null;
    }
}
