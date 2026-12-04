<?php

namespace App\Service\Event;

use App\Entity\{AdminAuditLog, GameEvent, Player, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Voraclys\{VoraclysSchedule, VoraclysSorties};
use Psr\Clock\ClockInterface;

final class GameEventService
{
    public const TYPES = ['production_bonus', 'construction_speed', 'research_speed', 'fleet_speed', 'special', 'reward', 'announcement'];
    public const STATUSES = ['draft', 'planned', 'active', 'finished', 'cancelled'];

    public function __construct(private GameRepository $repo, private GameManager $manager, private ClockInterface $clock, ?VoraclysSchedule $voraclys = null)
    {
        $this->voraclys = $voraclys ?? new VoraclysSchedule($manager, $clock);
    }

    private readonly VoraclysSchedule $voraclys;

    public function save(Player $actor, ?int $id, array $data): GameEvent
    {
        $event = $id === null ? new GameEvent() : $this->repo->find(GameEvent::class, $id);
        if (!$event instanceof GameEvent) throw new \DomainException('Événement introuvable.');
        if (!empty($event->parameters['archived_at'])) throw new \DomainException('Cet événement est archivé et conservé en lecture seule.');
        if ($id !== null && !empty($event->parameters['guided_key'])) throw new \DomainException('Un événement guidé publié garde sa définition annoncée. Annulez-le puis préparez un nouvel aperçu pour le remplacer.');
        $previousStatus = $event->status;
        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $type = (string) ($data['type'] ?? '');
        $status = (string) ($data['status'] ?? 'draft');
        $start = $this->date((string) ($data['starts_at'] ?? ''));
        $end = $this->date((string) ($data['ends_at'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) throw new \DomainException('Le nom est obligatoire (120 caractères maximum).');
        if (!in_array($type, self::TYPES, true) || !in_array($status, self::STATUSES, true)) throw new \DomainException('Type ou statut invalide.');
        if ($end <= $start) throw new \DomainException('La date de fin doit être après la date de début.');
        $parameters = $data['parameters'] ?? [];
        if (!is_array($parameters)) throw new \DomainException('Paramètres invalides.');
        unset($parameters['production_history'], $parameters['production_effective_from']);
        if ($type === 'production_bonus' && (!isset($parameters['percentage']) || !is_numeric($parameters['percentage']) || (float) $parameters['percentage'] <= 0 || (float) $parameters['percentage'] > 500)) {
            throw new \DomainException('Le bonus de production doit être compris entre 0 et 500 %.');
        }
        $universeId = (int) ($data['universe_id'] ?? 0);
        $universe = $universeId > 0 ? $this->repo->find(\App\Entity\Universe::class, $universeId) : null;
        if ($universeId > 0 && !$universe instanceof \App\Entity\Universe) throw new \DomainException('Univers introuvable.');
        $event->name = $name;
        $event->description = $description;
        $event->type = $type;
        $event->status = $status;
        $event->startsAt = $start;
        $event->endsAt = $end;
        $event->universe = $universe;
        $event->parameters = $parameters;
        $event->visibleToPlayers = (bool) ($data['visible'] ?? false);
        $this->manager->save($event);
        $this->manager->flush();
        $action = $id === null ? 'game_event_created' : ($previousStatus !== 'active' && $status === 'active' ? 'game_event_activated' : 'game_event_updated');
        $this->audit($actor, $action, $event);
        $this->manager->flush();
        return $event;
    }

    public function cancel(Player $actor, int $id, string $reason = '', bool $confirmed = false): void
    {
        $event = $this->repo->find(GameEvent::class, $id);
        if (!$event instanceof GameEvent) throw new \DomainException('Événement introuvable.');
        $guided = !empty($event->parameters['guided_key']);
        if ($guided || $event->type === 'production_bonus') {
            if ($guided && !$confirmed) {
                throw new \DomainException('Confirmez explicitement l’annulation de cet événement.');
            }
            if (!in_array('ROLE_ADMIN', $actor->getRoles(), true) || $actor->lockedAt) {
                throw new \DomainException('Droits administrateur requis.');
            }
            $reason = trim($reason);
            if ($guided && ($reason === '' || mb_strlen($reason) > 1000)) {
                throw new \DomainException('Motif d’annulation obligatoire, limité à 1 000 caractères.');
            }
            $this->manager->transaction(function () use ($actor, $event, $reason, $guided): void {
                $universes = $event->universe ? [$event->universe] : $this->repo->all(\App\Entity\Universe::class, [], ['id' => 'ASC']);
                foreach ($universes as $universe) {
                    $this->manager->lock($universe);
                }
                $this->manager->lockCurrent($event);
                if ($event->status === 'cancelled') {
                    return;
                }
                $now = $this->clock->now();
                $huntActive = in_array($event->parameters['voraclys']['phase'] ?? '', VoraclysSorties::ACTIVE_PHASES, true);
                if ($guided && $event->endsAt <= $now && !$huntActive) {
                    throw new \DomainException('L’événement est déjà terminé.');
                }
                if ($event->type === 'production_bonus' && in_array($event->status, ['planned', 'active'], true)) {
                    $this->freezeProductionUntil($event, min($now, $event->endsAt));
                }
                $event->status = 'cancelled';
                if ($huntActive) {
                    $this->voraclys->armLocked($event, $now->getTimestamp());
                }
                $this->cancelFollowingVoraclysPatrols($event, $now);
                $this->audit($actor, 'game_event_cancelled', $event, $guided ? ['reason' => $reason] : []);
            });
            return;
        }
        $event->status = 'cancelled';
        $this->audit($actor, 'game_event_cancelled', $event);
        $this->manager->flush();
    }

    /** La même annulation arrête les patrouilles issues de ce siège, sous le verrou d’univers. */
    private function cancelFollowingVoraclysPatrols(GameEvent $event, \DateTimeImmutable $now): void
    {
        if ($event->type !== 'special' || $event->universe === null) {
            return;
        }

        while (true) {
            $id = $event->parameters['voraclys']['next_patrol'] ?? null;
            if (!is_int($id) || $id <= $event->id) {
                return;
            }
            $patrol = $this->repo->find(GameEvent::class, $id);
            if (!$patrol instanceof GameEvent || $patrol->universe?->id !== $event->universe->id) {
                return;
            }

            $this->manager->lockCurrent($patrol);
            $state = $patrol->parameters['voraclys'] ?? [];
            if ($patrol->type !== 'special' || $patrol->universe?->id !== $event->universe->id
                || ($state['previous_siege'] ?? null) !== $event->id || $patrol->endsAt != $event->endsAt) {
                return;
            }
            if (in_array($patrol->status, ['planned', 'active'], true)) {
                $patrol->status = 'cancelled';
                if (in_array($state['phase'] ?? '', VoraclysSorties::ACTIVE_PHASES, true)) {
                    $this->voraclys->armLocked($patrol, $now->getTimestamp());
                }
            }
            $event = $patrol;
        }
    }

    public function deleteDraft(Player $actor, int $id): void
    {
        $event = $this->repo->find(GameEvent::class, $id);
        if (!$event instanceof GameEvent || $event->status !== 'draft') throw new \DomainException('Seul un brouillon peut être supprimé.');
        $this->audit($actor, 'game_event_deleted', $event);
        $this->manager->remove($event);
        $this->manager->flush();
    }

    /** @return GameEvent[] */
    public function visibleFor(PlayerUniverse $membership): array
    {
        return $this->repo->visibleGameEvents($membership, $this->clock->now());
    }

    public function productionMultiplier(\App\Entity\Universe $universe, ?\DateTimeImmutable $at = null): float
    {
        return $this->productionTimeline($universe)->multiplier($at ?? $this->clock->now());
    }

    /** @return list<\DateTimeImmutable> */
    public function productionChangePoints(\App\Entity\Universe $universe, \DateTimeImmutable $after, \DateTimeImmutable $before): array
    {
        return $this->productionTimeline($universe)->changePoints($after, $before);
    }

    public function productionTimeline(\App\Entity\Universe $universe): ProductionTimeline
    {
        $segments = [];
        foreach ($this->repo->all(GameEvent::class, ['type' => 'production_bonus']) as $event) {
            foreach ($this->history($event) as $segment) {
                if ($segment['universe_id'] === null || $segment['universe_id'] === $universe->id) {
                    $segments[] = $segment;
                }
            }
            if (in_array($event->status, ['active', 'planned'], true) && ($event->universe === null || $event->universe->id === $universe->id)) {
                $segments[] = ['from' => $this->productionEffectiveFrom($event), 'until' => $event->endsAt, 'percentage' => (float) ($event->parameters['percentage'] ?? 0)];
            }
        }
        return new ProductionTimeline($segments);
    }

    private function date(string $raw): \DateTimeImmutable
    {
        if (trim($raw) === '') throw new \DomainException('Les dates de début et de fin sont obligatoires.');
        try { return new \DateTimeImmutable($raw, new \DateTimeZone('UTC')); }
        catch (\Throwable) { throw new \DomainException('Date d’événement invalide.'); }
    }

    /** Appelé sous le verrou de l’événement. Les colonies qui n’ont pas encore
     * synchronisé leurs stocks doivent conserver les taux réellement en vigueur. */
    public function freezeProductionUntil(GameEvent $event, \DateTimeImmutable $until): void
    {
        $from = $this->productionEffectiveFrom($event);
        if ($until <= $from) {
            return;
        }
        $event->parameters['production_history'][] = [
            'from' => $from->format(DATE_ATOM),
            'until' => $until->format(DATE_ATOM),
            'percentage' => (float) $event->parameters['percentage'],
            'universe_id' => $event->universe?->id,
        ];
    }

    private function productionEffectiveFrom(GameEvent $event): \DateTimeImmutable
    {
        $boundary = $event->parameters['production_effective_from'] ?? null;

        return is_int($boundary) ? max($event->startsAt, new \DateTimeImmutable('@'.$boundary)) : $event->startsAt;
    }

    private function history(GameEvent $event): array
    {
        // Les segments figés pendant un bonus en cours cessent à la frontière
        // production_effective_from ; le taux actuel ne couvre que la suite.
        // Les anciens historiques d’annulation restent lisibles tels quels.
        if ($event->status !== 'cancelled' && !isset($event->parameters['production_effective_from'])) {
            return [];
        }
        $segments=[];
        foreach ($event->parameters['production_history'] ?? [] as $row) {
            try {
                $from=new \DateTimeImmutable($row['from']);$until=new \DateTimeImmutable($row['until']);$percentage=(float)$row['percentage'];
                if ($until>$from && is_finite($percentage) && $percentage>0 && $percentage<=500) $segments[]=['from'=>$from,'until'=>$until,'percentage'=>$percentage,'universe_id'=>isset($row['universe_id'])?(int)$row['universe_id']:null];
            } catch (\Throwable) { continue; }
        }
        return $segments;
    }

    private function audit(Player $actor, string $action, GameEvent $event, array $details = []): void
    {
        $log = new AdminAuditLog(); $log->actor = $actor; $log->action = $action; $log->targetType = 'game_event';
        $log->targetId = $event->id ?? 0; $log->details = ['name' => $event->name, 'status' => $event->status]+$details; $log->createdAt = $this->clock->now();
        $this->manager->save($log);
    }
}
