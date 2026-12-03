<?php

declare(strict_types=1);

namespace App\Service\Northpol;

final readonly class NorthpolSchedule
{
    private const TIMEZONE = 'Europe/Paris';

    public const WAVE_COUNT = 12;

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
        $paris = new \DateTimeZone(self::TIMEZONE);
        $utc = new \DateTimeZone('UTC');
        $day = self::parseDay($firstDay, $paris);
        if ($day->getOffset() !== $day->setTime(23, 59)->getOffset()) {
            throw new \DomainException('Choisissez une journée sans changement d’heure pour espacer les douze vagues de deux heures.');
        }
        $waves = [];
        for ($number = 1; $number <= self::WAVE_COUNT; ++$number) {
            $waves[$number] = $day->setTime(($number - 1) * 2, 30)->setTimezone($utc);
        }
        $end = $waves[self::WAVE_COUNT]->modify('+'.$combatWindowSeconds.' seconds');

        return self::fromCalendar($waves, $combatWindowSeconds, $dispatchAt ?? $end, $deliveryAt ?? $dispatchAt ?? $end);
    }

    /** @param array<int,\DateTimeImmutable> $waves Créneaux UTC, y compris les anciens calendriers. */
    public static function fromCalendar(array $waves, int $combatWindowSeconds, \DateTimeImmutable $dispatchAt, \DateTimeImmutable $deliveryAt): self
    {
        if ($combatWindowSeconds < 1 || array_keys($waves) !== range(1, self::WAVE_COUNT)) {
            throw new \DomainException('La fenêtre de combat ou les douze créneaux sont invalides.');
        }
        $lastWaveEndsAt = $waves[self::WAVE_COUNT]->modify('+'.$combatWindowSeconds.' seconds');
        if ($dispatchAt < $lastWaveEndsAt || $deliveryAt < $dispatchAt) {
            throw new \DomainException('Le convoi exige la fin des douze combats et une livraison à partir du départ.');
        }

        $utc = new \DateTimeZone('UTC');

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
