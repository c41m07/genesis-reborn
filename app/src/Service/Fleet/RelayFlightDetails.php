<?php
declare(strict_types=1);

namespace App\Service\Fleet;

use App\Entity\{Fleet, PlayerUniverse, SolarSystem};
use App\Repository\{FleetWatchRepository, GameRepository};
use App\Service\Guild\GuildCommandSortieDeparture;
use App\Service\Player\LeaderboardService;

final readonly class RelayFlightDetails
{
    public function __construct(
        private FleetWatchRepository $watch,
        private GameRepository $game,
        private LeaderboardService $scores,
    ) {}

    /** Seuls les vols détectés par la cible et couverts par le Relais entrent ici. */
    public function approach(Fleet $fleet): array
    {
        $fromHall = $fleet->mission === GuildCommandSortieDeparture::MISSION;
        return [
            'id' => $fleet->id,
            'mission' => $fleet->mission,
            'originSystem' => $fromHall ? ($fleet->navigation['origin'][0] ?? null) : $fleet->homePlanet->solarSystem->id,
            'originPosition' => $fromHall ? 0 : $fleet->homePlanet->position,
            'originName' => $fromHall ? null : $fleet->homePlanet->name,
        ];
    }

    /** Projette uniquement les étapes découvertes et les deux totaux de chaque vol autorisé. */
    public function summaries(PlayerUniverse $viewer, array $routes): array
    {
        $systemIds = array_merge(array_column($routes, 'originSystem'), array_column($routes, 'destinationSystem'));
        $systems = $this->watch->knownRouteSystems($viewer, array_unique(array_filter($systemIds)));
        $ships = $this->game->shipsByFleet(array_column($routes, 'id'));
        $details = [];
        foreach ($routes as $route) {
            $id = $route['id'];
            $fromHall = $route['mission'] === GuildCommandSortieDeparture::MISSION;
            $details[$id] = $this->scores->fleetStrength($viewer->universe, $ships[$id] ?? []) + [
                'mission' => FleetVisibility::MISSIONS[$route['mission']],
                'origin' => $this->place($systems[$route['originSystem']] ?? null, $route['originName'] ?? 'Hall de guilde', (int) $route['originPosition']),
                'destination' => $this->place($systems[$route['destinationSystem'] ?? 0] ?? null, $route['destinationName'] ?? '', (int) ($route['destinationPosition'] ?? 0)),
            ];
            // Une sortie révèle la nature de son point de départ, même si sa position est inconnue.
            if ($fromHall && $details[$id]['origin'] === null) {
                $details[$id]['origin'] = 'Hall de guilde · position inconnue';
            }
        }
        return $details;
    }

    private function place(?SolarSystem $system, string $name, int $position): ?string
    {
        if (!$system) {
            return null;
        }
        $coordinates = $system->galaxy->coordinateCode().':'.$system->number();
        if ($position > 0) {
            $coordinates .= ':'.$position;
        }
        return $name.' · '.$coordinates;
    }
}
