<?php

declare(strict_types=1);

namespace App\Service\Universe;

use App\Entity\{AdminAuditLog, Galaxy, Player, SolarSystem, Universe};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Fleet\IntergalacticDeparturePolicy;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class UniverseExpansionService
{
    public function __construct(
        private readonly GameManager $manager,
        private readonly GameRepository $repo,
        private readonly UniverseMapGenerator $mapGenerator,
        private readonly ClockInterface $clock,
        private readonly IntergalacticDeparturePolicy $departures,
        private readonly UniverseStartingGalaxies $startingGalaxies,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
    ) {
    }

    public function canOpen(Universe $universe): bool
    {
        // En production, un univers ancien requiert un choix enregistré avant son premier agrandissement.
        $legacy = in_array($this->environment, ['dev', 'test'], true) && $this->departures->enabledIn($universe);
        return $universe->featureEnabled(Universe::NAVIGATION, $legacy);
    }

    /** @return list<Galaxy> */
    public function sourceGalaxies(Universe $universe): array
    {
        return $this->repo->galaxiesForExpansion($universe, false);
    }

    public function preview(Universe $universe, int $systems, ?int $originGalaxyId = null): GalaxyExpansionPlan
    {
        return $this->makePlan($universe, $systems, $originGalaxyId, false);
    }

    private function makePlan(Universe $universe, int $systems, ?int $originGalaxyId, bool $underLock): GalaxyExpansionPlan
    {
        if ($systems < 1 || $systems > UniverseMapGenerator::MAX_SYSTEMS_PER_GALAXY) {
            throw new \DomainException('Choisis entre 1 et 100 systèmes.');
        }
        if ($universe->id === null || !$universe->isAccessible($this->clock->now())) {
            throw new \DomainException('Seul un univers ouvert peut être agrandi.');
        }

        $galaxies = $this->repo->galaxiesForExpansion($universe, $underLock);
        $nextIndex = count($galaxies);
        $rows = [];
        $origin = null;
        foreach ($galaxies as $galaxy) {
            $code = strtoupper($galaxy->coordinateCode());
            if (preg_match('/^[A-E]$/D', $code)) {
                $nextIndex = max($nextIndex, ord($code) - ord('A') + 1);
            }
            $rows[] = [$galaxy->id, $galaxy->name];
            if ($originGalaxyId === $galaxy->id || ($originGalaxyId === null && count($galaxies) === 1)) {
                $origin = $galaxy;
            }
        }
        if ($nextIndex >= UniverseMapGenerator::MAX_GALAXIES) {
            throw new \DomainException('Aucune nouvelle position disponible parmi les cinq galaxies autorisées.');
        }
        if (!$origin instanceof Galaxy) {
            throw new \DomainException('Choisis une galaxie de raccordement dans cet univers.');
        }
        // Vérifier également l’extrémité de départ quand l’univers a déjà été agrandi.
        $startingOrder = $this->startingGalaxyIds($universe, $rows);
        $corridors = $this->corridors($universe);
        if ($this->canOpen($universe) && !in_array($origin->id, $this->startingGalaxies->reachableInOrder($universe, $startingOrder), true)) {
            throw new \DomainException('La galaxie de raccordement n’est pas joignable depuis la première galaxie de départ.');
        }
        $originSystems = $this->repo->all(SolarSystem::class, ['galaxy' => $origin]);
        $originGrid = [];
        foreach ($originSystems as $system) {
            $originGrid[$system->id] = [$system->coordX, $system->coordY];
        }
        if ($originGrid === []) {
            throw new \DomainException('La galaxie de raccordement ne contient pas de système.');
        }
        $originSystemId = $this->centralKey($originGrid);
        $destinationGrid = [];
        for ($index = 0; $index < $systems; ++$index) {
            $destinationGrid[$index + 1] = UniverseMapGenerator::systemCoordinates($index);
        }
        $destinationSystemNumber = $this->centralKey($destinationGrid);
        $galaxyName = UniverseMapGenerator::galaxyName($nextIndex);

        // L’empreinte porte sur les entrées de la décision, pas seulement sur le prochain nom de galaxie.
        $revision = hash('sha256', serialize([
            $universe->id, $rows, $corridors, $universe->gameSettings[Universe::STARTING_GALAXY_ORDER] ?? null,
            'central-gates-v1', $origin->id, $originGrid, $systems, $destinationSystemNumber, IntergalacticDeparturePolicy::DEFAULT_DISTANCE,
        ]));

        return new GalaxyExpansionPlan(
            $universe->id, $galaxyName, $systems, count($galaxies), $revision,
            $origin->id, $originSystemId, $origin->coordinateCode().':0',
            $destinationSystemNumber, substr($galaxyName, -1).':0',
            IntergalacticDeparturePolicy::DEFAULT_DISTANCE,
        );
    }

    public function appendGalaxy(GalaxyExpansionPlan $confirmed, Player $actor): Galaxy
    {
        // Le verrou doit précéder toute lecture de la carte, sans instantané MariaDB préexistant.
        if ($this->manager->isInTransaction()) {
            throw new \LogicException('L’extension galactique doit ouvrir sa propre transaction.');
        }
        $result = $this->manager->transaction(function () use ($confirmed, $actor): Galaxy|\DomainException {
            $universe = $this->repo->lockUniverse($confirmed->universeId);
            if (!$universe instanceof Universe) {
                return new \DomainException('Univers introuvable.');
            }
            if (!$this->canOpen($universe)) {
                return new \DomainException('L’ouverture de galaxies est indisponible pour cet univers.');
            }
            $this->manager->lockCurrent($actor);
            if ($actor->lockedAt !== null || !in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
                return new \DomainException('Seul un administrateur actif peut ouvrir une galaxie.');
            }
            try {
                $current = $this->makePlan($universe, $confirmed->systems, $confirmed->originGalaxyId, true);
            } catch (\DomainException $error) {
                return $error;
            }
            if (!hash_equals($current->mapRevision, $confirmed->mapRevision)) {
                return new \DomainException('La carte a changé depuis cet aperçu. Génère un nouvel aperçu.');
            }
            $galaxies = $this->repo->galaxiesForExpansion($universe, true);
            $startingOrder = $this->startingGalaxyIds($universe, array_map(
                static fn (Galaxy $galaxy): array => [$galaxy->id, $galaxy->name], $galaxies,
            ));
            $corridors = $universe->gameSettings[IntergalacticDeparturePolicy::SETTING] ?? [];

            // Aucun « brouillon » de galaxie : carte, corridor jouable, placement et journal deviennent visibles ensemble.
            $galaxy = $this->mapGenerator->createGalaxy($universe, $current->galaxyName, $current->systems);
            $this->manager->flush();
            [$x, $y] = UniverseMapGenerator::systemCoordinates($current->destinationSystemNumber - 1);
            $destination = $this->repo->one(SolarSystem::class, ['galaxy' => $galaxy, 'coordX' => $x, 'coordY' => $y]);
            if (!$destination instanceof SolarSystem || $destination->id === null) {
                throw new \LogicException('Système d’ancrage introuvable après génération.');
            }
            $market = $this->repo->one(\App\Entity\ResourceMarket::class, ['universe' => $universe, 'station' => 0]);
            if ($market !== null) {
                $this->manager->save($market->forNewGalaxy($galaxy->id, $this->clock->now()));
            }
            $corridor = [
                'id' => 1 + max([0, ...array_column($corridors, 'id')]),
                'revision' => 1,
                'first_system_id' => $current->originSystemId,
                'second_system_id' => $destination->id,
                'distance' => $current->distance,
                'open' => true,
            ];
            $universe->gameSettings[IntergalacticDeparturePolicy::SETTING] = [...$corridors, $corridor];
            $universe->gameSettings[Universe::STARTING_GALAXY_ORDER] = [...$startingOrder, $galaxy->id];

            $entry = new AdminAuditLog();
            $entry->actor = $actor;
            $entry->action = 'universe_galaxy_opened';
            $entry->targetType = 'universe';
            $entry->targetId = $universe->id;
            $entry->createdAt = $this->clock->now();
            $entry->details = [
                'galaxy_id' => $galaxy->id, 'galaxy_name' => $galaxy->name, 'systems' => $current->systems,
                'corridor' => $corridor, 'origin_coordinates' => $current->originCoordinates,
                'destination_coordinates' => $current->destinationCoordinates,
            ];
            $this->manager->save($entry);

            return $galaxy;
        });
        if ($result instanceof \DomainException) {
            throw $result;
        }

        return $result;
    }

    /** @param array<int, array{int, int}> $points */
    private function centralKey(array $points): int
    {
        $columns = array_column($points, 0);
        $rows = array_column($points, 1);
        $centerX = (min($columns) + max($columns)) / 2;
        $centerY = (min($rows) + max($rows)) / 2;
        $best = null;
        $distance = INF;
        foreach ($points as $key => [$x, $y]) {
            $candidateDistance = ($x - $centerX) ** 2 + ($y - $centerY) ** 2;
            if ($candidateDistance < $distance || ($candidateDistance === $distance && $key < $best)) {
                $best = $key;
                $distance = $candidateDistance;
            }
        }

        return $best;
    }

    /** @param list<array{int, string}> $galaxies @return list<int> */
    private function startingGalaxyIds(Universe $universe, array $galaxies): array
    {
        $known = array_column($galaxies, 0);
        $order = $universe->gameSettings[Universe::STARTING_GALAXY_ORDER] ?? $known;
        if (!is_array($order) || !array_is_list($order) || $order === [] || count($order) !== count(array_unique($order, SORT_REGULAR))) {
            throw new \DomainException('L’ordre des galaxies de départ est incohérent.');
        }
        foreach ($order as $id) {
            if (!is_int($id) || !in_array($id, $known, true)) {
                throw new \DomainException('L’ordre des galaxies de départ est incohérent.');
            }
        }

        return $order;
    }

    /** @return list<array{id:int,revision:int,first_system_id:int,second_system_id:int,distance:int|float,open:bool}> */
    private function corridors(Universe $universe): array
    {
        $definitions = $universe->gameSettings[IntergalacticDeparturePolicy::SETTING] ?? [];
        if (!is_array($definitions) || !array_is_list($definitions)) {
            throw new \DomainException('Le registre des corridors est invalide.');
        }
        $ids = $pairs = [];
        foreach ($definitions as $definition) {
            if (!is_array($definition)
                || !is_int($definition['id'] ?? null) || $definition['id'] < 1 || $definition['id'] === PHP_INT_MAX
                || !is_int($definition['revision'] ?? null) || $definition['revision'] < 1
                || !is_int($definition['first_system_id'] ?? null) || !is_int($definition['second_system_id'] ?? null)
                || (!is_int($definition['distance'] ?? null) && !is_float($definition['distance'] ?? null))
                || !is_finite($definition['distance']) || $definition['distance'] <= 0
                || !is_bool($definition['open'] ?? null)
                || isset($ids[$definition['id']])) {
                throw new \DomainException('Le registre des corridors est invalide.');
            }
            $first = $this->repo->find(SolarSystem::class, $definition['first_system_id']);
            $second = $this->repo->find(SolarSystem::class, $definition['second_system_id']);
            if (!$first instanceof SolarSystem || !$second instanceof SolarSystem
                || $first->galaxy->universe->id !== $universe->id || $second->galaxy->universe->id !== $universe->id
                || $first->galaxy->id === $second->galaxy->id) {
                throw new \DomainException('Un corridor possède un système de passage invalide.');
            }
            $pair = min($first->galaxy->id, $second->galaxy->id).':'.max($first->galaxy->id, $second->galaxy->id);
            if (isset($pairs[$pair])) {
                throw new \DomainException('Plusieurs corridors relient la même paire de galaxies.');
            }
            $ids[$definition['id']] = true;
            $pairs[$pair] = true;
        }

        return $definitions;
    }
}
