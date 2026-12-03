<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'voraclys_report_engagement', columns: ['membership_id', 'appearance_id', 'engagement_key'])]
#[ORM\Index(name: 'voraclys_report_recipient_date', columns: ['membership_id', 'created_at'])]
class VoraclysReport
{
    public const PHASES = ['assault' => 'Assaut contre Voraclys', 'pursuit' => 'Interception de Voraclys', 'siege' => 'Défense contre Voraclys',
        'moult' => 'Dernière défense contre Voraclys', 'cocoon' => 'Combat contre le cocon de Voraclys'];
    public const OUTCOMES = ['pursuit' => 'Poursuite engagée', 'survived' => 'La cible a survécu',
        'defeated' => 'Voraclys vaincu', 'freed' => 'Cocon détruit', 'devoured' => 'Colonie dévorée',
        'withdrawn' => 'Chasse interrompue', 'moult' => 'Voraclys entre en mue', 'impact' => 'Voraclys atteint le système'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly PlayerUniverse $membership,
        #[ORM\Column]
        public readonly int $appearanceId,
        #[ORM\Column(length: 64)]
        public readonly string $engagementKey,
        #[ORM\Column(length: 16)]
        public readonly string $phase,
        #[ORM\Column(length: 24)]
        public readonly string $outcome,
        #[ORM\Column(length: 255)]
        public readonly string $location,
        #[ORM\Column]
        public readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(type: 'json')]
        public readonly array $rounds,
    ) {}
}
