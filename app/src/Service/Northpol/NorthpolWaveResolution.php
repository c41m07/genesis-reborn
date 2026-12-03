<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{Fleet, FleetShip, NorthpolWave, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Fleet\{FleetDispatch, FleetNavigation};
use Symfony\Component\Uid\Uuid;

/** Calcule hors transaction, puis applique la vague et les retours dans une seule transaction. */
final readonly class NorthpolWaveResolution
{
    public function __construct(
        private NorthpolBattle $battle,
        private NorthpolLedger $ledger,
        private GameManager $manager,
        private GameRepository $repository,
        private FleetDispatch $dispatch,
        private FleetNavigation $navigation,
    ) {}

    /** Retourne faux tant que la vague n’est pas préparée, ou si elle est déjà close. */
    public function close(NorthpolWave $wave): bool
    {
        $input = $this->manager->transaction(function () use ($wave): ?array {
            $this->manager->lockCurrent($wave);

            return $wave->resolvedAt === null ? $wave->battleInput : null;
        });
        if ($input === null) {
            return false;
        }
        $result = $this->battle->resolve($input['defenders'], $input['raiders'], $input['modifiers'], $input['rounds'], $input['seed'], $input['recharge']);
        $contributors = array_keys(array_filter(
            $result['damageByMembership'],
            static fn (float $damage): bool => $damage >= $input['minimumDamage'],
        ));

        return $this->manager->transaction(function () use ($wave, $input, $result, $contributors): bool {
            // Les actions de vol prennent d’abord le membre et l’univers.
            // Le gel de la vague, lui, ne verrouille ni membres ni flottes.
            $members = array_values(array_unique(array_column($input['defenders'], 'membershipId')));
            sort($members, SORT_NUMERIC);
            foreach ($members as $id) {
                $member = $this->repository->find(PlayerUniverse::class, $id);
                if (!$member instanceof PlayerUniverse) {
                    throw new \RuntimeException('Un participant de Northpol est introuvable.');
                }
                $this->manager->lockCurrent($member);
            }
            $world = $wave->edition->universe;
            $this->manager->lockCurrent($world);
            $flights = $origins = [];
            foreach ($input['defenders'] as $entry) {
                $fleet = $this->repository->find(Fleet::class, $entry['fleetId']);
                $flights[$entry['fleetId']] = $fleet;
                if ($fleet instanceof Fleet) {
                    $origins[$fleet->homePlanet->id] = $fleet->homePlanet;
                }
            }
            ksort($origins, SORT_NUMERIC);
            foreach ($origins as $origin) {
                $this->manager->lockCurrent($origin);
            }
            ksort($flights, SORT_NUMERIC);
            foreach ($flights as $fleet) {
                if ($fleet instanceof Fleet) {
                    $this->manager->lockCurrent($fleet);
                }
            }

            $this->manager->lockCurrent($wave);
            if ($wave->resolvedAt !== null || $wave->battleInput != $input) {
                return false;
            }
            $at = new \DateTimeImmutable($wave->endsAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
            foreach ($input['defenders'] as $entry) {
                $fleet = $flights[$entry['fleetId']];
                if (!$fleet instanceof Fleet || $fleet->playerUniverse->id !== $entry['membershipId']
                    || $fleet->playerUniverse->universe->id !== $world->id || $fleet->status !== NorthpolArrival::WAITING
                    || $fleet->mission !== NorthpolFlights::MISSION || $fleet->homePlanet->owner?->id !== $entry['membershipId']) {
                    // Sans solution de repli attestée, conserver la possibilité de reprendre cette vague.
                    throw new \RuntimeException('Une flotte de Northpol n’est plus disponible pour le règlement.');
                }
                $this->settleFleet($fleet, $entry['units'], $result['battle']['losses'], $at);
            }

            if (!$this->ledger->record($wave, $result['victory'], $contributors)) {
                throw new \LogicException('Un règlement Northpol partiel ne doit jamais être validé.');
            }

            return true;
        });
    }

    /**
     * @param list<array<string,mixed>> $units
     * @param array<string,int> $losses
     */
    private function settleFleet(Fleet $fleet, array $units, array $losses, \DateTimeImmutable $at): void
    {
        $admitted = [];
        foreach ($units as $unit) {
            $admitted[$unit['slug']][$unit['tier']] = $unit['quantity'];
        }
        $survivors = 0;
        foreach ($this->repository->all(FleetShip::class, ['fleet' => $fleet]) as $ship) {
            $this->manager->lockCurrent($ship);
            $expected = $admitted[$ship->slug][$ship->tier] ?? 0;
            $key = $fleet->id.':'.$ship->slug.($ship->tier === 'basic' ? '' : ':'.$ship->tier);
            $lost = $losses[$key] ?? 0;
            if ($ship->quantity !== $expected || !is_int($lost) || $lost < 0 || $lost > $expected) {
                throw new \RuntimeException('Les pertes ne correspondent pas aux vaisseaux admis à Northpol.');
            }
            unset($admitted[$ship->slug][$ship->tier]);
            if (empty($admitted[$ship->slug])) {
                unset($admitted[$ship->slug]);
            }
            $ship->quantity -= $lost;
            $survivors += $ship->quantity;
        }
        if ($admitted !== []) {
            throw new \RuntimeException('Il manque le stock d’un vaisseau admis à Northpol.');
        }

        if ($survivors === 0) {
            $fleet->status = 'completed';
            $fleet->reservedFuel = 0;
            $fleet->cargo = [];
            $fleet->dispatchToken = Uuid::v4()->toRfc4122();

            return;
        }

        // Même itinéraire et même réserve que le retour d’un combat ordinaire.
        $fleet->status = 'returning';
        $fleet->departureAt = $at;
        $fleet->arrivalAt = $at->modify('+'.max(1, $fleet->travelSeconds).' seconds');
        $this->navigation->beginLeg($fleet, $at);
        $this->dispatch->schedule($fleet);
    }
}
