<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
#[ORM\Index(name: 'native_npc_due_idx', columns: ['npc_planet', 'owner_id', 'npc_next_action_at', 'id'])]
#[ORM\Index(name: 'planet_acquisition_idx', columns: ['owner_id', 'acquired_at'])]
#[ORM\UniqueConstraint(name: 'planet_unique', columns: ['solar_system_id', 'position'])]
class Planet
{
    public const NPC_PRODUCTION_FACTOR = 5;
    public const NPC_POINTS_PER_LEVEL = 1000;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
    public SolarSystem $solarSystem;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true)]
    public ?PlayerUniverse $owner = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $acquiredAt = null;
    #[ORM\Column(length: 80)]
    public string $name;
    #[ORM\Column]
    public int $position;
    #[ORM\Column(options: ['default' => false])]
    public bool $npcPlanet = false;
    #[ORM\Column(options: ['default' => 1])]
    public int $conquestLevel = 1;
    #[ORM\Column(options: ['default' => false])]
    public bool $npcGarrisonInitialized = false;
    #[ORM\Column(options: ['default' => false])]
    public bool $npcWorldDestroyed = false;
    /** Progression du PNJ et horodatages distincts de son prochain développement et de son prochain raid. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $npcDevelopment = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $npcNextActionAt = null;

    public function productionFactorAt(\DateTimeImmutable $at): int
    {
        if ($this->owner === null) return $this->npcPlanet ? self::NPC_PRODUCTION_FACTOR : 1;
        $converted = $this->owner->forgottenAt;
        return $converted !== null && $converted <= $at ? self::NPC_PRODUCTION_FACTOR : 1;
    }

    public function nativeResearch(array $preset): array
    {
        return $this->npcDevelopment['research'] ?? $preset['research'] ?? [];
    }

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $buildingQueueStartedAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $researchQueueStartedAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $shipyardQueueStartedAt = null;
    /** Dégâts et réserves par apparition, rattachés à une acquisition continue de la planète. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $voraclysDamage = null;

    public function acquireBy(PlayerUniverse $owner, \DateTimeImmutable $at): void
    {
        if($this->owner===$owner || ($this->owner?->id!==null && $this->owner->id===$owner->id)) return;
        $this->voraclysDamage = null;
        $this->npcDevelopment = null;
        $this->npcNextActionAt = null;
        $this->owner=$owner;
        $this->acquiredAt=$at->setTimezone(new \DateTimeZone('UTC'));
    }

    /** Pour un rapport ancien, seule une possession continue depuis le relevé identifie le joueur. */
    public function confirmedOwnerNameAt(\DateTimeImmutable $at): ?string
    {
        if (!$this->acquiredAt || $this->acquiredAt > $at || !$this->owner?->isPlayerControlled()
            || $this->owner->universe->id !== $this->solarSystem->galaxy->universe->id) {
            return null;
        }

        return $this->owner->player->username;
    }

    /** Une reconquête représente une nouvelle acquisition dans les préférences de classement. */
    public function acquisitionKey(): string
    {
        return $this->id.'-'.($this->acquiredAt?->getTimestamp() ?? 'legacy');
    }

    public function coordinates(): string
    {
        return $this->solarSystem->galaxy->coordinateCode().':'.$this->solarSystem->number().':'.$this->position;
    }
}
