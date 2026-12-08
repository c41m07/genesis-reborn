<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Planet, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GuildHallRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

final readonly class GuildProductionSharing
{
    public function __construct(
        #[AutowireServiceClosure(GuildHallFunding::class)] private \Closure $funding,
        #[AutowireServiceClosure(GuildHallScheduleProvider::class)] private \Closure $schedules,
        private GuildHallRepository $halls,
        private GameManager $manager,
    ) {}

    public function forPlanet(Planet $planet, bool $lock = false): ?array
    {
        if ($planet->owner === null || $planet->owner->universe->id !== $planet->solarSystem->galaxy->universe->id) return null;
        return $this->context($planet->owner, $lock);
    }

    /** La projection lit le même solde que le règlement, sans réserver de place. */
    public function context(?PlayerUniverse $owner, bool $lock = false): ?array
    {
        if (!$owner?->isPlayerControlled()) return null;
        $row = $this->halls->productionAccount($owner, $lock);
        if ($row === null || !($this->funding)()->availableIn($owner->universe)) return null;
        $schedule = ($this->schedules)()->schedule();
        if ($schedule === null) return null;

        $materials = json_decode($row['materials'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $fractions = json_decode($row['production_fractions'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $fractions['hydrogen'] = (float) $row['hydrogen_fraction'];
        $room = $schedule->capacity((int) $row['warehouse_level']);
        foreach ($room as $resource => &$space) {
            $space = max(0.0, $space - ($materials[$resource] ?? 0) - ($fractions[$resource] ?? 0));
        }
        unset($space);
        $room['hydrogen'] = max(0.0, $room['hydrogen'] - $this->halls->reservedSortieFuel((int) $row['hall_id'], $lock));
        $since = new \DateTimeImmutable($row['share_from'], new \DateTimeZone('UTC'));
        $reopenedAt = $owner->universe->gameSettings['guild_production_reopened_at'] ?? null;
        if ($reopenedAt !== null) $since = max($since, new \DateTimeImmutable($reopenedAt));
        return [
            'id' => (int) $row['hall_id'],
            'since' => $since,
            'room' => $room,
        ];
    }

    /** Le verrou du Hall sérialise la création du stock, les convois et les autres colonies. */
    public function creditLocked(int $hallId, array $amounts): void
    {
        $stock = $this->halls->productionStockLocked($hallId);
        foreach ($amounts as $material => $quantity) {
            if ($quantity <= 0) continue;
            $fraction = $material === 'hydrogen' ? $stock->hydrogenFraction : ($stock->productionFractions[$material] ?? 0.0);
            $balance = GuildHallFuelBalance::credit($stock->materials[$material] ?? 0, $fraction, $quantity);
            $stock->materials[$material] = $balance['whole'];
            if ($material === 'hydrogen') {
                $stock->hydrogenFraction = $balance['fraction'];
            } else {
                $stock->productionFractions[$material] = $balance['fraction'];
            }
        }
        // Une autre colonie du même empire peut être réglée dans la même transaction.
        $this->manager->flush();
    }
}
