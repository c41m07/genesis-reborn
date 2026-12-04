<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\{AdminAuditLog, GameEvent, Player};
use App\Manager\GameManager;
use App\Service\Voraclys\VoraclysSorties;
use Psr\Clock\ClockInterface;

final readonly class GuidedEventTextEditor
{
    public const MAX_NAME = 120;
    public const MAX_DESCRIPTION = 5000;

    public function __construct(private GameManager $manager, private ClockInterface $clock) {}

    public function canEdit(GameEvent $event): bool
    {
        $now = $this->clock->now();
        if (!$event->visibleToPlayers || empty($event->parameters['guided_key']) || !empty($event->parameters['archived_at'])
            || isset($event->parameters['challenge_id']) || !in_array($event->status, ['planned', 'active'], true)
            || $event->startsAt > $now) {
            return false;
        }

        if (in_array($event->type, ['announcement', 'production_bonus'], true)) {
            return $event->endsAt > $now;
        }

        $phase = $event->parameters['voraclys']['phase'] ?? '';
        if ($event->type !== 'special' || $event->universe === null || !is_string($phase) || !isset(VoraclysSorties::PHASES[$phase])
            || in_array($phase, ['defeated', 'devoured', 'withdrawn'], true)) {
            return false;
        }

        return $event->endsAt > $now || in_array($phase, VoraclysSorties::ACTIVE_PHASES, true);
    }

    /** Le passage d’une phase à l’autre ne périme pas une édition purement textuelle. */
    public function revision(GameEvent $event): string
    {
        return hash('sha256', serialize([$event->name, $event->description]));
    }

    public function edit(Player $actor, GameEvent $event, string $revision, string $name, string $description): bool
    {
        if (!in_array('ROLE_ADMIN', $actor->getRoles(), true) || $actor->lockedAt !== null) {
            throw new \DomainException('Droits administrateur requis.');
        }

        $name = trim($name);
        $description = trim($description);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME || mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new \DomainException('Nom obligatoire (120 caractères maximum), description limitée à 5 000 caractères.');
        }

        $result = $this->manager->transaction(function () use ($actor, $event, $revision, $name, $description): bool|string {
            // Le relais de Voraclys, l’annulation et le retrait verrouillent la même ligne.
            // Reprendre l’objet courant puis écrire seulement les deux champs textuels.
            $this->manager->lockCurrent($event);
            if (!$this->canEdit($event)) {
                return 'Cet événement guidé n’est plus modifiable.';
            }

            $changed = $event->description !== $description;
            if ($event->name === $name && !$changed) {
                return false;
            }
            if (!hash_equals($this->revision($event), $revision)) {
                return 'Le texte a changé depuis l’ouverture de ce formulaire. Consultez le texte publié avant de réessayer.';
            }

            $log = new AdminAuditLog();
            $log->actor = $actor;
            $log->action = 'game_event_updated';
            $log->targetType = 'game_event';
            $log->targetId = $event->id;
            $log->createdAt = $this->clock->now();
            $log->details = ['editorial' => true, 'previous_name' => $event->name, 'name' => $name, 'description_changed' => $changed];
            $event->name = $name;
            $event->description = $description;
            $this->manager->save($log);

            return true;
        });
        if (is_string($result)) {
            throw new \DomainException($result);
        }

        return $result;
    }
}
