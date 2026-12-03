<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolEdition, NorthpolReward, OutboxMessage, Planet, PlayerUniverse};
use App\Manager\GameManager;
use App\Message\NorthpolConvoyDue;
use App\Repository\GameRepository;
use App\Service\Colony\ResourceService;
use App\Service\Boost\BoostGrantService;
use App\Service\Combat\LocalGarrison;
use App\Service\PirateCampaign\PirateRecoveryHangar;
use App\Service\Report\ReportNoticeWriter;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Convoi hors PvP : le droit et l'outbox portent le trajet, sans flotte à intercepter. */
final readonly class NorthpolConvoyWork
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private ResourceService $resources,
        private PirateRecoveryHangar $hangar,
        private LocalGarrison $garrison,
        private ClockInterface $clock,
        private ReportNoticeWriter $notices,
        private BoostGrantService $grants,
    ) {}

    /** Première programmation depuis le worker des droits. */
    public function schedule(NorthpolReward $reward, Planet $target): bool
    {
        if ($reward->id === null || $target->id === null) {
            return false;
        }

        return $this->manager->transaction(function () use ($reward, $target): bool {
            $member = $reward->membership;
            $this->lockContext($member, $target, $reward);
            if ($reward->targetPlanetId !== null || !$member->isPlayerControlled() || !$this->owns($member, $target)
                || $reward->edition->universe->id !== $member->universe->id
                || !$member->universe->isAccessible($this->clock->now())) {
                return false;
            }

            $reward->targetPlanetId = $target->id;
            $this->publish($reward, NorthpolConvoyDue::DEPARTURE, self::storedUtc($reward->edition->dispatchAt));

            return true;
        });
    }

    /** Le convoi immédiat exige de choisir sa colonie avant la création du droit. */
    public function preselectDestination(PlayerUniverse $member, NorthpolEdition $edition, Planet $target): bool
    {
        return $this->manager->transaction(function () use ($member, $edition, $target): bool {
            $this->manager->lockCurrent($member);
            $this->manager->lockCurrent($member->universe);
            $this->manager->lockCurrent($target);
            $this->manager->lockCurrent($edition);
            $now = $this->clock->now();
            if (!$member->isPlayerControlled() || !$this->owns($member, $target) || !$member->universe->isAccessible($now)
                || $edition->universe->id !== $member->universe->id || $edition->publishedAt === null || $edition->publishedAt > $now
                || !$edition->hasDailySchedule() || $now >= $edition->dispatchAt) {
                return false;
            }
            $edition->rewardDestinations[$member->id] = $target->id;

            return true;
        });
    }

    /** Un bénéficiaire peut modifier sa destination avant l'heure nominale de départ. */
    public function chooseDestination(PlayerUniverse $member, int $rewardId, Planet $target): bool
    {
        return $this->changeDelivery($member, $rewardId, $target, recover: false);
    }

    /** Après échéance, seul le bénéficiaire peut réclamer un lot tenu en attente. */
    public function recover(PlayerUniverse $member, int $rewardId, Planet $target): bool
    {
        return $this->changeDelivery($member, $rewardId, $target, recover: true);
    }

    private function changeDelivery(PlayerUniverse $member, int $rewardId, Planet $target, bool $recover): bool
    {
        if ($member->id === null || $target->id === null) {
            return false;
        }

        return $this->manager->transaction(function () use ($member, $rewardId, $target, $recover): bool {
            $reward = $this->repository->find(NorthpolReward::class, $rewardId);
            if (!$reward instanceof NorthpolReward || $reward->membership->id !== $member->id) {
                return false;
            }

            $this->lockContext($member, $target, $reward);
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if ($reward->membership->id !== $member->id || !$member->isPlayerControlled() || !$this->owns($member, $target)
                || $reward->edition->universe->id !== $member->universe->id
                || !$member->universe->isAccessible($now) || $reward->deliveredAt !== null) {
                return false;
            }

            if (!$recover) {
                // Seule la date nominale fait foi, pas le retard du worker.
                $dispatchAt = self::storedUtc($reward->edition->dispatchAt);
                if ($reward->dispatchedAt !== null || $now >= $dispatchAt) {
                    return false;
                }

                $reward->targetPlanetId = $target->id;
                if ($reward->convoyToken === null) {
                    $this->publish($reward, NorthpolConvoyDue::DEPARTURE, $dispatchAt);
                }

                return true;
            }

            if ($now < self::storedUtc($reward->edition->deliveryAt)
                || ($reward->deliveryBlock === null && $reward->targetPlanetId !== null)) {
                return false;
            }
            if (!$this->settle($reward, $member, $target, $now)) {
                return false;
            }
            $reward->targetPlanetId = $target->id;
            $reward->deliveryBlock = null;

            return true;
        });
    }

    public function process(NorthpolConvoyDue $message): void
    {
        $this->manager->transaction(function () use ($message): void {
            $reward = $this->repository->find(NorthpolReward::class, $message->rewardId);
            if (!$reward instanceof NorthpolReward || $reward->targetPlanetId === null) {
                return;
            }

            $member = $reward->membership;
            $target = $message->phase === NorthpolConvoyDue::DELIVERY
                ? $this->repository->find(Planet::class, $reward->targetPlanetId)
                : null;
            $this->lockContext($member, $target, $reward);
            if ($reward->convoyToken === null || !hash_equals($reward->convoyToken, $message->token)
                || $reward->deliveredAt !== null || $reward->deliveryBlock !== null) {
                return;
            }

            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if ($message->phase === NorthpolConvoyDue::DEPARTURE && $reward->dispatchedAt === null
                && $now >= self::storedUtc($reward->edition->dispatchAt)) {
                $reward->dispatchedAt = $now;
                // Une clôture tardive garde les heures nominales ; le relais
                // transmet une échéance déjà passée à sa prochaine passe.
                $this->publish($reward, NorthpolConvoyDue::DELIVERY, self::storedUtc($reward->edition->deliveryAt));

                return;
            }
            if ($message->phase !== NorthpolConvoyDue::DELIVERY || $reward->dispatchedAt === null
                || $now < self::storedUtc($reward->edition->deliveryAt)) {
                return;
            }

            if (!$member->universe->isAccessible($now) || $reward->edition->universe->id !== $member->universe->id
                || !$target instanceof Planet || $target->id !== $reward->targetPlanetId || !$this->owns($member, $target)) {
                $reward->deliveryBlock = 'destination';

                return;
            }

            if (!$this->settle($reward, $member, $target, $now)) {
                // Aucun débordement, délai d'expiration ou déplacement automatique.
                $reward->deliveryBlock = 'cargo';
            }
        });
    }

    private function settle(NorthpolReward $reward, PlayerUniverse $member, Planet $target, \DateTimeImmutable $now): bool
    {
        $ships = $reward->cargo['ships'];
        $boxed = $reward->edition->rewardPackages === NorthpolPirateWaves::REWARD;
        if ($boxed) {
            if ($ships !== [] || !$member->isPlayerControlled()) {
                return false;
            }
            $this->grants->awardNorthpolBoxLocked($member, $reward->id, $reward->cargo['resources']);
        } else {
            $install = fn (): bool => $ships === [] || $this->hangar->install($member, $target, $ships, 0.0);
            $credited = $reward->cargo['resources'] === []
                ? $install()
                : $this->resources->depositTogether($target, $reward->cargo['resources'], $install);
            if (!$credited) {
                return false;
            }
        }

        // La preuve privée est figée dans la transaction du dépôt, y compris
        // pour un lot récupéré ailleurs. Un renommage ne change pas le rapport.
        $reward->deliverySnapshot = [
            'destination' => ['id' => $target->id, 'name' => $target->name, 'coordinates' => $target->coordinates()],
            'cargo' => $reward->cargo,
        ];
        if ($boxed) {
            $reward->deliverySnapshot['boxed'] = true;
        }
        $reward->deliveredAt = $now;
        $this->notices->northpolDelivered($reward);
        if ($ships !== []) {
            $this->manager->flush();
            $this->garrison->enlist($target, $now);
        }

        return true;
    }

    private function lockContext(PlayerUniverse $member, ?Planet $target, NorthpolReward $reward): void
    {
        // Même ordre que les écritures normales sur la colonie ; l'acquittement
        // et les stocks partagent la transaction même si le worker est rejoué.
        $this->manager->lockCurrent($member);
        $this->manager->lockCurrent($member->universe);
        if ($target !== null) {
            $this->manager->lockCurrent($target);
        }
        $this->manager->lockCurrent($reward);
    }

    private function owns(PlayerUniverse $member, Planet $target): bool
    {
        return $target->owner?->id === $member->id
            && $target->solarSystem->galaxy->universe->id === $member->universe->id;
    }

    private function publish(NorthpolReward $reward, string $phase, \DateTimeImmutable $at): void
    {
        $reward->convoyToken = Uuid::v4()->toRfc4122();
        $outbox = new OutboxMessage();
        $outbox->kind = $phase;
        $outbox->targetId = $reward->id;
        $outbox->token = $reward->convoyToken;
        $outbox->dueAt = $at;
        $this->manager->save($outbox);
    }

    private static function storedUtc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
