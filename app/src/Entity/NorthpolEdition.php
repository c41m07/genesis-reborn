<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'northpol_edition_universe_start', columns: ['universe_id', 'starts_at'])]
class NorthpolEdition
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    /** @var array<int,array{resources:array<string,int>,ships:array<string,array<string,int>>}>|array{mode:string}|null */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $rewardPackages = null;

    /** @var array<int,int>|null Identifiants de destinations explicitement fournies au lancement. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $rewardDestinations = null;

    #[ORM\Column(length: 36, nullable: true)]
    public ?string $rewardToken = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $rewardsPreparedAt = null;

    /** La préparation et la publication sont deux décisions séparées. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $publishedAt = null;

    public function calendarVersion(): string
    {
        return implode('-', [$this->startsAt->getTimestamp(), $this->dispatchAt->getTimestamp(), $this->deliveryAt->getTimestamp()]);
    }

    public function hasDailySchedule(): bool
    {
        $start = new \DateTimeImmutable($this->startsAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));

        return $start->setTimezone(new \DateTimeZone('Europe/Paris'))->format('H:i') === '00:30'
            && $this->dispatchAt == $this->deliveryAt;
    }

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Universe $universe,
        #[ORM\Column]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column]
        public \DateTimeImmutable $dispatchAt,
        #[ORM\Column]
        public \DateTimeImmutable $deliveryAt,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public ?SolarSystem $destinationSystem = null,
    ) {}
}
