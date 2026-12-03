<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolEdition, NorthpolReward, PlayerUniverse, Universe};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use Psr\Clock\ClockInterface;

final readonly class NorthpolRewardLedger
{
    public function __construct(
        private NorthpolLedger $outcome,
        private GameManager $manager,
        private GameRepository $repository,
        private GameCatalog $catalog,
        private ClockInterface $clock,
    ) {}

    /**
     * Vérifie le palier côté serveur et réserve un seul droit, sans livrer ni
     * écrire dans la colonie. Le barème est fourni par l'édition, pas le joueur.
     *
     * @param array<int,array{resources?:array<string,int>,ships?:array<string,array<string,int>>}>|array{mode:string} $packages
     */
    public function reserve(NorthpolEdition $edition, PlayerUniverse $member, array $packages): ?NorthpolReward
    {
        if ($edition->id === null || $member->id === null || $member->universe->id !== $edition->universe->id) {
            return null;
        }

        return $this->manager->transaction(function () use ($edition, $member, $packages): ?NorthpolReward {
            // Le renouvellement ou l'oubli du compte ne doit pas intercaler
            // une attribution entre le contrôle d'identité et la persistance.
            $this->manager->lockCurrent($member);
            $this->manager->lockCurrent($member->universe);
            $this->manager->lockCurrent($edition);
            if (!$member->isPlayerControlled() || $member->universe->id !== $edition->universe->id) {
                return null;
            }

            $previous = $this->repository->one(NorthpolReward::class, ['edition' => $edition, 'membership' => $member]);
            if ($previous instanceof NorthpolReward) {
                return $previous;
            }

            $tier = $this->outcome->rewardTierFor($edition, $member);
            if ($tier === null) {
                return null;
            }
            if ($edition->rewardPackages === NorthpolPirateWaves::REWARD) {
                $resources = $this->outcome->creditedPirateValue($edition, $member);
                if ($resources === []) {
                    return null;
                }
                $cargo = ['resources' => $resources, 'ships' => []];
            } else {
                $cargo = $this->cargo($member->universe, $packages[$tier] ?? []);
            }
            $created = new NorthpolReward($edition, $member, $tier, $cargo, $this->clock->now()->setTimezone(new \DateTimeZone('UTC')));
            $this->manager->save($created);

            return $created;
        });
    }

    /**
     * @param array<int,array{resources?:array<string,int>,ships?:array<string,array<string,int>>}> $packages
     * @return array<int,array{resources:array<string,int>,ships:array<string,array<string,int>>}>
     */
    public function validatePackages(Universe $universe, array $packages): array
    {
        $validated = [];
        foreach ([NorthpolOutcome::FIRST_TIER, 3, 4] as $tier) {
            $validated[$tier] = $this->cargo($universe, $packages[$tier] ?? []);
        }

        return $validated;
    }

    private function cargo(Universe $universe, array $package): array
    {
        $resources = $package['resources'] ?? [];
        $ships = $package['ships'] ?? [];
        if (!is_array($resources) || !is_array($ships)) {
            throw new \DomainException('Cargaison Northpol invalide.');
        }
        $availableShips = $this->catalog->forUniverse($universe)['catalog']['ships'];
        foreach ($resources as $slug => $quantity) {
            if (!array_key_exists($slug, $this->catalog->rules()['resources']) || !is_int($quantity) || $quantity < 1) {
                throw new \DomainException('Ressource de convoi Northpol invalide.');
            }
        }
        foreach ($ships as $slug => $ranks) {
            if (!isset($availableShips[$slug]) || !is_array($ranks) || $ranks === []) {
                throw new \DomainException('Vaisseau de convoi Northpol invalide.');
            }
            foreach ($ranks as $rank => $quantity) {
                if (!in_array($rank, GameCatalog::TIERS, true) || !is_int($quantity) || $quantity < 1) {
                    throw new \DomainException('Vaisseau de convoi Northpol invalide.');
                }
            }
        }
        if ($resources === [] && $ships === []) {
            throw new \DomainException('Le palier Northpol ne comporte aucune cargaison configurée.');
        }

        return ['resources' => $resources, 'ships' => $ships];
    }
}
