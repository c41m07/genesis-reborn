<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{GuildMember, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\{GameRepository, GuildHallRepository};
use App\Service\Colony\ResourceService;
use App\Service\Queue\QueueService;
use Psr\Clock\ClockInterface;

final class GuildProductionCollection
{
    private int $nextScan = 0;
    private int $cursor = 0;

    public function __construct(
        private GuildProductionSharing $sharing,
        private GuildHallAccess $access,
        private GuildHallScheduleProvider $schedules,
        private GuildHallRepository $halls,
        private GameRepository $repository,
        private GameManager $manager,
        private QueueService $queues,
        private ResourceService $resources,
        private ClockInterface $clock,
    ) {}

    public function setPreference(PlayerUniverse $actor, int $guildId, int $hallId, int $memberId, bool $enabled): void
    {
        $this->manager->transaction(function () use ($actor, $guildId, $hallId, $memberId, $enabled) {
            $hall = $this->access->lockPlaced($actor, $guildId, $hallId);
            $member = $this->repository->one(GuildMember::class, ['guild' => $hall->guild, 'playerUniverse' => $actor]);
            if ($member?->id !== $memberId || $this->schedules->schedule() === null) {
                throw new \DomainException('Ce réglage de partage n’est plus disponible.');
            }
            $this->manager->lockCurrent($member);
            if ($member->shareProduction === $enabled) return;
            $now = $this->clock->now();
            if ($member->shareProduction) $this->settle($actor, $now);
            $member->shareProduction = $enabled;
            $member->shareSince = $now;
        });
    }

    /** Le relais règle aussi les empires hors ligne, par petits lots et une transaction par empire. */
    public function tick(): void
    {
        $now = $this->clock->now();
        if ($now->getTimestamp() < $this->nextScan) return;
        $this->nextScan = $now->getTimestamp() + 60;
        if ($this->schedules->schedule() === null) return;
        $ids = $this->halls->sharingEmpiresAfter($this->cursor);
        foreach ($ids as $id) {
            $this->cursor = $id;
            $this->manager->transaction(function () use ($id, $now) {
                $actor = $this->repository->find(PlayerUniverse::class, $id);
                if ($actor === null) return;
                $this->manager->lockCurrent($actor);
                $this->manager->lockCurrent($actor->universe);
                if ($actor->universe->isAccessible($now)) $this->settle($actor, $now);
            });
        }
        if (count($ids) < GuildHallRepository::COLLECTION_BATCH) {
            $this->cursor = 0;
        } else {
            $this->nextScan = $now->getTimestamp() + 1;
        }
    }

    /** L’appelant tient les verrous de participation et d’univers. */
    public function settle(PlayerUniverse $actor, \DateTimeImmutable $now): void
    {
        if ($this->sharing->context($actor) === null) return;
        // Achever les niveaux à leur vraie échéance avant de fixer le nouvel instant des stocks.
        $this->queues->synchronize($actor, $now);
        foreach ($this->repository->planets($actor->universe, $actor) as $planet) {
            $this->manager->lockCurrent($planet);
            if ($planet->owner?->id === $actor->id && $planet->solarSystem->galaxy->universe->id === $actor->universe->id) {
                $this->resources->materialize($planet, $now, true);
            }
        }
    }
}
