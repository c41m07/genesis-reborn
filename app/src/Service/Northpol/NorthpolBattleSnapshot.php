<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolWave, PlayerTechnology, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Combat\CombatUnitFactory;
use Psr\Clock\ClockInterface;

final readonly class NorthpolBattleSnapshot
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private NorthpolFlights $flights,
        private CombatUnitFactory $units,
        private ClockInterface $clock,
    ) {}

    /**
     * Les plans historiques peuvent contenir un seuil positif. Ce champ reste lisible pour la reprise. Un rejeu
     * repart de l’entrée déjà scellée, sans relire catalogue ni technologies.
     *
     * @param list<array<string,mixed>> $raiders
     * @param array<string,array<string,int|float>> $modifiers
     * @return array{defenders: array, raiders: array, modifiers: array, rounds: int, seed: int, recharge: float, minimumDamage: float}|null
     */
    public function freeze(
        NorthpolWave $wave,
        array $raiders,
        array $modifiers,
        int $rounds,
        int $seed,
        float $recharge,
        float $minimumDamage,
    ): ?array {
        return $this->manager->transaction(function () use ($wave, $raiders, $modifiers, $rounds, $seed, $recharge, $minimumDamage): ?array {
            $this->manager->lockCurrent($wave);
            if ($wave->battleInput !== null) {
                return $wave->battleInput;
            }
            $endsAt = $wave->endsAt->setTimezone(new \DateTimeZone('UTC'))->setMicrosecond(0);
            if ($this->clock->now() < $endsAt || $wave->resolvedAt !== null) {
                return null;
            }

            // Cette lecture garde le verrou de la vague mais ne prend jamais
            // de verrou de flotte. Une arrivée admissible encore en attente
            // interdit de calculer le combat avec une liste incomplète.
            $lineup = $this->flights->lineup($wave);
            if ($lineup === null) {
                return null;
            }

            self::validatePlan($raiders, $rounds, $recharge, $minimumDamage);

            $world = $wave->edition->universe;
            $levels = $defenders = [];
            foreach ($lineup as $entry) {
                $id = $entry['membershipId'];
                if (!isset($levels[$id])) {
                    $member = $this->repository->find(PlayerUniverse::class, $id);
                    if (!$member instanceof PlayerUniverse || $member->universe->id !== $world->id) {
                        throw new \DomainException('Un participant de la vague n’appartient pas à cet univers.');
                    }
                    $levels[$id] = $this->repository->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $member]);
                }

                $composition = [];
                foreach ($entry['composition'] as $ship) {
                    $composition[$ship['slug']][$ship['tier']] = $ship['quantity'];
                }
                $defenders[] = [
                    'fleetId' => $entry['fleetId'],
                    'membershipId' => $id,
                    'units' => $this->units->ships($world, $composition, $levels[$id]),
                ];
            }

            // Normalisation identique à la relecture JSON de Doctrine, y
            // compris pour les valeurs numériques comme 5.0.
            $wave->battleInput = json_decode(
                json_encode(compact('defenders', 'raiders', 'modifiers', 'rounds', 'seed', 'recharge', 'minimumDamage'), JSON_THROW_ON_ERROR),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            return $wave->battleInput;
        });
    }

    /** @param list<array<string,mixed>> $raiders */
    public static function validatePlan(array $raiders, int $rounds, float $recharge, float $minimumDamage): void
    {
        if ($raiders === [] || $rounds < 1 || $rounds > 100 || !is_finite($recharge) || $recharge < 0 || $recharge > 100
            || !is_finite($minimumDamage) || $minimumDamage < 0) {
            throw new \DomainException('La configuration de la vague Northpol est invalide.');
        }
    }
}
