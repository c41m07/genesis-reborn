<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Accord portant sur une version précise d'une flotte privée ; ne déplace aucun vaisseau. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'guild_command_consent_plan_fleet', columns: ['plan_id', 'fleet_id'])]
#[ORM\Index(name: 'guild_command_consent_fleet', columns: ['fleet_id', 'withdrawn_at'])]
final class GuildCommandConsent
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $withdrawnAt = null;

    #[ORM\Column(nullable: true)]
    private ?float $reservedHallFuel = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $hallFuelSettledAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly GuildCommandPlan $plan,
        #[ORM\Column] public readonly int $fleetId,
        #[ORM\Column] public readonly int $ownerId,
        #[ORM\Column] public readonly int $homeColonyId,
        #[ORM\Column(length: 36)] public readonly string $berthToken,
        #[ORM\Column] private \DateTimeImmutable $consentedAt,
    ) {
        if (!$plan->acceptsConsent() || min($fleetId, $ownerId, $homeColonyId) < 1
            || $berthToken === '' || strlen($berthToken) > 36) {
            throw new \InvalidArgumentException('Accord du Centre invalide.');
        }
    }

    /** Vérification d’identité seulement ; l’appelant vérifie sous verrou la guilde, la composition et la route. */
    public function matchesBerth(Fleet $fleet): bool
    {
        return $this->withdrawnAt === null
            && $fleet->status === 'hall_stationed'
            && $fleet->mission === GuildHallConvoy::MISSION
            && $this->fleetId === $fleet->id
            && $this->ownerId === $fleet->playerUniverse->id
            && $this->homeColonyId === $fleet->homePlanet->id
            && hash_equals($this->berthToken, $fleet->dispatchToken);
    }

    public function consentedAt(): \DateTimeImmutable
    {
        return $this->consentedAt;
    }

    public function reserveHallFuel(float $fuel): void
    {
        if ($this->withdrawnAt !== null || !$this->plan->acceptsConsent()
            || $this->reservedHallFuel !== null || !is_finite($fuel) || $fuel < 0.0) {
            throw new \DomainException('R\u00e9servation de carburant du Centre invalide.');
        }

        $this->reservedHallFuel = $fuel;
    }

    /** Montant encore immobilis\u00e9 dans la capacit\u00e9 de l'entrep\u00f4t. */
    public function openHallFuelReservation(): float
    {
        return $this->hallFuelSettledAt === null ? ($this->reservedHallFuel ?? 0.0) : 0.0;
    }

    /** Le r\u00e8glement et le cr\u00e9dit du reliquat doivent partager la m\u00eame transaction. */
    public function settleHallFuel(float $spent, \DateTimeImmutable $now): float
    {
        if ($this->reservedHallFuel === null || $this->hallFuelSettledAt !== null
            || !is_finite($spent) || $spent < 0.0 || $spent > $this->reservedHallFuel) {
            throw new \DomainException('R\u00e8glement de carburant du Centre invalide.');
        }

        $this->hallFuelSettledAt = $now;

        return $this->reservedHallFuel - $spent;
    }

    public function withdraw(int $ownerId, \DateTimeImmutable $now): bool
    {
        if ($this->ownerId !== $ownerId || !$this->plan->acceptsConsent() || $this->withdrawnAt !== null || $this->reservedHallFuel !== null) {
            return false;
        }

        $this->withdrawnAt = $now;

        return true;
    }
}
