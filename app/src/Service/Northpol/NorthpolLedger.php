<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{NorthpolContribution, NorthpolEdition, NorthpolWave, PlayerUniverse, Universe};
use App\Manager\GameManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class NorthpolLedger
{
    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private ClockInterface $clock,
    ) {}

    /** Prépare les douze créneaux ensemble. Ne publie pas l’événement et ne planifie aucun message. */
    public function prepare(Universe $universe, NorthpolSchedule $schedule): NorthpolEdition
    {
        return $this->manager->transaction(function () use ($universe, $schedule): NorthpolEdition {
            $this->manager->lockCurrent($universe);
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

                return $previous;
            }

            $edition = new NorthpolEdition($universe, $start, $schedule->dispatchAt, $schedule->deliveryAt);
            $this->manager->save($edition);
            foreach ($schedule->waves as $number => $startsAt) {
                $this->manager->save(new NorthpolWave($edition, $number, $startsAt, $startsAt->add($window)));
            }

            return $edition;
        });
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
