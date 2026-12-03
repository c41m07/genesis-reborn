<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{AdminAuditLog, NorthpolEdition, Player, SolarSystem, Universe};
use App\Manager\GameManager;
use App\Service\Catalog\GameCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Prépare une édition sans calendrier joueur ni travail différé.
 * La publication et l'armement des vagues relèveront d'une autre opération.
 */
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
