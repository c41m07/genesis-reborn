<?php

declare(strict_types=1);

namespace App\Service\Northpol;

final readonly class NorthpolSchedule
{
    private const DAYS = 6;
    private const WAVE_HOURS = [[12, 30], [20, 30]];
    private const TIMEZONE = 'Europe/Paris';

    public const WAVE_COUNT = self::DAYS * 2;

    /** @param array<int, \DateTimeImmutable> $waves */
    private function __construct(
        public array $waves,
        public \DateTimeImmutable $dispatchAt,
        public \DateTimeImmutable $deliveryAt,
        public int $combatWindowSeconds,
    ) {}

    public static function startingOn(
        string $firstDay,
        int $combatWindowSeconds,
        ?\DateTimeImmutable $dispatchAt = null,
        ?\DateTimeImmutable $deliveryAt = null,
    ): self {
        if ($combatWindowSeconds < 1) {
            throw new \DomainException('La fenêtre de combat doit être strictement positive.');
        }

        $paris = new \DateTimeZone(self::TIMEZONE);
        $utc = new \DateTimeZone('UTC');
        $day = self::parseDay($firstDay, $paris);
        $waves = [];

        // Calculer chaque créneau en heure civile de Paris, puis le figer en UTC.
        // Une édition déplacée conserve ses heures locales au changement d’heure.
        for ($offset = 0; $offset < self::DAYS; ++$offset) {
            $waveDay = $day->modify('+'.$offset.' days');
            foreach (self::WAVE_HOURS as [$hour, $minute]) {
                $waves[count($waves) + 1] = $waveDay->setTime($hour, $minute)->setTimezone($utc);
            }
        }

        $dispatchAt ??= $day->modify('+6 days')->setTime(9, 0);
        $deliveryAt ??= $day->modify('+7 days')->setTime(0, 0);
        // Le dernier round et le départ ne doivent pas être dus au même instant :
        // les traitements différés peuvent être exécutés dans un ordre différent.
        $lastWaveEndsAt = $waves[self::WAVE_COUNT]->add(new \DateInterval('PT'.$combatWindowSeconds.'S'));
        if ($dispatchAt <= $lastWaveEndsAt || $deliveryAt <= $dispatchAt) {
            throw new \DomainException('Le convoi doit partir après la fin de la dernière vague et arriver après son départ.');
        }

        return new self($waves, $dispatchAt->setTimezone($utc), $deliveryAt->setTimezone($utc), $combatWindowSeconds);
    }

    private static function parseDay(string $date, \DateTimeZone $timezone): \DateTimeImmutable
    {
        if (preg_match('/\A20\d{2}-\d{2}-\d{2}\z/', $date) === 1) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
            if ($day !== false && $day->format('Y-m-d') === $date) {
                return $day;
            }
        }

        throw new \DomainException('Saisissez une date de première vague valide, au format AAAA-MM-JJ.');
    }
}
