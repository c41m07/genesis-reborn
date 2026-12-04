<?php

declare(strict_types=1);

namespace App\Service\Fleet;

use App\Entity\{Planet, PlayerUniverse, SolarSystem};
use App\Repository\GameRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class IntergalacticDeparturePolicy
{
    public const TECHNOLOGY = 'intergalactic_navigation';
    public const SETTING = 'intergalactic_corridors';

    public function __construct(
        private GameRepository $repo,
        #[Autowire('%env(bool:INTERGALACTIC_DEPARTURES_ENABLED)%')]
        public bool $enabled,
    ) {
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
        if (!$this->enabled) {
            throw new \DomainException('Les voyages inter-galaxies ne sont pas encore définis.');
        }

        // Le trajet classique s'applique aux attaques ; aucun nouveau droit pour les autres missions militaires.
        if ($jump || !in_array($mission, ['explore', 'colonize', 'transport', 'station', 'attack'], true)) {
            throw new \DomainException('Cette mission ne peut pas emprunter de corridor intergalactique.');
        }
        if (in_array($mission, ['transport', 'station'], true) && (!$target instanceof Planet || $target->owner?->id !== $member->id)) {
            throw new \DomainException('Les transferts intergalactiques sont réservés à vos propres colonies.');
        }

        $settings = $member->universe->gameSettings[self::SETTING] ?? [];
        $matches = [];
        foreach (is_array($settings) ? $settings : [] as $definition) {
            if (!is_array($definition) || ($definition['open'] ?? false) !== true
                || !is_int($definition['first_system_id'] ?? null) || !is_int($definition['second_system_id'] ?? null)) {
                continue;
            }
            $first = $this->repo->find(SolarSystem::class, $definition['first_system_id']);
            $second = $this->repo->find(SolarSystem::class, $definition['second_system_id']);
            if (!$first instanceof SolarSystem || !$second instanceof SolarSystem
                || $first->galaxy->universe->id !== $member->universe->id || $second->galaxy->universe->id !== $member->universe->id) {
                continue;
            }
            if (($first->galaxy->id !== $from->id || $second->galaxy->id !== $to->id)
                && ($first->galaxy->id !== $to->id || $second->galaxy->id !== $from->id)) {
                continue;
            }
            $matches[] = [
                'id' => $definition['id'] ?? null,
                'revision' => $definition['revision'] ?? null,
                'distance' => $definition['distance'] ?? null,
                'near' => $this->coords($first),
                'far' => $this->coords($second),
            ];
        }
        if (count($matches) !== 1) {
            throw new \DomainException('Aucun corridor intergalactique n’est ouvert entre ces galaxies.');
        }
        if ($this->repo->technologyLevel($member, self::TECHNOLOGY, 'basic') < 1) {
            throw new \DomainException('Terminez la recherche Navigation intergalactique pour emprunter ce corridor.');
        }

        return $matches[0];
    }

    private function coords(SolarSystem $system): array
    {
        return [$system->id, $system->galaxy->id, $system->coordX, $system->coordY, null];
    }
}
