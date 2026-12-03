<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{AdminAuditLog, NorthpolEdition, NorthpolFlight, NorthpolWave, Player, SolarSystem, Universe};
use App\Manager\GameManager;
use App\Service\Catalog\GameCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Prépare ou reprogramme un brouillon privé sans armer de vague. */
final readonly class NorthpolAdministration
{
    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private NorthpolLedger $ledger,
        private GameCatalog $catalog,
        private ClockInterface $clock,
    ) {}

    /** @return array{universeId:int, universeName:string, systemId:int, systemLabel:string, firstDay:string, schedule:NorthpolSchedule} */
    public function preview(Player $actor, int $universeId, int $systemId, string $firstDay): array
    {
        $this->requireAdmin($actor);
        $universe = $this->universe($universeId);

        return $this->buildPreview($universe, $this->system($systemId, $universe), $firstDay);
    }

    /**
     * Confirme exclusivement un aperçu préparé côté serveur, pas des dates de
     * vague ou des récompenses ressoumises par le navigateur.
     *
     * @param array{universeId:int, universeName:string, systemId:int, systemLabel:string, firstDay:string, schedule:NorthpolSchedule} $preview
     */
    public function saveDraft(Player $actor, array $preview): NorthpolEdition
    {
        $this->requireAdmin($actor);
        $universe = $this->universe($preview['universeId']);

        return $this->manager->transaction(function () use ($actor, $preview, $universe): NorthpolEdition {
            // Les deux validations suivent les lignes actuelles, après les verrous.
            // Le verrou d'univers sérialise aussi deux confirmations du même créneau.
            $this->manager->lockCurrent($actor);
            $this->requireAdmin($actor);
            $this->manager->lockCurrent($universe);

            $destination = $this->system($preview['systemId'], $universe);
            $this->manager->lockCurrent($destination);
            $current = $this->buildPreview($universe, $destination, $preview['firstDay']);
            if ($current != $preview) {
                throw new \DomainException('Le calendrier ou le système a changé. Préparez un nouvel aperçu.');
            }
            $start = $current['schedule']->waves[1];
            $previous = $this->em->getRepository(NorthpolEdition::class)->findOneBy(['universe' => $universe, 'startsAt' => $start]);
            if ($previous?->publishedAt !== null) {
                throw new \DomainException('Cette édition est déjà publiée. Son calendrier ne peut pas être modifié ici.');
            }
            $needsAudit = $previous === null || $previous->destinationSystem === null;
            $edition = $this->ledger->prepare($universe, $current['schedule'], $destination);

            if ($needsAudit) {
                $audit = new AdminAuditLog();
                $audit->actor = $actor;
                $audit->action = 'northpol_draft_prepared';
                $audit->targetType = 'northpol_edition';
                $audit->targetId = $edition->id;
                $audit->createdAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
                $audit->details = [
                    'universe' => $universe->id,
                    'system' => $destination->id,
                    'starts_at' => $start->format(DATE_ATOM),
                    'dispatch_at' => $edition->dispatchAt->format(DATE_ATOM),
                    'delivery_at' => $edition->deliveryAt->format(DATE_ATOM),
                ];
                $this->manager->save($audit);
            }

            return $edition;
        });
    }

    /** Replanifie uniquement un brouillon intact, sous le même verrou que la publication. */
    public function reschedule(Player $actor, NorthpolEdition $edition, string $firstDay, string $expectedCalendar): void
    {
        $this->manager->transaction(function () use ($actor, $edition, $firstDay, $expectedCalendar): void {
            $this->manager->lockCurrent($actor);
            $this->requireAdmin($actor);
            $this->manager->lockCurrent($edition->universe);
            $this->manager->lockCurrent($edition);
            if ($edition->publishedAt !== null || $edition->rewardToken !== null || $edition->destinationSystem === null
                || $edition->calendarVersion() !== $expectedCalendar) {
                throw new \DomainException('Cette édition a changé. Rouvrez sa fiche.');
            }
            $schedule = $this->buildPreview($edition->universe, $edition->destinationSystem, $firstDay)['schedule'];
            $conflict = $this->em->getRepository(NorthpolEdition::class)->findOneBy(['universe' => $edition->universe, 'startsAt' => $schedule->waves[1]]);
            if ($conflict !== null && $conflict->id !== $edition->id) {
                throw new \DomainException('Une édition existe déjà à cette date dans cet univers.');
            }
            $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
            if (count($waves) !== NorthpolSchedule::WAVE_COUNT) {
                throw new \DomainException('Le brouillon doit comporter douze vagues.');
            }
            $receipts = $this->em->createQueryBuilder()->select('COUNT(f.id)')->from(NorthpolFlight::class, 'f')
                ->join('f.wave', 'w')->where('w.edition = :edition')->setParameter('edition', $edition)->getQuery()->getSingleScalarResult();
            if ((int) $receipts > 0) {
                throw new \DomainException('Une flotte est déjà engagée sur ce calendrier.');
            }
            foreach ($waves as $index => $wave) {
                $this->manager->lockCurrent($wave);
                if ($wave->waveNumber !== $index + 1 || $wave->workToken !== null || $wave->battleInput !== null || $wave->resolvedAt !== null) {
                    throw new \DomainException('Une vague est déjà engagée. Sa date est conservée.');
                }
                $wave->startsAt = $schedule->waves[$wave->waveNumber];
                $wave->endsAt = $wave->startsAt->modify('+'.$schedule->combatWindowSeconds.' seconds');
            }

            $edition->startsAt = $schedule->waves[1];
            $edition->dispatchAt = $schedule->dispatchAt;
            $edition->deliveryAt = $schedule->deliveryAt;
            $audit = new AdminAuditLog();
            $audit->actor = $actor;
            $audit->action = 'northpol_draft_rescheduled';
            $audit->targetType = 'northpol_edition';
            $audit->targetId = $edition->id;
            $audit->createdAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $audit->details = ['starts_at' => $edition->startsAt->format(DATE_ATOM)];
            $this->manager->save($audit);
        });
    }

    /** @return array{universeId:int, universeName:string, systemId:int, systemLabel:string, firstDay:string, schedule:NorthpolSchedule} */
    private function buildPreview(Universe $universe, SolarSystem $system, string $firstDay): array
    {
        $schedule = NorthpolSchedule::startingOn($firstDay, max(1, (int) ($this->catalog->rules()['combat_window_seconds'] ?? 600)));
        $start = $schedule->waves[1];
        if ($start <= $this->clock->now()) {
            throw new \DomainException('La première vague doit encore être à venir.');
        }
        if (!$universe->isAccessible($start) || !$universe->isAccessible($schedule->deliveryAt)) {
            throw new \DomainException('L’univers doit être accessible du début des vagues jusqu’à la livraison.');
        }
        if ($system->galaxy->universe->id !== $universe->id) {
            throw new \DomainException('Choisissez un système appartenant à l’univers sélectionné.');
        }

        return [
            'universeId' => $universe->id,
            'universeName' => $universe->name,
            'systemId' => $system->id,
            'systemLabel' => $system->name.' ('.$system->galaxy->coordinateCode().':'.$system->number().')',
            'firstDay' => $firstDay,
            'schedule' => $schedule,
        ];
    }

    private function requireAdmin(Player $actor): void
    {
        if ($actor->id === null || $actor->lockedAt !== null || !in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
            throw new \DomainException('La préparation de Northpol est réservée à l’administration.');
        }
    }

    private function universe(int $id): Universe
    {
        return $this->em->find(Universe::class, $id) ?? throw new \DomainException('Choisissez un univers existant.');
    }

    private function system(int $id, Universe $universe): SolarSystem
    {
        $system = $this->em->find(SolarSystem::class, $id);
        if (!$system instanceof SolarSystem || $system->galaxy->universe->id !== $universe->id) {
            throw new \DomainException('Choisissez un système appartenant à l’univers sélectionné.');
        }

        return $system;
    }
}
