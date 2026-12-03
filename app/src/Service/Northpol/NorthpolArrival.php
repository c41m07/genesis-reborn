<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{Fleet, NorthpolFlight};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Colony\ActionGuard;
use App\Service\Fleet\FleetFuelExpenseRecorder;
use Psr\Clock\ClockInterface;

final readonly class NorthpolArrival
{
    public const string WAITING = 'northpol_waiting';

    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private ActionGuard $guard,
        private NorthpolFlights $flights,
        private NorthpolWaveWork $waveWork,
        private FleetFuelExpenseRecorder $fuelExpenses,
        private ClockInterface $clock,
    ) {}

    public function process(Fleet $fleet, string $token): void
    {
        $this->manager->transaction(function () use ($fleet, $token): void {
            $this->guard->lockMembershipForProcessing($fleet->playerUniverse, currentReads: true);
            $this->manager->lockCurrent($fleet);
            if ($fleet->mission !== NorthpolFlights::MISSION || $fleet->status !== 'traveling'
                || !hash_equals($fleet->dispatchToken, $token) || $fleet->arrivalAt === null) {
                return;
            }
            $arrival = new \DateTimeImmutable($fleet->arrivalAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
            if ($this->clock->now() < $arrival) {
                return;
            }

            $receipt = $this->repository->one(NorthpolFlight::class, ['fleetId' => $fleet->id]);
            if (!$receipt instanceof NorthpolFlight || !$this->flights->admit($receipt->wave, $fleet, $token)) {
                // Une incohérence avec le jeton courant doit être reprise, pas
                // traitée comme un retour normal ni comme une vague vide.
                throw new \RuntimeException('L’arrivée Northpol n’a pas pu être confirmée.');
            }

            $oneWay = $fleet->navigation['one_way_fuel'] ?? null;
            if (!is_int($oneWay) && !is_float($oneWay)) {
                throw new \RuntimeException('Carburant de la mission Northpol indisponible.');
            }
            if (!is_finite($oneWay) || $oneWay < 0 || $oneWay > $fleet->reservedFuel) {
                throw new \RuntimeException('Carburant de la mission Northpol incohérent.');
            }
            $this->fuelExpenses->burnLocked($fleet, $oneWay, 'outbound');
            $fleet->reservedFuel -= $oneWay;
            $fleet->status = self::WAITING;
            $fleet->arrivalAt = null;
            $this->waveWork->wakeOnArrival($receipt->wave);
        });
    }
}
