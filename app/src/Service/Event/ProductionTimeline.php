<?php

namespace App\Service\Event;

/** Fenêtres des bonus globaux et de cet univers, figées pour le calcul en cours. */
final readonly class ProductionTimeline
{
    /** @param list<array{from:\DateTimeImmutable, until:\DateTimeImmutable, percentage:float}> $segments */
    public function __construct(private array $segments) {}

    public function multiplier(\DateTimeImmutable $at): float
    {
        $factor = 1.0;
        foreach ($this->segments as $segment) {
            if ($segment['from'] <= $at && $at < $segment['until']) {
                $factor *= 1 + $segment['percentage'] / 100;
            }
        }
        return $factor;
    }

    /** @return list<\DateTimeImmutable> */
    public function changePoints(\DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $points = [];
        foreach ($this->segments as $segment) {
            foreach ([$segment['from'], $segment['until']] as $point) {
                if ($point > $from && $point < $until) {
                    $points[$point->getTimestamp()] = $point;
                }
            }
        }
        ksort($points);
        return array_values($points);
    }
}
