<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolContribution, NorthpolEdition, NorthpolWave, OutboxMessage, PlayerUniverse, SolarSystem, Universe};
use App\Manager\GameManager;
use App\Message\NorthpolRewardsDue;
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

    /** @return array<string,int> Somme des seules vagues créditées au bénéficiaire, douze au maximum. */
    public function creditedPirateValue(NorthpolEdition $edition, PlayerUniverse $member): array
    {
        $waves = $this->em->createQueryBuilder()
            ->select('w.destroyedPirateValue AS value')->from(NorthpolContribution::class, 'c')->join('c.wave', 'w')
            ->where('w.edition = :edition AND c.membership = :member AND w.resolvedAt IS NOT NULL')
            ->setParameter('edition', $edition)->setParameter('member', $member)->getQuery()->getArrayResult();
        $total = [];
        foreach ($waves as $wave) {
            if ($wave['value'] === null) {
                throw new \LogicException('Une vague créditée ne dispose pas de son résultat économique.');
            }
            foreach ($wave['value'] as $resource => $amount) {
                $sum = ($total[$resource] ?? 0) + $amount;
                if (!is_int($sum)) {
                    throw new \DomainException('La cargaison Northpol dépasse la capacité de stockage numérique.');
                }
                $total[$resource] = $sum;
            }
        }

        return $total;
    }

    /** Une édition perdue ou incomplète ne peut réserver aucune cargaison. */
    public function survived(NorthpolEdition $edition): bool
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT wave_number, victory FROM northpol_wave WHERE edition_id = ? AND resolved_at IS NOT NULL AND victory IS NOT NULL',
            [$edition->id],
        );

        $resolved = [];
        foreach ($rows as $row) {
            $resolved[(int) $row['wave_number']] = (bool) $row['victory'];
        }

        return $this->outcome->survived($resolved);
    }

    /**
     * Parcours interne après succès collectif. La réservation revérifie le palier
     * et le membre sous verrou, indépendamment de cette présélection bornée.
     *
     * @return list<int>
     */
    public function recipientIds(NorthpolEdition $edition, int $afterId): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT c.membership_id
             FROM northpol_contribution c
             INNER JOIN northpol_wave w ON w.id = c.wave_id
             INNER JOIN player_universe p ON p.id = c.membership_id AND p.universe_id = ?
             WHERE w.edition_id = ? AND w.resolved_at IS NOT NULL AND w.victory IS NOT NULL
               AND c.membership_id > ? AND p.player_id IS NOT NULL AND p.forgotten_at IS NULL
             GROUP BY c.membership_id HAVING COUNT(*) >= ?
             ORDER BY c.membership_id ASC LIMIT 100',
            [$edition->universe->id, $edition->id, $afterId, NorthpolOutcome::FIRST_TIER],
            [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER],
        );

        return array_map('intval', $ids);
    }

    /** À appeler dans la transaction qui clôture une vague ou fige le barème. */
    public function wakeRewards(NorthpolEdition $edition): void
    {
        if ($edition->rewardToken === null || $edition->rewardsPreparedAt !== null) {
            return;
        }

        $outbox = new OutboxMessage();
        $outbox->kind = NorthpolRewardsDue::KIND;
        $outbox->targetId = $edition->id;
        $outbox->token = $edition->rewardToken;
        $outbox->dueAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $this->manager->save($outbox);
    }

    /**
     * Appel interne réservé au moteur après la résolution du combat.
     * @param list<int> $contributingMembershipIds Empires dont les dégâts contre les PNJ ont été vérifiés par le moteur.
     * @return bool Vrai seulement lors du premier enregistrement de cette vague.
     */
    public function record(NorthpolWave $wave, bool $victory, array $contributingMembershipIds, ?array $destroyedValue = null): bool
    {
        return $this->manager->transaction(function () use ($wave, $victory, $contributingMembershipIds, $destroyedValue): bool {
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

            $wave->destroyedPirateValue = $destroyedValue;
            $wave->victory = $victory;
            $wave->resolvedAt = $now;

            // Une lecture courante de l'édition voit un paramétrage concurrent.
            // Le réveil reste dans la transaction du résultat. Il n'a pas besoin de
            // deviner quelle vague, éventuellement retardée, est la dernière à finir.
            $this->manager->lockCurrent($wave->edition);
            $this->wakeRewards($wave->edition);

            return true;
        });
    }
}
