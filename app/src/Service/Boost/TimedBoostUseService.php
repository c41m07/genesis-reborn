<?php

declare(strict_types=1);

namespace App\Service\Boost;

use App\Entity\PlayerBoost;
use App\Entity\PlayerUniverse;
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Colony\ActionGuard;
use App\Service\Player\VacationCalendar;
use App\Service\Queue\QueueService;
use Psr\Clock\ClockInterface;

/** Active un objet d’inventaire identifié, sans consommer un ancien boost de file. */
final readonly class TimedBoostUseService
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repo,
        private ActionGuard $guard,
        private VacationCalendar $vacations,
        private ClockInterface $clock,
        private BoostGrantService $grants,
        private TimedBoostEffects $effects,
        private QueueService $queues,
    ) {}

    public function replacementPreview(PlayerUniverse $membership, int $id): array
    {
        $item = $this->repo->find(PlayerBoost::class, $id);
        if (!$item instanceof PlayerBoost || $item->playerUniverse->id !== $membership->id
            || $item->kind !== TimedBoostEffects::KIND || $item->status !== 'available') {
            throw new \DomainException('Bonus indisponible.');
        }
        $active = $this->effects->activeBonus($membership) ?? throw new \DomainException('Aucun bonus actif à remplacer.');
        return ['currentBonus' => $active, 'next' => TimedBoostEffects::definition($item->payload['effect']), 'id' => $id,
            'remaining' => $active['ends_at']->getTimestamp() - $active['server_now']->getTimestamp()];
    }

    public function activate(PlayerUniverse $membership, int $id, string $requestKey, ?int $replaceId = null): bool
    {
        return $this->manager->transaction(function () use ($membership, $id, $requestKey, $replaceId): bool {
            $this->guard->lockMembership($membership, currentReads: true);
            $this->vacations->assertCanManageQueues($membership);
            if (!$this->guard->receipt($membership, $requestKey)) {
                return false;
            }
            $item = $this->repo->find(PlayerBoost::class, $id);
            if (!$item instanceof PlayerBoost || $item->playerUniverse->id !== $membership->id || $item->kind !== TimedBoostEffects::KIND) {
                throw new \DomainException('Boost temporaire introuvable dans cet univers.');
            }
            $this->manager->lockCurrent($item);
            $now = $this->clock->now();
            if ($item->status !== 'available') {
                throw new \DomainException('Ce boost n’est plus disponible.');
            }
            $effect = (string) ($item->payload['effect'] ?? '');
            TimedBoostEffects::definition($effect);
            // Le verrou d’empire lie la confirmation au bonus que le joueur a vu.
            $active = $this->effects->windows($membership, $now, $now)[0] ?? null;
            if ($active?->id !== $replaceId) {
                throw new \DomainException('Le bonus actif a changé. Vérifiez le remplacement dans votre inventaire.');
            }
            $changesQueue = $effect === TimedBoostEffects::QUEUE_SPEED || $active?->operationType === TimedBoostEffects::QUEUE_SPEED;
            if ($changesQueue) {
                $this->queues->synchronize($membership, $now);
            }
            if ($active !== null) {
                $active->payload['replaced_at'] = $now->getTimestamp();
            }
            $item->status = 'used';
            $item->usedAt = $now;
            $item->operationType = $effect;
            $this->manager->flush();
            if ($changesQueue) {
                $until = $effect === TimedBoostEffects::QUEUE_SPEED ? TimedBoostEffects::endsAt($item) : null;
                $this->queues->activateTemporaryThroughputLocked($membership, $now, $until);
            }
            $this->grants->promoteOldestPendingLocked($membership);
            $this->manager->flush();

            return true;
        });
    }
}
