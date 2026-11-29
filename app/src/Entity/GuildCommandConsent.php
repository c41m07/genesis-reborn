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

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $sortieToken = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $sortieSnapshot = null;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $sortieReturnToken = null;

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
            throw new \DomainException('Réservation de carburant du Centre invalide.');
        }

        $this->reservedHallFuel = $fuel;
    }

    /**
     * L’accord reste associé à son quai d’origine ; le jeton d’aller permet
     * d’identifier le nouveau mouvement sans réarmer le reçu du convoi.
     *
     * @param array{hall_return:array,colony_return:array,dock:array} $snapshot
     */
    public function recordSortie(string $token, array $snapshot): void
    {
        if ($this->reservedHallFuel === null || $this->hallFuelSettledAt !== null
            || $this->sortieToken !== null || $token === '' || strlen($token) > 36
            || hash_equals($this->berthToken, $token) || !$this->plan->acceptsConsent()) {
            throw new \DomainException('Départ du Centre invalide.');
        }
        $this->sortieToken = $token;
        $this->sortieSnapshot = $snapshot;
    }

    public function sortieSnapshotFor(string $token): ?array
    {
        return $this->sortieToken !== null && hash_equals($this->sortieToken, $token)
            ? $this->sortieSnapshot
            : null;
    }

    /**
     * Le retour a son propre jeton, mais reste lié à l’aller et à son reçu.
     * L’appelant consomme l’aller ou la sortie de combat dans la même transaction.
     */
    public function recordSortieReturn(string $outboundToken, string $returnToken, bool $toHall, float $spentOutbound): void
    {
        if ($this->sortieSnapshotFor($outboundToken) === null || $this->plan->launchedAt === null
            || $this->hallFuelSettledAt !== null || $this->sortieReturnToken !== null
            || $returnToken === '' || strlen($returnToken) > 36
            || hash_equals($outboundToken, $returnToken) || hash_equals($this->berthToken, $returnToken)
            || !is_finite($spentOutbound) || $spentOutbound < 0.0 || $spentOutbound > $this->openHallFuelReservation()) {
            throw new \DomainException('Retour du Centre invalide.');
        }

        $this->sortieReturnToken = $returnToken;
        $this->sortieSnapshot['return'] = ['to_hall' => $toHall, 'spent_outbound' => $spentOutbound];
    }

    /** @return array{hall_return:array,colony_return:array,dock:array,return:array{to_hall:bool,spent_outbound:float}}|null */
    public function openSortieReturnFor(string $token): ?array
    {
        if ($this->hallFuelSettledAt !== null || $this->sortieReturnToken === null
            || !hash_equals($this->sortieReturnToken, $token)) {
            return null;
        }

        return $this->sortieSnapshot;
    }

    /** Montant encore immobilisé dans la capacité de l'entrepôt. */
    public function openHallFuelReservation(): float
    {
        return $this->hallFuelSettledAt === null ? ($this->reservedHallFuel ?? 0.0) : 0.0;
    }

    /** Le règlement et le crédit du reliquat doivent partager la même transaction. */
    public function settleHallFuel(float $spent, \DateTimeImmutable $now): float
    {
        if ($this->reservedHallFuel === null || $this->hallFuelSettledAt !== null
            || !is_finite($spent) || $spent < 0.0 || $spent > $this->reservedHallFuel) {
            throw new \DomainException('Règlement de carburant du Centre invalide.');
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
