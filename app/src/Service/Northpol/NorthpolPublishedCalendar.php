<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{AdminAuditLog, NorthpolEdition, NorthpolWave, Player};
use App\Manager\GameManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\{EntityManagerInterface, Query};
use Psr\Clock\ClockInterface;

/** Déplace une édition déjà publique sans déplacer les engagements des joueurs. */
final readonly class NorthpolPublishedCalendar
{
    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private NorthpolWaveDispatch $dispatch,
        private ClockInterface $clock,
    ) {}

    /** Motif affiché à l’administration ; l’action refait le contrôle dans sa transaction. */
    public function restriction(NorthpolEdition $edition): ?string
    {
        if ($edition->publishedAt === null || !$edition->hasDailySchedule()
            || $edition->destinationSystem?->galaxy->universe->id !== $edition->universe->id
            || $edition->rewardPackages !== NorthpolPirateWaves::REWARD || $edition->rewardToken === null) {
            return 'Seul le calendrier d’une édition journalière publiée et entièrement programmée peut être modifié ici.';
        }
        if ($this->clock->now() >= $edition->startsAt) {
            return 'La première vague a commencé. Le calendrier et les récompenses restent inchangés.';
        }
        if ($edition->rewardsPreparedAt !== null || $this->hasCommitments($edition)) {
            return 'Une flotte a été engagée ou une récompense a été réservée. Le calendrier reste inchangé, même après un rappel.';
        }

        return null;
    }

    public function move(Player $actor, NorthpolEdition $edition, string $day, string $expectedCalendar): bool
    {
        return $this->manager->transaction(function () use ($actor, $edition, $day, $expectedCalendar): bool {
            $this->manager->lockCurrent($actor);
            if ($actor->lockedAt !== null || !in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
                throw new \DomainException('La reprogrammation de Northpol est réservée à l’administration.');
            }

            // Les départs et les publications prennent le verrou d’univers.
            // Le registre des combats verrouille la vague avant l’édition, jamais l’inverse.
            $universe = $edition->universe;
            $this->manager->lockCurrent($universe);
            $waves = $this->em->createQuery('SELECT w FROM '.NorthpolWave::class.' w WHERE w.edition = :edition ORDER BY w.waveNumber')
                ->setParameter('edition', $edition)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->setHint(Query::HINT_REFRESH, true)
                ->getResult();
            $this->manager->lockCurrent($edition);
            if ($expectedCalendar !== $edition->calendarVersion()) {
                throw new \DomainException('Le calendrier a changé. Vérifiez la nouvelle date avant de recommencer.');
            }
            if (($restriction = $this->restriction($edition)) !== null) {
                throw new \DomainException($restriction);
            }

            $window = $this->publishedWindow($edition, $waves);
            $schedule = NorthpolSchedule::startingOn($day, $window);
            $newStart = $schedule->waves[1];
            if ($newStart == $edition->startsAt) {
                return false;
            }
            if ($newStart <= $this->clock->now()) {
                throw new \DomainException('La première vague doit encore être à venir.');
            }
            if (!$universe->isAccessible($newStart) || !$universe->isAccessible($schedule->deliveryAt)) {
                throw new \DomainException('L’univers doit être accessible du début des vagues jusqu’à la livraison.');
            }

            // Le début est unique, même pour un brouillon ; seuls les calendriers publics
            // réservent en plus l’intervalle complet jusqu’à la livraison.
            $conflict = $this->em->getConnection()->fetchOne(
                'SELECT id FROM northpol_edition WHERE universe_id = ? AND id <> ?
                 AND (starts_at = ? OR (published_at IS NOT NULL AND starts_at <= ? AND delivery_at >= ?)) LIMIT 1',
                [$universe->id, $edition->id, $newStart->format('Y-m-d H:i:s'), $schedule->deliveryAt->format('Y-m-d H:i:s'), $newStart->format('Y-m-d H:i:s')],
            );
            if ($conflict !== false) {
                throw new \DomainException('Une édition Northpol occupe déjà ce créneau dans cet univers.');
            }

            // Contrôler de nouveau avant de réarmer : les lectures précédentes peuvent attendre.
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if ($now >= $edition->startsAt || $now >= $newStart) {
                throw new \DomainException('La première vague a atteint son échéance. Le calendrier reste inchangé.');
            }
            $previousStart = $edition->startsAt;
            foreach ($waves as $wave) {
                $wave->startsAt = $schedule->waves[$wave->waveNumber];
                $wave->endsAt = $wave->startsAt->modify('+'.$window.' seconds');
                $this->dispatch->publishLocked($wave, $wave->endsAt);
            }
            $edition->startsAt = $newStart;
            $edition->dispatchAt = $schedule->dispatchAt;
            $edition->deliveryAt = $schedule->deliveryAt;

            $audit = new AdminAuditLog();
            $audit->actor = $actor;
            $audit->action = 'northpol_published_rescheduled';
            $audit->targetType = 'northpol_edition';
            $audit->targetId = $edition->id;
            $audit->createdAt = $now;
            $audit->details = [
                'universe' => $universe->id,
                'previous_starts_at' => $previousStart->format(DATE_ATOM),
                'starts_at' => $newStart->format(DATE_ATOM),
            ];
            $this->manager->save($audit);

            return true;
        });
    }

    private function hasCommitments(NorthpolEdition $edition): bool
    {
        // Un seul reçu orbital peut couvrir plusieurs vagues, y compris futures.
        // Un rappel laisse son reçu et ne rend pas le calendrier à nouveau éditable.
        $db = $this->em->getConnection();

        return (int) $db->fetchOne(
            'SELECT 1 WHERE EXISTS (
                 SELECT 1 FROM northpol_flight f JOIN northpol_wave w ON w.id = f.wave_id WHERE w.edition_id = ?
             ) OR EXISTS (
                 SELECT 1 FROM northpol_contribution c JOIN northpol_wave w ON w.id = c.wave_id WHERE w.edition_id = ?
             ) OR EXISTS (
                 SELECT 1 FROM northpol_reward r WHERE r.edition_id = ?
             )',
            [$edition->id, $edition->id, $edition->id],
        ) === 1;
    }

    /** @param list<NorthpolWave> $waves */
    private function publishedWindow(NorthpolEdition $edition, array $waves): int
    {
        if (count($waves) !== NorthpolSchedule::WAVE_COUNT) {
            throw new \DomainException('Cette édition doit comporter douze vagues déjà programmées.');
        }
        $window = $waves[0]->endsAt->getTimestamp() - $waves[0]->startsAt->getTimestamp();
        foreach ($waves as $index => $wave) {
            if ($window <= 0 || $wave->waveNumber !== $index + 1
                || $wave->startsAt != $edition->startsAt->modify('+'.($index * 2).' hours')
                || $wave->endsAt != $wave->startsAt->modify('+'.$window.' seconds')
                || $wave->workToken === null || $wave->workPlan === null || $wave->battleInput !== null
                || $wave->awaitingArrivals || $wave->resolvedAt !== null || $wave->victory !== null || $wave->destroyedPirateValue !== null
                || ($wave->waveNumber === NorthpolSchedule::WAVE_COUNT && $wave->endsAt != $edition->dispatchAt)) {
                throw new \DomainException('Une vague est engagée ou ne correspond plus au calendrier journalier publié.');
            }
        }

        return $window;
    }
}
