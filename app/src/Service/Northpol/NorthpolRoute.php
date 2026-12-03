<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{Fleet, NorthpolWave, Planet};
use App\Service\Fleet\{FleetNavigation, MovementCalculator};

/** Devis pour une mission d’événement, sans créer de cible dans le catalogue PvP. */
final readonly class NorthpolRoute
{
    public function __construct(private MovementCalculator $movement, private FleetNavigation $navigation) {}

    /**
     * @param list<array<string,mixed>> $ships Composition et statistiques de déplacement validées côté serveur.
     * @return array{movement: array<string,mixed>, navigation: array<string,mixed>, arrival: \DateTimeImmutable, orbitEnd: ?\DateTimeImmutable, latestDeparture: \DateTimeImmutable}
     */
    public function quote(
        NorthpolWave $wave,
        Planet $origin,
        array $ships,
        float $ratio,
        float $timeMultiplier,
        string $fuelPolicy,
        \DateTimeImmutable $now,
        bool $enforceCutoff = true,
        int $orbitHours = 0,
    ): array {
        if ($orbitHours < 0 || $orbitHours > Fleet::MAX_ORBIT_HOURS) {
            throw new \DomainException('Choisissez une durée d’orbite de 1 à 168 heures ou 0 pour une défense ponctuelle.');
        }
        $from = $origin->solarSystem;
        $destination = $wave->edition->destinationSystem;
        $universeId = $wave->edition->universe->id;
        if ($destination === null || $destination->id === null || $from->id === null
            || $from->galaxy->id === null || $destination->galaxy->id === null
            || $from->galaxy->universe->id !== $universeId || $destination->galaxy->universe->id !== $universeId) {
            throw new \DomainException('La route de défense de Northpol n’est pas disponible dans cet univers.');
        }
        // Le rendez-vous de l’événement est à l’entrée du système. Aucun
        // identifiant de planète ne permet de faire passer ce vol en PvP.
        $start = [$from->id, $from->galaxy->id, $from->coordX, $from->coordY, $origin->position];
        $end = [$destination->id, $destination->galaxy->id, $destination->coordX, $destination->coordY, null];
        $quote = $this->movement->quote($start, $end, $ships, $ratio, $timeMultiplier, $fuelPolicy, $orbitHours);
        $departure = self::secondsUtc($now);
        $arrival = $departure->modify('+'.$quote['seconds'].' seconds');
        // Une vague est persistée à la seconde, comme la date d’arrivée.
        $cutoff = new \DateTimeImmutable($wave->startsAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
        if (($enforceCutoff && $arrival > $cutoff) || $wave->resolvedAt !== null) {
            throw new \DomainException('La flotte arriverait après le début de la vague.');
        }
        if ($quote['total_fuel'] > $quote['capacity'] + 0.000001) {
            throw new \DomainException('Capacité insuffisante pour le carburant aller-retour.');
        }

        return [
            'movement' => $quote,
            'navigation' => $this->navigation->freeze($start, $end, $ships, $ratio, $fuelPolicy, $quote, $departure),
            'arrival' => $arrival,
            'orbitEnd' => $orbitHours > 0 ? $arrival->modify("+$orbitHours hours") : null,
            'latestDeparture' => $cutoff->modify('-'.$quote['seconds'].' seconds'),
        ];
    }

    private static function secondsUtc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTimestamp($date->getTimestamp())->setTimezone(new \DateTimeZone('UTC'));
    }
}
