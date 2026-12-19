<?php

declare(strict_types=1);

namespace App\Service\Fleet;

use App\Entity\{Galaxy, Universe};
use App\Entity\{Planet, PlayerUniverse, SolarSystem};
use App\Repository\GameRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class IntergalacticDeparturePolicy
{
    public const DEFAULT_DISTANCE = 2_000;
    public const TECHNOLOGY = 'intergalactic_navigation';
    public const SETTING = 'intergalactic_corridors';

    public function __construct(
        private GameRepository $repo,
        #[Autowire('%env(bool:INTERGALACTIC_DEPARTURES_ENABLED)%')]
        private bool $enabled,
    ) {
    }

    public function enabledIn(Universe $universe): bool
    {
        return $universe->featureEnabled(Universe::NAVIGATION, $this->enabled);
    }

    /** À appeler aussi sous verrou d’univers, avant débit. Les vols existants n’en dépendent pas. */
    public function corridor(PlayerUniverse $member, Planet $origin, Planet|SolarSystem $target, string $mission, bool $jump): ?array
    {
        $from = $origin->solarSystem->galaxy;
        $destination = $target instanceof Planet ? $target->solarSystem : $target;
        $to = $destination->galaxy;
        if ($from->universe->id !== $member->universe->id || $to->universe->id !== $member->universe->id) {
            throw new \DomainException('Destination inaccessible dans cet univers.');
        }
        if ($from->id === $to->id) {
            return null;
        }
        if (!$this->enabledIn($member->universe)) {
            throw new \DomainException('La navigation intergalactique est désactivée dans cet univers.');
        }

        // Le trajet classique s'applique aux attaques ; aucun nouveau droit pour les autres missions militaires.
        if ($jump || !in_array($mission, ['explore', 'colonize', 'transport', 'station', 'attack'], true)) {
            throw new \DomainException('Cette mission ne peut pas emprunter de corridor intergalactique.');
        }
        if (in_array($mission, ['transport', 'station'], true) && (!$target instanceof Planet || $target->owner?->id !== $member->id)) {
            throw new \DomainException('Les transferts intergalactiques sont réservés à vos propres colonies.');
        }

        return $this->researchedConnection($from, $to, $this->repo->technologyLevel($member, self::TECHNOLOGY, 'basic'));
    }

    public function researchedConnection(Galaxy $from, Galaxy $to, int $level): array
    {
        if ($level < 1) {
            throw new \DomainException('Terminez la recherche Navigation intergalactique pour emprunter ce corridor.');
        }

        return $this->connection($from, $to) + ['navigation_level' => $level];
    }

    /** Les références de systèmes du registre historique identifient la paire de galaxies. */
    public function connection(Galaxy $from, Galaxy $to): array
    {
        if (!$from->id || !$to->id || $from->id === $to->id || $from->universe->id !== $to->universe->id) {
            throw new \DomainException('Paire de galaxies invalide.');
        }
        $near = min($from->id, $to->id);
        $far = max($from->id, $to->id);
        $settings = $from->universe->gameSettings[self::SETTING] ?? [];
        if (!is_array($settings) || !array_is_list($settings)) {
            throw new \DomainException('Le registre des corridors est invalide.');
        }
        $match = null;
        foreach ($settings as $definition) {
            if (!is_array($definition) || !is_int($definition['first_system_id'] ?? null) || !is_int($definition['second_system_id'] ?? null)) {
                throw new \DomainException('Le registre des corridors est invalide.');
            }
            $first = $this->repo->find(SolarSystem::class, $definition['first_system_id']);
            $second = $this->repo->find(SolarSystem::class, $definition['second_system_id']);
            if (!$first instanceof SolarSystem || !$second instanceof SolarSystem
                || $first->galaxy->universe->id !== $from->universe->id || $second->galaxy->universe->id !== $from->universe->id) {
                throw new \DomainException('Un corridor possède un système de passage invalide.');
            }
            if (min($first->galaxy->id, $second->galaxy->id) !== $near || max($first->galaxy->id, $second->galaxy->id) !== $far) {
                continue;
            }
            if ($match !== null || ($definition['open'] ?? false) !== true) {
                throw new \DomainException('Aucun corridor intergalactique n’est ouvert entre ces galaxies.');
            }
            $match = $definition;
        }

        // Une paire sans réglage historique dispose d’un passage direct et symétrique.
        return [
            'id' => $match === null ? ($near << 31) + $far : ($match['id'] ?? null),
            'revision' => $match === null ? 1 : ($match['revision'] ?? null),
            'near' => IntergalacticNavigation::gate($near),
            'far' => IntergalacticNavigation::gate($far),
            'distance' => $match === null ? self::DEFAULT_DISTANCE : ($match['distance'] ?? null),
        ];
    }
}
