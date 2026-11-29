<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{GuildCommandConsent, GuildHall, GuildHallBuilding, GuildHallStock};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use Doctrine\DBAL\Connection;

/** Stock interne ; ni route publique, ni transfert direct depuis la colonie. */
final readonly class GuildHallStockStore
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repository,
        private Connection $connection,
    ) {
    }

    /**
     * L’appelant tient le verrou du Hall exact et acquitte l’arrivée du convoi
     * dans cette même transaction. Le surplus reste dans le reçu du convoi.
     * @param array<string, int> $capacity
     * @param array<string, int> $cargo
     * @return array{stock:array<string,int>,delivered:array<string,int>,overflow:array<string,int>}
     */
    public function receiveLocked(GuildHall $hall, array $capacity, array $cargo): array
    {
        $stock = $this->existingLocked($hall);
        // Les r\u00e9serves ouvertes occupent encore la place du carburant susceptible
        // de revenir. Un d\u00e9p\u00f4t n'accepte que des unit\u00e9s enti\u00e8res.
        $occupied = ($stock?->hydrogenFraction ?? 0.0) + $this->openSortieFuelLocked($hall);
        if ($occupied > 0.0) {
            $capacity['hydrogen'] = max(0, ($capacity['hydrogen'] ?? 0) - (int) ceil($occupied));
        }
        $result = GuildHallStockPolicy::receive($stock?->materials ?? [], $capacity, $cargo);
        if (array_sum($result['delivered']) === 0) {
            return $result;
        }

        if ($stock === null) {
            // Le verrou du Hall sérialise aussi la toute première livraison.
            $stock = new GuildHallStock();
            $stock->hall = $hall;
            $this->manager->save($stock);
        }
        $stock->materials = $result['stock'];

        return $result;
    }

    /**
     * Frontière du futur traitement d’arrivée : conserver le résultat dans la flotte
     * et consommer son jeton dans la transaction courante avant de programmer le retour.
     *
     * @param array<string,int|float> $cargo
     * @return array{delivered:array<string,int>,retained:array<string,int|float>}
     */
    public function receiveConvoyLocked(
        GuildHall $hall,
        GuildHallBuildingSchedule $schedule,
        array $cargo,
        float $reservedFuel,
    ): array {
        // Les changements de niveau et les arrivées tiennent le même verrou du Hall.
        // Le niveau en cours de construction ne procure pas de capacité anticipée.
        $warehouse = $this->repository->one(GuildHallBuilding::class, ['hall' => $hall, 'slug' => GuildHallBuilding::WAREHOUSE]);
        if ($warehouse instanceof GuildHallBuilding) {
            $this->manager->lockCurrent($warehouse);
        }
        $capacity = $schedule->capacity($warehouse instanceof GuildHallBuilding ? $warehouse->level : 0);
        $received = $this->receiveLocked($hall, $capacity, GuildHallCargo::deliverable($cargo, $reservedFuel));

        return [
            'delivered' => $received['delivered'],
            'retained' => GuildHallCargo::retain($cargo, $reservedFuel, $received['delivered']),
        ];
    }

    /** @param array<string, int> $cost */
    public function consumeLocked(GuildHall $hall, array $cost): void
    {
        $stock = $this->existingLocked($hall);
        if ($stock === null) {
            throw new \DomainException('Aucun matériau n’a encore été livré au Hall.');
        }
        $stock->materials = GuildHallStockPolicy::consume($stock->materials, $cost);
    }

    /** À appeler sous le verrou du Hall, dans la transaction qui réserve les vaisseaux. */
    public function consumeFuelLocked(GuildHall $hall, float $fuel): void
    {
        $stock = $this->existingLocked($hall);
        $remaining = GuildHallFuelBalance::debit($stock?->materials['hydrogen'] ?? 0, $stock?->hydrogenFraction ?? 0.0, $fuel);
        if ($stock !== null) {
            $stock->materials['hydrogen'] = $remaining['whole'];
            $stock->hydrogenFraction = $remaining['fraction'];
        }
    }

    public function assertFuelAvailableLocked(GuildHall $hall, float $fuel): void
    {
        $stock = $this->existingLocked($hall);
        GuildHallFuelBalance::debit($stock?->materials['hydrogen'] ?? 0, $stock?->hydrogenFraction ?? 0.0, $fuel);
    }

    /**
     * Lot entier sous verrou du Hall, dans la transaction du d\u00e9part. Les accords
     * ont \u00e9t\u00e9 recharg\u00e9s sous verrou par le planificateur, avant le stock.
     * @param non-empty-list<array{consent:GuildCommandConsent,fuel:float}> $reservations
     */
    public function reserveSortieFuelLocked(GuildHall $hall, array $reservations): void
    {
        $stock = $this->existingLocked($hall);
        $remaining = ['whole' => $stock?->materials['hydrogen'] ?? 0, 'fraction' => $stock?->hydrogenFraction ?? 0.0];
        $seen = [];
        foreach ($reservations as ['consent' => $consent, 'fuel' => $fuel]) {
            $this->assertSortieReceipt($hall, $consent);
            if ($consent->id === null || isset($seen[$consent->id])) {
                throw new \DomainException('S\u00e9lection de re\u00e7us du Centre invalide.');
            }
            $seen[$consent->id] = true;
            $remaining = GuildHallFuelBalance::debit($remaining['whole'], $remaining['fraction'], $fuel);
        }

        foreach ($reservations as ['consent' => $consent, 'fuel' => $fuel]) {
            $consent->reserveHallFuel($fuel);
        }
        if ($stock !== null) {
            $stock->materials['hydrogen'] = $remaining['whole'];
            $stock->hydrogenFraction = $remaining['fraction'];
        }
    }

    /**
     * Le re\u00e7u et le Hall d'origine sont verrouill\u00e9s par l'appelant. Si le Hall
     * n'existe plus, l'appelant cl\u00f4t le re\u00e7u sans appeler ce cr\u00e9dit.
     */
    public function settleSortieFuelLocked(GuildHall $hall, GuildCommandConsent $consent, float $spent, \DateTimeImmutable $now): void
    {
        $this->assertSortieReceipt($hall, $consent);
        $stock = $this->existingLocked($hall);
        $refund = $consent->settleHallFuel($spent, $now);
        if ($refund === 0.0) {
            return;
        }
        if ($stock === null) {
            throw new \LogicException('Stock absent pour une r\u00e9serve du Centre.');
        }
        $remaining = GuildHallFuelBalance::credit($stock->materials['hydrogen'] ?? 0, $stock->hydrogenFraction, $refund);
        $stock->materials['hydrogen'] = $remaining['whole'];
        $stock->hydrogenFraction = $remaining['fraction'];
    }

    private function assertSortieReceipt(GuildHall $hall, GuildCommandConsent $consent): void
    {
        if ($hall->id === null || $consent->plan->hallId !== $hall->id
            || $consent->plan->guildId !== $hall->guild->id
            || $consent->plan->universeId !== $hall->guild->universe->id) {
            throw new \DomainException('Ce re\u00e7u ne correspond pas au Hall.');
        }
    }

    private function openSortieFuelLocked(GuildHall $hall): float
    {
        // Lecture courante : un d\u00e9p\u00f4t qui attend le verrou du Hall doit inclure
        // la r\u00e9serve qui vient d'\u00eatre valid\u00e9e, m\u00eame s'il a lu auparavant.
        $rows = $this->connection->fetchFirstColumn(
            'SELECT c.reserved_hall_fuel
             FROM guild_command_plan p
             INNER JOIN guild_command_consent c ON c.plan_id = p.id
             WHERE p.hall_id = ? AND c.hall_fuel_settled_at IS NULL
               AND c.reserved_hall_fuel IS NOT NULL
             FOR UPDATE',
            [$hall->id],
        );

        return (float) array_sum($rows);
    }

    private function existingLocked(GuildHall $hall): ?GuildHallStock
    {
        if ($hall->id === null || $hall->placedAt === null || $hall->solarSystem === null || $hall->guild->archivedAt !== null) {
            throw new \DomainException('Le Hall de guilde n’est plus disponible.');
        }
        $stock = $this->repository->one(GuildHallStock::class, ['hall' => $hall]);
        if ($stock instanceof GuildHallStock) {
            $this->manager->lockCurrent($stock);

            return $stock;
        }

        return null;
    }
}
