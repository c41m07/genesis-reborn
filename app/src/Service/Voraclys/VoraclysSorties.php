<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{Fleet, FleetShip, GameEvent, Planet, PlayerDiscovery, PlayerUniverse, SolarSystem};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Player\RelationResolver;
use Psr\Clock\ClockInterface;

final readonly class VoraclysSorties
{
    public const ASSAULT = 'voraclys_assault';
    public const DEFEND = 'voraclys_defend';
    public const INTERCEPT = 'voraclys_intercept';
    public const MISSIONS = [self::ASSAULT, self::DEFEND, self::INTERCEPT];
    public const PHASES = [
        'resting' => 'Dans le système', 'migrating' => 'En migration', 'assault' => 'Premier assaut', 'pursuit' => 'En poursuite',
        'siege' => 'Siège de la colonie', 'moult' => 'Dernière défense', 'cocoon' => 'Cocon en orbite',
        'defeated' => 'Voraclys vaincu', 'devoured' => 'Colonie dévorée', 'withdrawn' => 'Voraclys s’est retiré',
    ];
    public const ACTIVE_PHASES = ['assault', 'pursuit', 'siege', 'moult', 'cocoon'];

    public function __construct(private GameRepository $game, private GameCatalog $catalog, private RelationResolver $relations, private ClockInterface $clock, private VoraclysRoaming $roaming) {}

    public function visible(GameEvent $event, PlayerUniverse $member): bool
    {
        $state = $event->parameters['voraclys'] ?? null;
        return is_array($state) && isset($event->parameters['guided_key']) && $event->type === 'special'
            && $event->universe?->id === $member->universe->id && $event->visibleToPlayers
            && in_array($event->status, ['planned', 'active'], true)
            && $event->startsAt <= $this->clock->now()
            && ($event->endsAt > $this->clock->now() || in_array($state['phase'] ?? '', self::ACTIVE_PHASES, true));
    }

    public static function isTarget(GameEvent $event, Planet $planet): bool
    {
        $state = $event->parameters['voraclys'];
        return $planet->owner?->isPlayerControlled() && $planet->owner->id === $state['initiator']
            && $planet->owner->universe->id === $event->universe->id && $planet->solarSystem->galaxy->universe->id === $event->universe->id
            && $planet->acquisitionKey() === $state['target_acquisition'] && $planet->solarSystem->id === $state['target_system']
            && $planet->solarSystem->galaxy->id === $state['target_galaxy'];
    }

    /** Le propriétaire voit la poursuite dès le départ et jusqu’à l’heure d’impact. */
    public function incomingPursuits(PlayerUniverse $viewer, \DateTimeImmutable $now): array
    {
        $hunts = [];
        foreach ($this->game->activeVoraclys($viewer, $now, pursuingMember: true) as $appearance) {
            $planet = $this->targetFor($viewer, $appearance);
            $state = $appearance->parameters['voraclys'];
            $impact = $state['impact_at'] ?? $state['due'] ?? null;
            if ($planet?->owner?->id !== $viewer->id || !$impact || $impact <= $now->getTimestamp() || $planet->solarSystem->id !== $state['target_system']) {
                continue;
            }
            $hunts[] = [
                'id' => 'voraclys-'.$appearance->id, 'appearance' => $appearance->id, 'status' => 'traveling',
                'mission' => 'voraclys_pursuit', 'missionLabel' => 'Poursuite de Voraclys', 'ownerName' => 'Voraclys',
                'originName' => 'Lieu du premier assaut', 'originCoordinates' => null, 'destinationPlanetId' => $planet->id,
                'galaxy' => $planet->solarSystem->galaxy->id, 'system' => $planet->solarSystem->id,
                'destinationName' => $planet->name, 'destinationCoordinates' => $planet->coordinates(),
                'departureAt' => isset($state['started_at']) ? (new \DateTimeImmutable('@'.$state['started_at']))->format(DATE_ATOM) : null,
                'arrivalAt' => (new \DateTimeImmutable('@'.$impact))->format(DATE_ATOM),
            ];
        }
        return $hunts;
    }

    /** Le public connaît le système menacé. La colonie précise et son chantier sont réservés au propriétaire ou à un allié qui l’a explorée. */
    public function targetFor(PlayerUniverse $member, GameEvent $event): ?Planet
    {
        $planet = $this->threatenedPlanet($member, $event);
        return $planet && $this->canDefend($member, $planet) ? $planet : null;
    }

    /** Seul le système d’approche est une destination publique. */
    public function interceptionSystem(PlayerUniverse $member, GameEvent $event): ?SolarSystem
    {
        $state = $event->parameters['voraclys'] ?? [];
        if (!$member->isPlayerControlled() || empty($state['rules']['interception']) || ($state['phase'] ?? '') !== 'pursuit'
            || ($state['impact_at'] ?? 0) <= $this->clock->now()->getTimestamp()) {
            return null;
        }
        $planet = $this->threatenedPlanet($member, $event);
        return $planet && $planet->solarSystem->id === ($state['target_system'] ?? null) ? $planet->solarSystem : null;
    }

    private function threatenedPlanet(PlayerUniverse $member, GameEvent $event): ?Planet
    {
        if (!$this->visible($event, $member)) {
            return null;
        }
        $state = $event->parameters['voraclys'];
        if (!isset($state['target']) || in_array($state['phase'], ['resting', 'assault'], true)) {
            return null;
        }
        $planet = $this->game->find(Planet::class, $state['target']);
        if (!$planet instanceof Planet || $planet->solarSystem->galaxy->universe->id !== $member->universe->id
            || $planet->owner === null || $planet->owner->id !== ($state['initiator'] ?? null)
            || $planet->acquisitionKey() !== ($state['target_acquisition'] ?? null)) {
            return null;
        }
        return $planet;
    }

    public static function missionForPhase(string $phase): ?string
    {
        return match ($phase) {
            'resting', 'assault' => self::ASSAULT,
            'pursuit', 'siege', 'cocoon', 'moult' => self::DEFEND,
            default => null,
        };
    }

    public function canDefend(PlayerUniverse $member, Planet $planet): bool
    {
        if (!$member->isPlayerControlled() || !$planet->owner?->isPlayerControlled()
            || $planet->owner->universe->id !== $member->universe->id
            || $planet->solarSystem->galaxy->universe->id !== $member->universe->id) {
            return false;
        }
        return $planet->owner->id === $member->id || ($this->relations->allied($member, $planet->owner)
            && $this->game->one(PlayerDiscovery::class, ['playerUniverse' => $member, 'solarSystem' => $planet->solarSystem]) !== null);
    }

    /** Le système de départ de l’initiateur ne devient un repère public qu’une fois la poursuite déclarée. */
    public static function publicCoordinates(array $state): array
    {
        if (isset($state['started_at'], $state['target_system'], $state['target_galaxy'])) {
            return ['system' => $state['target_system'], 'galaxy' => $state['target_galaxy']];
        }
        return ['system' => $state['contact_system'] ?? $state['system'], 'galaxy' => $state['galaxy']];
    }

    public function destination(PlayerUniverse $member, Planet $origin, string $mission, GameEvent $event): SolarSystem|Planet
    {
        if (!$this->visible($event, $member) || empty($event->parameters['voraclys']['rules'])) {
            throw new \DomainException('Cette apparition n’accepte pas de flotte.');
        }
        $state = $event->parameters['voraclys'];
        if ($mission === self::ASSAULT && self::missionForPhase($state['phase']) === $mission) {
            $position = $this->roaming->at($event, $this->clock->now());
            if ($position['phase'] === 'migrating') {
                throw new \DomainException('Voraclys est en migration. Les assauts rouvrent à son arrivée.');
            }
            $system = $this->game->find(SolarSystem::class, $position['system']);
            if ($system instanceof SolarSystem && $system->galaxy->universe->id === $member->universe->id && $system->galaxy->id === $state['galaxy']) {
                return $system;
            }
        }
        if ($mission === self::INTERCEPT) {
            $system = $this->interceptionSystem($member, $event);
            if ($system !== null) {
                return $system;
            }
        }
        if ($mission === self::DEFEND && self::missionForPhase($state['phase']) === $mission) {
            $target = $this->targetFor($member, $event);
            if ($target !== null) {
                return $target;
            }
        }
        throw new \DomainException('Cette destination n’accepte plus votre flotte. Consultez la situation de Voraclys.');
    }

    public static function allows(array $definition, string $mission): bool
    {
        $role = $mission === self::DEFEND ? 'defend' : 'attack';
        return ($definition['mobile'] ?? true) && (!isset($definition['allowed_missions']) || in_array($role, $definition['allowed_missions'], true));
    }

    /** @return list<array{slug:string,tier:string,label:string,quantity:int}> */
    public function available(PlayerUniverse $member, Planet $origin, string $mission): array
    {
        if ($origin->owner?->id !== $member->id || $origin->solarSystem->galaxy->universe->id !== $member->universe->id) {
            return [];
        }
        $idle = $this->game->one(Fleet::class, ['playerUniverse' => $member, 'homePlanet' => $origin, 'status' => 'idle']);
        $available = [];
        if ($idle) {
            foreach ($this->game->all(FleetShip::class, ['fleet' => $idle], ['slug' => 'ASC', 'tier' => 'ASC']) as $row) {
                $ship = $this->catalog->getTierForUniverse($member->universe, 'ships', $row->slug, $row->tier);
                if ($row->quantity > 0 && self::allows($ship, $mission)) {
                    $available[] = ['slug' => $row->slug, 'tier' => $row->tier, 'label' => $ship['label'], 'quantity' => $row->quantity];
                }
            }
        }
        return $available;
    }

    /** Estimation pour les forces du devis seules. Les renforts et les pertes peuvent changer la classe visée au round réel. */
    private function breathEstimate(GameEvent $event, array $ships): ?array
    {
        if ($event->parameters['voraclys']['phase'] === 'cocoon') {
            return null;
        }
        $values = $counts = [];
        foreach ($ships as $ship) {
            $slug = $ship['slug'];
            $counts[$slug] = ($counts[$slug] ?? 0) + $ship['quantity'];
            $values[$slug] = ($values[$slug] ?? 0) + $ship['quantity'] * array_sum($this->catalog->costs($ship));
        }
        $slug = VoraclysCombat::dominantClass($values);
        if ($slug === null) {
            return null;
        }
        $model = $this->catalog->getForUniverse($event->universe, 'ships', $slug);
        return ['label' => $model['label'], 'count' => $counts[$slug],
            'loss' => VoraclysCombat::breathLoss($counts[$slug], $event->parameters['voraclys']['rules']['breath_percent'])];
    }

    public function review(GameEvent $event, Planet $origin, array $quote): array
    {
        $state = $event->parameters['voraclys'];
        return [
            'breath' => $this->breathEstimate($event, $quote['movement_ships']),
            'origin' => $origin->acquisitionKey(), 'phase' => $state['phase'], 'bite' => $state['bite'] ?? 0,
            'deadline' => $state['bite_due'] ?? $state['impact_at'] ?? null, 'target' => $quote['target']->id, 'rules' => $state['rules'],
            'composition' => $quote['composition'], 'seconds' => $quote['seconds'],
            'total_fuel' => $quote['total_fuel'], 'planet_fuel' => $quote['planet_fuel'],
        ] + (isset($state['current_rules_revision']) ? ['rules_revision' => $state['current_rules_revision']] : []);
    }
}
