<?php
namespace App\Service\Universe;

use App\Entity\{Planet, OutboxMessage};
use App\Manager\GameManager;
use App\Message\NativeNpcDue;
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class NpcDevelopmentScheduler
{
    private int $nextScan = 0;

    public function __construct(private GameRepository $repo, private GameManager $manager, private ClockInterface $clock) {}

    /** Seul l’amorçage passe par le relais. Les opérations suivantes sont réveillées par le worker. */
    public function bootstrap(): void
    {
        $now = $this->clock->now();
        if ($this->nextScan > $now->getTimestamp()) return;
        $ids = $this->repo->unstartedNativeNpcs($now);
        $this->nextScan = $now->getTimestamp() + ($ids === [] ? 60 : 1);
        foreach ($ids as $id) {
            $this->manager->transaction(function () use ($id, $now) {
                $planet = $this->repo->find(Planet::class, $id);
                if ($planet === null) return;
                $this->manager->lockCurrent($planet);
                if ($planet->npcPlanet && $planet->owner === null && $planet->npcNextActionAt === null) {
                    $this->schedule($planet, $now);
                }
            });
        }
    }

    public function schedule(Planet $planet, \DateTimeImmutable $at): void
    {
        $at = $at->setTimezone(new \DateTimeZone('UTC'));
        $planet->npcNextActionAt = $at;
        $message = new OutboxMessage();
        $message->kind = NativeNpcDue::KIND;
        $message->targetId = $planet->id;
        $message->token = Uuid::v4()->toRfc4122();
        $message->dueAt = $at;
        $planet->npcDevelopment['token'] = $message->token;
        $this->manager->save($message);
    }
}
