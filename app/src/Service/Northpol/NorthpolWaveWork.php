<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolWave, OutboxMessage};
use App\Manager\GameManager;
use App\Message\NorthpolWaveDue;
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Planifie la résolution et réveille une vague si une arrivée attendue est traitée. */
final readonly class NorthpolWaveWork
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private NorthpolBattleSnapshot $snapshots,
        private NorthpolWaveResolution $resolution,
        private ClockInterface $clock,
    ) {}

    /** @param list<array<string,mixed>> $raiders @param array<string,array<string,int|float>> $modifiers */
    public function schedule(NorthpolWave $wave, array $raiders, array $modifiers, int $rounds, int $seed, float $recharge, float $minimumDamage): bool
    {
        return $this->manager->transaction(function () use ($wave, $raiders, $modifiers, $rounds, $seed, $recharge, $minimumDamage): bool {
            $this->manager->lockCurrent($wave);
            if ($wave->workToken !== null) {
                return false;
            }
            if ($wave->resolvedAt !== null || $wave->battleInput !== null || $wave->edition->destinationSystem === null
                || $this->clock->now() >= self::storedUtc($wave->startsAt)) {
                throw new \DomainException('Cette vague Northpol ne peut plus être programmée.');
            }

            NorthpolBattleSnapshot::validatePlan($raiders, $rounds, $recharge, $minimumDamage);
            $wave->workPlan = compact('raiders', 'modifiers', 'rounds', 'seed', 'recharge', 'minimumDamage');
            $this->publishLocked($wave, self::storedUtc($wave->endsAt));

            return true;
        });
    }

    public function process(int $waveId, string $token): void
    {
        $wave = $this->repository->find(NorthpolWave::class, $waveId);
        if (!$wave instanceof NorthpolWave) {
            return;
        }

        $ready = $this->manager->transaction(function () use ($wave, $token): bool {
            $this->manager->lockCurrent($wave);
            if ($wave->workToken === null || !hash_equals($wave->workToken, $token)
                || $wave->workPlan === null || $wave->resolvedAt !== null || $this->clock->now() < self::storedUtc($wave->endsAt)) {
                return false;
            }

            // Le marqueur d'attente et la lecture de la composition partagent
            // le verrou de la vague : aucune arrivée ne peut manquer le réveil.
            $ready = $this->snapshots->freeze($wave, ...$wave->workPlan) !== null;
            $wave->awaitingArrivals = !$ready;

            return $ready;
        });
        if ($ready) {
            // Le moteur et les verrous des vaisseaux travaillent hors du
            // verrou ci-dessus. Deux ouvriers peuvent calculer, mais pas payer deux fois.
            $this->resolution->close($wave);
        }
    }

    /** À appeler dans la transaction d'arrivée après l'admission. */
    public function wakeOnArrival(NorthpolWave $wave): void
    {
        $this->manager->transaction(function () use ($wave): void {
            // Le verrou est réentrant : l’admission le conserve déjà dans la
            // transaction qui inscrit la composition et consomme le carburant.
            $this->manager->lockCurrent($wave);
            if ($wave->workToken === null || $wave->resolvedAt !== null || !$wave->awaitingArrivals) {
                return;
            }

            $wave->awaitingArrivals = false;
            $this->publishLocked($wave, $this->clock->now()->setTimezone(new \DateTimeZone('UTC')));
        });
    }

    private function publishLocked(NorthpolWave $wave, \DateTimeImmutable $dueAt): void
    {
        $wave->workToken = Uuid::v4()->toRfc4122();
        $outbox = new OutboxMessage();
        $outbox->kind = NorthpolWaveDue::KIND;
        $outbox->targetId = $wave->id;
        $outbox->token = $wave->workToken;
        $outbox->dueAt = $dueAt;
        $this->manager->save($outbox);
    }

    private static function storedUtc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
