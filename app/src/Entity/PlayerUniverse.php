<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'membership_unique', columns: ['player_id', 'universe_id'])]
#[ORM\Index(name: 'membership_activity_idx', columns: ['last_activity_at'])]
#[ORM\Index(name: 'membership_former_player_idx', columns: ['former_player_id'])]
class PlayerUniverse
{
    public const CATALOG_REQUIREMENTS_VERSION = 2;
    public const INITIAL_CATALOG_UNLOCKS = ['_requirements_version' => self::CATALOG_REQUIREMENTS_VERSION];
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true)]
    public ?Player $player = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Player $formerPlayer = null;
    /** Identité de combat sans compte humain, propre à une planète PNJ native. */
    #[ORM\OneToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Planet $nativeNpcOrigin = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
    public Universe $universe;
    #[ORM\Column]
    public \DateTimeImmutable $joinedAt;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastActivityAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $manualInactiveAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $forgottenAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $recoveryProtectedUntil = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastRecoveryProtectionAt = null;
    #[ORM\Column(type: 'json', nullable: true)]
    /** Les anciennes valeurs hydratées restent inchangées jusqu'à la requalification explicite. */
    public ?array $catalogUnlocks = self::INITIAL_CATALOG_UNLOCKS;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $journalStartedAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $overviewVisitedAt = null;

    /**
     * @param array<Planet> $planets Colonies déjà autorisées pour ce sélecteur.
     * @return list<Planet>
     */
    public function orderedColonies(array $planets): array
    {
        $ranks = array_flip($this->player?->preferences['colonyOrder'][$this->id] ?? []);
        usort($planets, static function (Planet $left, Planet $right) use ($ranks): int {
            $rank = ($ranks[$left->acquisitionKey()] ?? PHP_INT_MAX) <=> ($ranks[$right->acquisitionKey()] ?? PHP_INT_MAX);
            return $rank ?: ($left->acquiredAt <=> $right->acquiredAt) ?: ($left->id <=> $right->id);
        });
        return $planets;
    }

    public function isForgotten(): bool { return $this->forgottenAt !== null; }
    public function isPlayerControlled(): bool { return $this->player !== null && !$this->isForgotten(); }
    public function getDisplayName(): string
    {
        if ($this->nativeNpcOrigin !== null) return 'Commandant PNJ';
        return $this->player?->username ?? ($this->formerPlayer!==null?$this->formerPlayer->username.' · empire oublié':'Empire oublié');
    }

    /** Détachement d'identité ; les autres transitions relèvent du futur service de conversion. */
    public function detachPlayer(\DateTimeImmutable $at): void
    {
        if($this->isForgotten()) return;
        if($this->player===null) throw new \DomainException('Cet empire ne possède pas de joueur à détacher.');
        $player=$this->player;
        $this->formerPlayer=$player;
        $this->player=null;
        $this->forgottenAt=$at->setTimezone(new \DateTimeZone('UTC'));
        if($player->currentPlayerUniverse===$this || ($this->id!==null && $player->currentPlayerUniverse?->id===$this->id)) $player->currentPlayerUniverse=null;
    }
}
