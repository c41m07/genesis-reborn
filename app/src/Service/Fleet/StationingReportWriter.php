<?php

declare(strict_types=1);

namespace App\Service\Fleet;

use App\Entity\{Fleet, FleetMissionTrace, Planet, TransportReport};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Report\ReportNoticeWriter;
use Psr\Clock\ClockInterface;

final readonly class StationingReportWriter
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repo,
        private ReportNoticeWriter $notices,
        private ClockInterface $clock,
    ) {}

    /** Dans la transaction qui installe la flotte, après le contrôle du statut et du jeton de l’arrivée. */
    public function record(Fleet $fleet, Planet $destination, array $settlement, bool $wasRerouted): bool
    {
        $owner = $fleet->playerUniverse;
        if (!$owner->isPlayerControlled() || isset($fleet->navigation['voraclys_event'])) {
            return false;
        }
        // Un retour Voraclys peut réutiliser le stationnement, puis perdre son marqueur
        // de navigation au changement de trajet. La trace conserve la mission de départ.
        $departure = $this->repo->one(FleetMissionTrace::class, ['fleet' => $fleet]);
        if ($departure !== null && $departure->mission !== 'station') {
            return false;
        }
        // Ne pas révéler le nouveau nom d’une ancienne colonie passée à un autre joueur.
        $home = $fleet->homePlanet;
        $origin = $departure?->snapshot['origin'] ?? (
            ($home->owner?->id === $owner->id ? $home->name : 'Colonie d’origine').' · '.$home->coordinates()
        );

        $report = new TransportReport();
        $report->fleet = $fleet;
        $report->sender = $report->recipient = $owner;
        $report->status = TransportReport::STATUS_STATIONED;
        $report->createdAt = $report->resolvedAt = $this->clock->now();
        $sent = array_filter($settlement['sent'], static fn ($amount): bool => $amount > 0);
        $report->snapshot = [
            'kind' => TransportReport::KIND_STATIONING,
            'sender' => $owner->getDisplayName(),
            'recipient' => $owner->getDisplayName(),
            'origin' => $origin,
            'destination' => $destination->name.' · '.$destination->coordinates(),
            'rerouted' => $wasRerouted,
            'ships' => $settlement['ships'],
            'sent' => $sent,
            'delivered' => array_intersect_key($settlement['delivered'], $sent),
            'lost' => array_intersect_key($settlement['overflow'], $sent),
        ];
        $this->manager->save($report);
        $this->notices->transportCreated($report);

        return true;
    }
}
