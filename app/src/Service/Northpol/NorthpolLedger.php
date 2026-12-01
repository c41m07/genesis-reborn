<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolContribution, NorthpolEdition, NorthpolWave, PlayerUniverse, SolarSystem, Universe};
use App\Manager\GameManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class NorthpolLedger
{
    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private ClockInterface $clock,
        private NorthpolOutcome $outcome,
    ) {}

    /** Prépare les douze créneaux ensemble. Ne publie pas l’événement et ne planifie aucun message. */
    public function prepare(Universe $universe, NorthpolSchedule $schedule, ?SolarSystem $destination = null): NorthpolEdition
    {
        return $this->manager->transaction(function () use ($universe, $schedule, $destination): NorthpolEdition {
            $this->manager->lockCurrent($universe);
            if ($destination !== null && ($destination->id === null || $destination->galaxy->universe->id !== $universe->id)) {
                throw new \DomainException('La destination Northpol doit appartenir à cet univers.');
            }
            $start = $schedule->waves[1];
            $previous = $this->em->getRepository(NorthpolEdition::class)->findOneBy([
                'universe' => $universe,
                'startsAt' => $start,
            ]);
            $window = new \DateInterval('PT'.$schedule->combatWindowSeconds.'S');
            if ($previous !== null) {
                $first = $this->em->getRepository(NorthpolWave::class)->findOneBy([
                    'edition' => $previous,
                    'waveNumber' => 1,
                ]);
                if ($previous->dispatchAt->format('Y-m-d H:i:s') !== $schedule->dispatchAt->format('Y-m-d H:i:s')
                    || $previous->deliveryAt->format('Y-m-d H:i:s') !== $schedule->deliveryAt->format('Y-m-d H:i:s')
                    || $first?->endsAt->format('Y-m-d H:i:s') !== $start->add($window)->format('Y-m-d H:i:s')) {
                    throw new \DomainException('Une édition existe déjà à cette date avec un calendrier différent.');
                }

                if ($destination !== null && $previous->destinationSystem?->id !== $destination->id) {
                    if ($previous->destinationSystem !== null || $this->clock->now() >= $start) {
                        throw new \DomainException('La destination Northpol ne peut plus être modifiée.');
                    }
                    $previous->destinationSystem = $destination;
                }

                return $previous;
            }

            $edition = new NorthpolEdition($universe, $start, $schedule->dispatchAt, $schedule->deliveryAt, $destination);
            $this->manager->save($edition);
            foreach ($schedule->waves as $number => $startsAt) {
                $this->manager->save(new NorthpolWave($edition, $number, $startsAt, $startsAt->add($window)));
            }

            return $edition;
        });
    }

    /** Lecture privée : un seul instantané SQL pour les résultats et les crédits du membre. */
    public function rewardTierFor(NorthpolEdition $edition, PlayerUniverse $member): ?int
    {
        if ($edition->id === null || $member->id === null || $member->universe->id !== $edition->universe->id) {
            return null;
        }

        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT w.wave_number, w.victory, c.membership_id
             FROM northpol_wave w
             INNER JOIN northpol_edition e ON e.id = w.edition_id
             INNER JOIN player_universe p ON p.universe_id = e.universe_id AND p.id = ?
             LEFT JOIN northpol_contribution c ON c.wave_id = w.id AND c.membership_id = p.id
             WHERE w.edition_id = ? AND w.resolved_at IS NOT NULL AND p.player_id IS NOT NULL AND p.forgotten_at IS NULL',
            [$member->id, $edition->id],
        );

        $resolved = [];
        $credits = [];
        foreach ($rows as $row) {
            // Les pilotes SQL ne remontent pas tous un TINYINT sous le même type.
            if ($row['victory'] === null) {
                continue;
            }
            $number = (int) $row['wave_number'];
            $resolved[$number] = (bool) $row['victory'];
            if ($row['membership_id'] !== null) {
                $credits[] = $number;
            }
        }

        return $this->outcome->rewardTier($resolved, $credits);
    }

    /**
     * Appel interne réservé au moteur après la résolution du combat.
     * @param list<int> $contributingMembershipIds Empires dont les dégâts contre les PNJ ont été vérifiés par le moteur.
     * @return bool Vrai seulement lors du premier enregistrement de cette vague.
     */
    public function record(NorthpolWave $wave, bool $victory, array $contributingMembershipIds): bool
    {
        return $this->manager->transaction(function () use ($wave, $victory, $contributingMembershipIds): bool {
            // Le résultat et tous ses crédits valident ou échouent ensemble. Une
            // redélivrance concurrente attend ici puis relit le résultat déjà enregistré.
            $this->manager->lockCurrent($wave);
            if ($wave->resolvedAt !== null) {
                return false;
            }

            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            // Doctrine hydrate les DATETIME sans fuseau ; leur valeur civile représente l’UTC.
            $endsAt = new \DateTimeImmutable($wave->endsAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
            if ($now < $endsAt) {
                throw new \DomainException('Cette vague ne peut pas être clôturée avant la fin du combat.');
            }

            foreach ($contributingMembershipIds as $membershipId) {
                if (!is_int($membershipId) || $membershipId <= 0) {
                    throw new \DomainException('Identifiant de contribution invalide.');
                }
            }

            $memberships = array_values(array_unique($contributingMembershipIds));
            sort($memberships, SORT_NUMERIC);
            foreach ($memberships as $membershipId) {
                $membership = $this->em->find(PlayerUniverse::class, $membershipId);
                if ($membership === null || $membership->universe->id !== $wave->edition->universe->id) {
                    throw new \DomainException('Cette contribution n’appartient pas à l’univers de la vague.');
                }
                $this->manager->save(new NorthpolContribution($wave, $membership));
            }

            $wave->victory = $victory;
            $wave->resolvedAt = $now;

            return true;
        });
    }
}
