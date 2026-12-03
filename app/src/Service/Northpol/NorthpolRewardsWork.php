<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolEdition, Planet, PlayerUniverse};
use App\Manager\GameManager;
use App\Message\NorthpolRewardsDue;
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Fige le barème de l’édition et prépare les convois après résolution des douze vagues. */
final readonly class NorthpolRewardsWork
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private NorthpolLedger $ledger,
        private NorthpolRewardLedger $rewards,
        private NorthpolConvoyWork $convoys,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<int,array{resources?:array<string,int>,ships?:array<string,array<string,int>>}>|array{mode:string} $packages
     * @param array<int,int> $destinations Colonies explicitement fournies au service, par participation.
     */
    public function configure(NorthpolEdition $edition, array $packages, array $destinations): bool
    {
        if ($edition->id === null) {
            return false;
        }
        foreach ($destinations as $membershipId => $planetId) {
            if (!is_int($membershipId) || $membershipId <= 0 || !is_int($planetId) || $planetId <= 0) {
                throw new \DomainException('Destination Northpol invalide.');
            }
        }

        return $this->manager->transaction(function () use ($edition, $packages, $destinations): bool {
            $this->manager->lockCurrent($edition);
            if ($edition->rewardToken !== null) {
                return false;
            }

            $edition->rewardPackages = $packages === NorthpolPirateWaves::REWARD
                ? NorthpolPirateWaves::REWARD
                : $this->rewards->validatePackages($edition->universe, $packages);
            $edition->rewardDestinations = $destinations;
            $edition->rewardToken = Uuid::v4()->toRfc4122();
            // Autorise la reprise d'une édition entièrement résolue avant que
            // le barème soit fourni, avec les mêmes contrôles qu'à la clôture.
            $this->ledger->wakeRewards($edition);

            return true;
        });
    }

    public function process(NorthpolRewardsDue $message): void
    {
        $edition = $this->repository->find(NorthpolEdition::class, $message->editionId);
        if (!$edition instanceof NorthpolEdition || $edition->rewardToken === null
            || !hash_equals($edition->rewardToken, $message->token) || $edition->rewardPackages === null
            || $edition->rewardsPreparedAt !== null
            || !$this->ledger->survived($edition)) {
            return;
        }

        $afterId = 0;
        while (($ids = $this->ledger->recipientIds($edition, $afterId)) !== []) {
            foreach ($ids as $membershipId) {
                $afterId = $membershipId;
                $member = $this->repository->find(PlayerUniverse::class, $membershipId);
                if (!$member instanceof PlayerUniverse) {
                    continue;
                }

                // Deux transactions volontaires : si le worker s'arrête après
                // réservation, le rejeu retrouve le droit original et programme son convoi.
                $reward = $this->rewards->reserve($edition, $member, $edition->rewardPackages);
                $targetId = $edition->rewardDestinations[$membershipId] ?? null;
                if ($reward === null || $reward->targetPlanetId !== null) {
                    continue;
                }
                // Sans choix explicite, retenir la première colonie possédée
                // par date d'acquisition, pas la dernière ouverte par le joueur.
                $target = $targetId === null
                    ? ($this->repository->planets($member->universe, $member)[0] ?? null)
                    : $this->repository->find(Planet::class, $targetId);
                if ($target instanceof Planet) {
                    $this->convoys->schedule($reward, $target);
                }
                // Une destination absente ou étrangère n'efface pas un droit.
            }
            // Ne pas garder tous les empires en mémoire pendant la distribution.
            $this->manager->clear();
            $edition = $this->repository->find(NorthpolEdition::class, $message->editionId);
            if (!$edition instanceof NorthpolEdition) {
                return;
            }
        }

        // Ne pas rescanner l'édition pour les messages des vagues précédentes.
        // On n'acquitte qu'après toutes les transactions individuelles : un
        // arrêt avant cet acquittement laisse le même travail rejouable.
        $this->manager->transaction(function () use ($edition, $message): void {
            $this->manager->lockCurrent($edition);
            if ($edition->rewardsPreparedAt === null && $edition->rewardToken !== null
                && hash_equals($edition->rewardToken, $message->token)) {
                $edition->rewardsPreparedAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            }
        });
    }
}
