<?php

declare(strict_types=1);

namespace App\Service\Market;

use App\Entity\{Planet, PlayerUniverse};
use App\Repository\ResourceMarketRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class MarketStationSelection
{
    public function __construct(private ResourceMarketRepository $markets) {}

    /** @param list<Planet> $colonies */
    public function forPage(PlayerUniverse $member, array $colonies, Request $request): array
    {
        $stations = $this->markets->stations($member->universe);
        $owned = array_column($colonies, null, 'id');
        $selected = $request->query->getInt('planet', $request->query->getInt('colony', (int) $request->getSession()->get('selected_planet_'.$member->id, 0)));
        $planet = $owned[$selected] ?? ($colonies[0] ?? null);
        $local = $planet?->solarSystem->galaxy->id;
        $station = $request->query->getInt('station', isset($stations[$local]) ? $local : 0);
        if (!isset($stations[$station])) {
            throw new NotFoundHttpException('Station inaccessible dans cet univers.');
        }
        $labels = [];
        foreach ($stations as $key => $galaxy) {
            $labels[$key] = $key === 0 ? MarketTerms::COORDINATE : $galaxy->coordinateCode().':0:0';
        }
        return [
            'station' => $station, 'stationLabels' => $labels, 'stationCoordinate' => $labels[$station],
            'stationParams' => count($stations) > 1 ? ['station' => $station, 'planet' => $planet?->id] : [],
            'selectedColony' => $planet, 'stationGalaxy' => $stations[$station],
        ];
    }
}
