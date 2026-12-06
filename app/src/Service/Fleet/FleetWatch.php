<?php

declare(strict_types=1);

namespace App\Service\Fleet;

use App\Entity\{Planet, PlayerUniverse};
use App\Repository\FleetWatchRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Player\RelationResolver;
use App\Service\Voraclys\VoraclysSorties;
use Psr\Clock\ClockInterface;

final readonly class FleetWatch
{
    public const MOVEMENT_LIMIT = 24;

    public function __construct(private FleetWatchRepository $repo, private AttackDetection $radar,
        private RelationResolver $relations, private GameCatalog $catalog, private ClockInterface $clock, private VoraclysSorties $hunts,
        private RelayFlightDetails $details) {}

    /** La lecture n’enregistre aucune découverte. Le relais partage le préavis du joueur attaqué. */
    public function active(PlayerUniverse $viewer, ?array $incoming = null): array
    {
        return $this->read($viewer, $incoming, 0, false)['alerts'];
    }

    /** Un seul contrôle du relais pour les menaces et les informations du même écran. */
    public function read(PlayerUniverse $viewer, ?array $incoming = null, int $movementLimit = self::MOVEMENT_LIMIT, bool $showDetails = true): array
    {
        $now = $this->clock->now();
        if (!$viewer->isPlayerControlled() || $viewer->player->lockedAt !== null || !$viewer->universe->isAccessible($now)) {
            return ['alerts' => [], 'movements' => [], 'limited' => false];
        }
        $relay = $this->catalog->forUniverse($viewer->universe)['features']['guilds_enabled']
            ? $this->repo->relayMembers($viewer) : [];
        $owners = array_unique([$viewer->id, ...$relay]);
        $orbit = [];
        $alliedOrbit = [];
        $orbitSince = [];
        $allies = [];
        foreach ($this->repo->stationed($now, $viewer) as $fleet) {
            $planet = $fleet->destination;
            $orbit[$planet->id] ??= $fleet->id;
            if ($fleet->departureAt && (!isset($orbitSince[$planet->id]) || $fleet->departureAt < $orbitSince[$planet->id])) {
                $orbitSince[$planet->id] = $fleet->departureAt;
            }
            $host = $planet->owner;
            if ($host && ($allies[$host->id] ??= $this->relations->allied($viewer, $host))) {
                $alliedOrbit[$planet->id] = true;
            }
        }
        $approaches = $this->repo->approaches($viewer, $owners, array_keys($alliedOrbit));
        $hosts = [];
        foreach ($approaches as $fleet) {
            $host = $fleet->destination->owner;
            $hosts[$host->id] = $host;
        }
        $levels = $this->radar->levels(array_values($hosts));
        $rows = [];
        $relayRoutes = [];
        foreach ($approaches as $fleet) {
            $planet = $fleet->destination;
            $host = $planet->owner;
            $level = $levels[$host->id] ?? 0;
            if (!$this->radar->detected($fleet, $now, $level)) {
                continue;
            }
            $target = $this->target($viewer, $planet, $orbit, $relay, true);
            if ($showDetails && $target['relay']) {
                $relayRoutes[] = $this->details->approach($fleet);
            }
            $rows[] = $target + [
                'attacker' => $fleet->playerUniverse->getDisplayName(),
                'flight' => $fleet->id, 'battle' => null, 'arrival' => $fleet->arrivalAt->format(DATE_ATOM),
                'detectedAt' => $this->radar->visibleFrom($fleet, $level)->format(DATE_ATOM),
            ];
        }
        foreach ($this->repo->battles($viewer, $owners, array_keys($orbit)) as $event) {
            $planet = $event->planet;
            // Une orbite neutre commencée après l’ouverture ne signale pas rétroactivement le combat.
            if (!in_array($planet->owner?->id, $owners, true) && !isset($alliedOrbit[$planet->id])
                && (!isset($orbitSince[$planet->id]) || $orbitSince[$planet->id] > $event->startedAt)) {
                continue;
            }
            $rows[] = $this->target($viewer, $planet, $orbit, $relay, isset($alliedOrbit[$planet->id])) + [
                'attacker' => null, 'flight' => null, 'battle' => $event->id, 'arrival' => null, 'detectedAt' => null,
            ];
        }
        foreach ($incoming ?? $this->hunts->incomingPursuits($viewer, $now) as $contact) {
            if ($contact['mission'] !== 'voraclys_pursuit') {
                continue;
            }
            $rows[] = [
                'appearance' => $contact['appearance'], 'planet' => $contact['destinationPlanetId'], 'name' => $contact['destinationName'],
                'coordinates' => $contact['destinationCoordinates'], 'system' => $contact['system'], 'galaxy' => $contact['galaxy'],
                'own' => true, 'relay' => false, 'canDefend' => false, 'owner' => null, 'orbit' => null,
                'attacker' => 'Voraclys', 'flight' => null, 'battle' => null, 'arrival' => $contact['arrivalAt'], 'detectedAt' => $contact['departureAt'],
            ];
        }
        $systems = array_unique(array_column(array_filter($rows, static fn (array $row) => $row['canDefend']), 'system'));
        $discovered = $systems ? $this->repo->discovered($viewer, $systems) : [];
        foreach ($rows as &$row) {
            $row['exploreFirst'] = $row['canDefend'] && !isset($discovered[$row['system']]);
        }
        unset($row);
        usort($rows, static fn (array $a, array $b) => ($b['own'] <=> $a['own']) ?: strcmp($a['arrival'] ?? '', $b['arrival'] ?? ''));
        $movements = $relay && $movementLimit > 0 ? $this->repo->relayMovements($viewer, $now, $movementLimit + 1) : [];
        $limited = count($movements) > $movementLimit;
        if ($limited) {
            array_pop($movements);
        }
        $summaries = $showDetails ? $this->details->summaries($viewer, [...$relayRoutes, ...$movements]) : [];
        foreach ($rows as &$row) {
            if ($row['relay'] && isset($summaries[$row['flight']])) {
                $row['details'] = $summaries[$row['flight']];
            }
        }
        unset($row);
        $visibleMovements = [];
        foreach ($movements as $movement) {
            $visibleMovements[] = [
                'commander' => $movement['commander'],
                'host' => $movement['host'],
                'arrival' => $movement['arrival'],
            ] + ($summaries[$movement['id']] ?? []);
        }
        return ['alerts' => $rows, 'movements' => $visibleMovements, 'limited' => $limited];
    }

    private function target(PlayerUniverse $viewer, Planet $planet, array $orbit, array $relay, bool $allied): array
    {
        $host = $planet->owner;
        $system = $planet->solarSystem;
        $own = $host?->id === $viewer->id;
        $guild = in_array($host?->id, $relay, true);
        return ['planet' => $planet->id, 'name' => $planet->name, 'coordinates' => $planet->coordinates(),
            'system' => $system->id, 'galaxy' => $system->galaxy->id, 'owner' => $host?->getDisplayName(),
            'own' => $own, 'relay' => $guild, 'canDefend' => !$own && ($guild || $allied),
            'orbit' => $orbit[$planet->id] ?? null];
    }
}
