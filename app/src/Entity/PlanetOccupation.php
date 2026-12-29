<?php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name:'occupation_reservations_idx',columns:['occupant_id','status'])]
#[ORM\Index(name: 'occupation_due_idx', columns: ['status', 'capture_at'])]
class PlanetOccupation
{
    #[ORM\Id,ORM\GeneratedValue,ORM\Column]
    public ?int $id=null;
    #[ORM\OneToOne,ORM\JoinColumn(nullable:false)]
    public Planet $planet;
    #[ORM\ManyToOne,ORM\JoinColumn(nullable:false)]
    public PlayerUniverse $occupant;
    #[ORM\ManyToOne,ORM\JoinColumn(nullable:false)]
    public Fleet $fleet;
    #[ORM\ManyToOne,ORM\JoinColumn(nullable:false)]
    public CombatEvent $originCombat;
    #[ORM\Column(length:16)]
    public string $status='active';
    #[ORM\Column(options: ['default' => false])]
    public bool $destructive = false;
    #[ORM\Column]
    public \DateTimeImmutable $startedAt;
    #[ORM\Column]
    public \DateTimeImmutable $captureAt;
    #[ORM\Column(nullable:true)]
    public ?\DateTimeImmutable $endedAt=null;
    #[ORM\Column(length:40,nullable:true)]
    public ?string $endReason=null;
    #[ORM\Column(length:36)]
    public string $dispatchToken;

    #[ORM\Column(options: ['default' => false])]
    public bool $finalEnabled = true;
    #[ORM\Column(nullable: true)]
    public ?int $finalCombatId = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $checkedAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $nextCheckAt = null;
    #[ORM\Column(options: ['default' => 0])]
    public int $checks = 0;
    #[ORM\Column(length: 32, nullable: true)]
    public ?string $waitReason = null;

    public function revision(): string
    {
        return hash('sha256', 'occupation:'.$this->id.':'.$this->originCombat->id.':'.$this->dispatchToken);
    }

    public function isActive(): bool { return $this->status === 'active'; }
    public function reservesSlot(): bool { return $this->isActive() && !$this->destructive; }
}
