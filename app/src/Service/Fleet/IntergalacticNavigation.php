<?php

namespace App\Service\Fleet;

/**
 * Calcul pur du trajet v2. Les droits, les verrous, le devis confirmé et les
 * écritures restent du ressort du parcours Flottes ; aucune route n'est ouverte ici.
 *
 * @phpstan-type Coordinates array{int, int, int, int, int|null}
 * @phpstan-type Corridor array{id: int, revision: int, near: Coordinates, far: Coordinates, distance: float, navigation_level?: int}
 * @phpstan-type Segment array{kind: 'normal'|'hyperspace'|'crossing', from: Coordinates, to: Coordinates, distance: float}
 */
final class IntergalacticNavigation
{
    public const VERSION = 2;
    private const MAX_TRAVEL_SECONDS = 2_147_483_647; // Borne de Fleet::travelSeconds en base.

    public function __construct(
        private readonly MovementCalculator $movement = new MovementCalculator(),
        private readonly GalaxyGeometry $geometry = new GalaxyGeometry(),
    ) {
    }

    /** Un identifiant négatif distingue la porte publique de tout système explorable. */
    public static function gate(int $galaxyId): array
    {
        return [-$galaxyId, $galaxyId, 0, 0, null];
    }

    public static function crossingFactor(int $level): float
    {
        return 0.75 ** (min(5, max(1, $level)) - 1);
    }

    public static function usesV2(?array $navigation): bool
    {
        return ($navigation['version'] ?? null) === self::VERSION;
    }

    /**
     * @param Coordinates $origin
     * @param Coordinates $target
     * @param Corridor $corridor Deux portes centrales ou les deux accès historiques d’un vol déjà figé.
     */
    public function quote(
        array $origin,
        array $target,
        array $corridor,
        array $ships,
        float $ratio,
        float $timeMultiplier,
        string $fuelPolicy,
        float $orbitHours = 0.0,
    ): array {
        $this->assertCoordinates($origin);
        $this->assertCoordinates($target);
        $corridor = $this->canonicalCorridor($corridor);
        if ($origin[1] === $target[1]) {
            throw new \DomainException('Un trajet intergalactique exige deux galaxies différentes.');
        }

        return $this->plan($origin, $target, $corridor, $ships, $ratio, $timeMultiplier, $fuelPolicy, $orbitHours);
    }

    /** À appeler depuis le même devis recalculé que celui du débit, pas depuis une charge client. */
    public function freeze(array $quote, \DateTimeImmutable $at): array
    {
        return $quote['route'] + [
            'active' => ['status' => 'traveling', 'progress' => 0.0, 'at' => $at->getTimestamp()],
        ];
    }

    /**
     * Le rappel inverse les segments déjà parcourus. La réserve n'a pas encore
     * été débitée pour l'aller : contrôler la part parcourue et le retour.
     */
    public function recall(array $navigation, float $progress, float $reserve, float $embarkedHydrogen): array
    {
        $route = $this->reversePrefix($navigation, $progress);
        $spent = $route['fuel'];
        $budget = $this->reserveAfterCost($reserve, $embarkedHydrogen, $spent);
        $unused = $this->reserveAfterCost($budget, $budget, $spent);

        return $route + [
            'spent_now' => min($spent, $reserve, $embarkedHydrogen),
            'return_fuel' => $budget - $unused,
            'unused_fuel' => $unused,
        ];
    }

    /**
     * Repli depuis un point non ancré : rejoindre l'une des deux extrémités du
     * tronçon en cours, puis continuer via le corridor gelé si nécessaire.
     * Une position fractionnelle n'est jamais attribuée à une galaxie.
     *
     * @param Coordinates $target
     */
    public function recallToPort(
        array $navigation,
        float $progress,
        array $target,
        array $ships,
        float $ratio,
        float $timeMultiplier,
        string $fuelPolicy,
        float $reserve,
        float $embarkedHydrogen,
    ): array {
        $prefix = $this->reversePrefix($navigation, $progress);
        $spent = $prefix['fuel'];
        $budget = $this->reserveAfterCost($reserve, $embarkedHydrogen, $spent);
        $this->assertCoordinates($target);
        $corridor = $this->canonicalCorridor($navigation['corridor'] ?? []);
        if (!in_array($target[1], [$corridor['near'][1], $corridor['far'][1]], true)) {
            throw new \DomainException('La colonie de repli n’est pas reliée par le trajet accepté.');
        }

        $remaining = $progress * $navigation['seconds'];
        $legs = $navigation['legs'];
        foreach ($legs as $i => $leg) {
            if ($remaining <= $leg['seconds'] || $i === array_key_last($legs)) {
                break;
            }
            $remaining -= $leg['seconds'];
        }
        $fraction = min(1.0, max(0.0, $remaining / $leg['seconds']));
        $choices = [];
        foreach ([
            [$leg['from'], $leg['to'], 1.0 - $fraction],
            [$leg['to'], $leg['from'], $fraction],
        ] as [$anchor, $other, $start]) {
            $steps = [];
            $portion = 1.0 - $start;
            // Une colonie située devant ou derrière dans le même tronçon
            // normal est atteignable directement, sans détour par l'ancre.
            $end = 1.0;
            if ($leg['kind'] === 'normal' && $target[0] === $anchor[0] && $target[1] === $anchor[1]) {
                $startPosition = $other[4] ?? 10;
                $endPosition = $anchor[4] ?? 10;
                $targetFraction = (($target[4] ?? 10) - $startPosition) / ($endPosition - $startPosition);
                if ($targetFraction >= $start && $targetFraction <= 1.0) {
                    $end = $targetFraction;
                    $portion = $end - $start;
                }
            }

            if ($portion > 0) {
                $step = [
                    'kind' => $leg['kind'], 'from' => $other, 'to' => $anchor,
                    'start_fraction' => $start,
                    'seconds' => $leg['seconds'] * $portion,
                    'fuel' => $leg['fuel'] * $portion,
                ];
                if ($end < 1.0) {
                    $step['end_fraction'] = $end;
                }
                $steps[] = $step;
            }
            if ($end === 1.0 && $anchor !== $target) {
                $tail = $this->plan($anchor, $target, $corridor, $ships, $ratio, $timeMultiplier, $fuelPolicy, 0.0, applyMinimum: false);
                foreach ($tail['route']['legs'] as $segment) {
                    $steps[] = $segment + ['start_fraction' => 0.0];
                }
            }
            $fuel = array_sum(array_column($steps, 'fuel'));
            $duration = array_sum(array_column($steps, 'seconds'));
            // Les fractions de segments peuvent faire apparaître 25,000… au
            // lieu de 25 ; plafonner seulement le bruit d'arithmétique flottante.
            $seconds = max(1, (int) ceil($duration - abs($duration) * PHP_FLOAT_EPSILON * 16));
            if ($seconds > self::MAX_TRAVEL_SECONDS) {
                continue;
            }
            try {
                $unused = $this->reserveAfterCost($budget, $budget, $fuel);
            } catch (\DomainException) {
                continue;
            }
            $choices[] = [
                'return_legs' => $steps, 'return_target' => $target,
                'seconds' => $seconds, 'spent_now' => min($spent, $reserve, $embarkedHydrogen),
                'return_fuel' => $budget - $unused, 'unused_fuel' => $unused,
            ];
        }
        if ($choices === []) {
            throw new \DomainException('Réserve insuffisante pour ce repli. La mission continue et le fret d’hydrogène n’est pas utilisé.');
        }
        usort($choices, static fn (array $a, array $b): int => [$a['seconds'], $a['return_fuel']] <=> [$b['seconds'], $b['return_fuel']]);

        return $choices[0];
    }

    /** Le passage et l'éventuel séjour sont déjà réglés ; ne débiter que le retour gelé. */
    public function returnQuote(array $navigation, float $reserve, float $embarkedHydrogen): array
    {
        $route = $this->reversePrefix($navigation, 1.0);
        $unused = $this->reserveAfterCost($reserve, $embarkedHydrogen, $route['fuel']);

        return $route + [
            'return_fuel' => min($route['fuel'], $reserve, $embarkedHydrogen),
            'unused_fuel' => $unused,
        ];
    }

    /** Le point d'inversion reste une fraction d'un segment, y compris dans le corridor. */
    private function reversePrefix(array $navigation, float $progress): array
    {
        $this->assertVersion($navigation);
        if (!is_finite($progress) || $progress < 0 || $progress > 1 || empty($navigation['legs'])) {
            throw new \DomainException('Progression du trajet intergalactique indisponible.');
        }

        $remaining = $progress * $navigation['seconds'];
        $spent = 0.0;
        $steps = [];
        foreach ($navigation['legs'] as $leg) {
            if ($progress < 1.0 && $remaining <= 0) {
                break;
            }
            $fraction = $progress === 1.0 ? 1.0 : min(1.0, $remaining / $leg['seconds']);
            $spent += $leg['fuel'] * $fraction;
            $steps[] = [
                'kind' => $leg['kind'],
                'from' => $leg['to'],
                'to' => $leg['from'],
                // Fraction de l'itinéraire inversé qui précède le point de rappel.
                'start_fraction' => 1.0 - $fraction,
                'seconds' => $leg['seconds'] * $fraction,
                'fuel' => $leg['fuel'] * $fraction,
            ];
            $remaining -= $leg['seconds'];
        }

        return [
            'return_legs' => array_reverse($steps),
            'return_target' => $navigation['origin'],
            'fuel' => $progress === 1.0 ? $navigation['one_way_fuel'] : min($navigation['one_way_fuel'], $spent),
            'seconds' => max(1, (int) ceil($progress * $navigation['seconds'])),
        ];
    }

    /**
     * Après règlement du tronçon arrivé, devis de repli depuis ce point connu.
     * Le choix et le contrôle de propriété restent sous verrou côté appelant.
     *
     * @param Coordinates $source
     * @param Coordinates $target
     */
    public function recoveryQuote(
        array $navigation,
        array $source,
        array $target,
        array $ships,
        float $ratio,
        float $timeMultiplier,
        string $fuelPolicy,
        float $reserve,
        float $embarkedHydrogen,
    ): array {
        $this->assertVersion($navigation);
        $this->assertCoordinates($source);
        $this->assertCoordinates($target);
        $corridor = $this->canonicalCorridor($navigation['corridor'] ?? []);
        foreach ([$source[1], $target[1]] as $galaxy) {
            if ($galaxy !== $corridor['near'][1] && $galaxy !== $corridor['far'][1]) {
                throw new \DomainException('La colonie de repli n’est pas reliée par le trajet accepté.');
            }
        }

        $quote = $this->plan($source, $target, $corridor, $ships, $ratio, $timeMultiplier, $fuelPolicy, 0.0);
        $unused = $this->reserveAfterCost($reserve, $embarkedHydrogen, $quote['one_way_fuel']);
        $quote['return_fuel'] = min($quote['one_way_fuel'], $reserve, $embarkedHydrogen);
        $quote['unused_fuel'] = $unused;

        return $quote;
    }

    private function plan(
        array $origin,
        array $target,
        array $corridor,
        array $ships,
        float $ratio,
        float $timeMultiplier,
        string $fuelPolicy,
        float $orbitHours,
        bool $applyMinimum = true,
    ): array {
        if ($origin[1] === $target[1]) {
            $segments = $this->localSegments($origin, $target);
        } else {
            [$departure, $arrival] = [$corridor['near'], $corridor['far']];
            if ($departure[1] !== $origin[1]) {
                [$departure, $arrival] = [$arrival, $departure];
            }
            if ($departure[1] !== $origin[1] || $arrival[1] !== $target[1]) {
                throw new \DomainException('Aucune traversée n’est définie entre ces galaxies.');
            }
            $segments = [
                ...$this->localSegments($origin, $departure),
                ['kind' => 'crossing', 'from' => $departure, 'to' => $arrival, 'distance' => $corridor['distance']],
                ...$this->localSegments($arrival, $target),
            ];
        }

        $profiles = FleetFuel::snapshot($ships);
        $normal = $this->distance($segments, true);
        $hyper = $this->distance($segments, false);
        foreach ($ships as $ship) {
            foreach (['speed_system', 'speed_galaxy'] as $field) {
                if (!is_numeric($ship[$field] ?? null) || !is_finite((float) $ship[$field]) || $ship[$field] <= 0) {
                    throw new \DomainException('Vitesse de flotte invalide.');
                }
            }
        }

        // Les replis locaux ne traversent pas la porte. Les anciens vols restent au temps de référence.
        $factor = self::crossingFactor($corridor['navigation_level'] ?? 1);
        $timedHyper = $hyper;
        if ($origin[1] !== $target[1] && $factor !== 1.0) {
            $timedHyper = ($hyper - $corridor['distance']) + $corridor['distance'] * $factor;
        }
        $quote = $this->movement->quoteDistances($normal, $hyper, $origin[0] === $target[0], $ships, $ratio, $timeMultiplier, $fuelPolicy, $orbitHours, timedHyper: $timedHyper);
        $systemSpeed = min(array_column($ships, 'speed_system'));
        $galaxySpeed = min(array_column($ships, 'speed_galaxy'));
        $rawTime = ($normal / $systemSpeed + $timedHyper / $galaxySpeed) / $ratio * 3600 * $timeMultiplier;
        if (!is_finite($rawTime) || ceil($rawTime) > self::MAX_TRAVEL_SECONDS || !is_finite($quote['total_fuel']) || !is_finite($quote['capacity'])) {
            throw new \DomainException('Durée ou carburant du trajet hors limites.');
        }

        $fuelNormal = $fuelHyper = 0.0;
        foreach ($ships as $ship) {
            $fuelNormal += $ship['fuel_travel_system'] * $ship['quantity'];
            $fuelHyper += $ship['fuel_travel_galaxy'] * $ship['quantity'];
        }
        $fuelFactor = $fuelPolicy === 'proportional' ? $ratio : 1 / $ratio;
        $timeWeights = $normal / $systemSpeed + $timedHyper / $galaxySpeed;
        foreach ($segments as &$segment) {
            $isNormal = $segment['kind'] === 'normal';
            $speed = $isNormal ? $systemSpeed : $galaxySpeed;
            $coefficient = $isNormal ? $fuelNormal : $fuelHyper;
            $weight = $segment['kind'] === 'crossing' ? $segment['distance'] * $factor : $segment['distance'];
            $segment['seconds'] = ($weight / $speed) / $timeWeights * ($applyMinimum ? $quote['seconds'] : $rawTime);
            $segment['fuel'] = $segment['distance'] * $coefficient * $fuelFactor;
        }
        unset($segment);

        if ($segments === []) {
            // Le port d'attente appartient à nouveau au joueur : aucun moteur ni coût.
            $quote['seconds'] = 1;
        }
        $route = [
            'version' => self::VERSION,
            'distance_geometry' => GalaxyGeometry::SPIRAL,
            'corridor' => $corridor,
            'origin' => $origin,
            'target' => $target,
            'seconds' => $quote['seconds'],
            'one_way_fuel' => $quote['one_way_fuel'],
            'legs' => $segments,
            'fuel_profiles' => $profiles,
        ];

        return $quote + [
            'route' => $route,
            'route_signature' => hash('sha256', json_encode(
                [self::VERSION, GalaxyGeometry::SPIRAL, $corridor, $origin, $target, $segments, $quote['seconds'], $quote['total_fuel']],
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            )),
        ];
    }

    /** @return list<Segment> */
    private function localSegments(array $from, array $to): array
    {
        if ($from[1] !== $to[1]) {
            throw new \LogicException('Un segment local ne peut pas traverser deux galaxies.');
        }
        if ($from[0] === $to[0]) {
            if ($from[2] !== $to[2] || $from[3] !== $to[3]) {
                throw new \DomainException('Coordonnées de système incohérentes.');
            }
            return $this->normalSegment($from, $to);
        }

        $exit = $from;
        $exit[4] = null;
        $entry = $to;
        $entry[4] = null;
        $start = $from[0] < 0 ? ['x' => 0.0, 'y' => 0.0] : $this->geometry->position($from[2], $from[3]);
        $end = $to[0] < 0 ? ['x' => 0.0, 'y' => 0.0] : $this->geometry->position($to[2], $to[3]);
        $distance = hypot($end['x'] - $start['x'], $end['y'] - $start['y']) * GalaxyGeometry::UNITS_TO_AU;
        if ($distance <= 0.0) {
            throw new \DomainException('Deux systèmes distincts de cette galaxie occupent la même position.');
        }

        return [
            ...$this->normalSegment($from, $exit),
            ['kind' => 'hyperspace', 'from' => $exit, 'to' => $entry, 'distance' => $distance],
            ...$this->normalSegment($entry, $to),
        ];
    }

    /** @return list<Segment> */
    private function normalSegment(array $from, array $to): array
    {
        $distance = abs(($to[4] ?? 10) - ($from[4] ?? 10)) * 10.0;

        return $distance > 0.0 ? [['kind' => 'normal', 'from' => $from, 'to' => $to, 'distance' => $distance]] : [];
    }

    private function distance(array $segments, bool $normal): float
    {
        $distances = [];
        foreach ($segments as $segment) {
            if (($segment['kind'] === 'normal') === $normal) {
                $distances[] = $segment['distance'];
            }
        }
        // Même ordre d'addition dans les deux sens, y compris au seuil d'une seconde.
        sort($distances, SORT_NUMERIC);

        return array_sum($distances);
    }

    /** @return Corridor */
    private function canonicalCorridor(array $definition): array
    {
        $first = $definition['near'] ?? [];
        $second = $definition['far'] ?? [];
        foreach ([$first, $second] as $point) {
            if (!is_int($point[1] ?? null) || $point[1] < 1 || $point !== self::gate($point[1])) {
                $this->assertCoordinates($point);
            }
        }
        $id = $definition['id'] ?? null;
        $revision = $definition['revision'] ?? null;
        $distance = $definition['distance'] ?? null;
        if (!is_int($id) || $id < 1 || !is_int($revision) || $revision < 1
            || (!is_int($distance) && !is_float($distance)) || !is_finite($distance) || $distance <= 0.0
            || $first[1] === $second[1] || $first[0] === $second[0] || $first[4] !== null || $second[4] !== null) {
            throw new \DomainException('Traversée intergalactique non configurée.');
        }
        if ($first[1] > $second[1]) {
            [$first, $second] = [$second, $first];
        }

        $corridor = ['id' => $id, 'revision' => $revision, 'near' => $first, 'far' => $second, 'distance' => (float) $distance];
        // Conserver aussi la signature des devis de référence au niveau 1.
        if (($definition['navigation_level'] ?? 1) > 1) {
            $corridor['navigation_level'] = (int) $definition['navigation_level'];
        }

        return $corridor;
    }

    private function assertCoordinates(array $coordinates): void
    {
        if (!array_is_list($coordinates) || count($coordinates) !== 5
            || !is_int($coordinates[0]) || $coordinates[0] < 1 || !is_int($coordinates[1]) || $coordinates[1] < 1
            || !is_int($coordinates[2]) || !is_int($coordinates[3])
            || ($coordinates[4] !== null && (!is_int($coordinates[4]) || $coordinates[4] < 1 || $coordinates[4] > 9))) {
            throw new \DomainException('Coordonnées du trajet invalides.');
        }
    }

    private function assertVersion(array $navigation): void
    {
        if (($navigation['version'] ?? null) !== self::VERSION) {
            throw new \DomainException('Version de trajet intergalactique non prise en charge.');
        }
    }

    private function reserveAfterCost(float $reserve, float $embarkedHydrogen, float $cost): float
    {
        $tolerance = max(1e-9, abs($reserve) * PHP_FLOAT_EPSILON * 64);
        if (!is_finite($reserve) || !is_finite($embarkedHydrogen) || !is_finite($cost)
            || $reserve < 0 || $embarkedHydrogen < 0 || $cost < 0
            || $reserve > $embarkedHydrogen + $tolerance || $cost > $reserve + $tolerance) {
            throw new \DomainException('Réserve insuffisante pour ce trajet. Le fret d’hydrogène n’est pas utilisé.');
        }

        return max(0.0, min($reserve, $embarkedHydrogen) - $cost);
    }
}
