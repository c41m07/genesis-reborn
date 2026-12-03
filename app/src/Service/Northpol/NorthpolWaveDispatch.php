<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolWave, OutboxMessage};
use App\Manager\GameManager;
use App\Message\NorthpolWaveDue;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Le verrou de vague protège le jeton et le réveil contre les traitements concurrents. */
final readonly class NorthpolWaveDispatch
{
    public function __construct(private GameManager $manager, private ClockInterface $clock) {}

    public function wakeLocked(NorthpolWave $wave): void
    {
        if ($wave->workToken !== null && $wave->resolvedAt === null && $wave->awaitingArrivals) {
            $wave->awaitingArrivals = false;
            $this->publishLocked($wave, $this->clock->now()->setTimezone(new \DateTimeZone('UTC')));
        }
    }

    public function publishLocked(NorthpolWave $wave, \DateTimeImmutable $dueAt): void
    {
        $wave->workToken = Uuid::v4()->toRfc4122();
        $outbox = new OutboxMessage();
        $outbox->kind = NorthpolWaveDue::KIND;
        $outbox->targetId = $wave->id;
        $outbox->token = $wave->workToken;
        $outbox->dueAt = $dueAt;
        $this->manager->save($outbox);
    }
}
