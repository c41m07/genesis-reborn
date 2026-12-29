<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]

#[ORM\Index(name: 'publication_target_idx', columns: ['kind', 'target_id', 'token'])]
class OutboxMessage
{
    // Les trajets du Hall restent en base jusqu’à l’échéance, même s’ils sont très longs.
    public const HALL_FLEET = 'guild_hall_fleet';
    public const NORTHPOL_FLEET = 'northpol_fleet';
    public const EVENT_KINDS = [
        \App\Message\NativeNpcDue::KIND,
        'queue',
        'fleet',
        self::HALL_FLEET,
        self::NORTHPOL_FLEET,
        \App\Message\NorthpolRewardsDue::KIND,
        \App\Message\VoraclysDue::KIND,
        \App\Message\VoraclysColonyDue::KIND,
        \App\Message\NorthpolWaveDue::KIND,
        \App\Message\NorthpolConvoyDue::DEPARTURE,
        \App\Message\NorthpolConvoyDue::DELIVERY,
        'combat',
        'universe',
        'occupation',
        'guild_project',
        'reconstruction',
        \App\Message\AdventCaptureDue::KIND,
        \App\Message\PlayerCombatSimulationDue::KIND,
        \App\Message\PlayerCombatSimulationDue::EXPIRY,
        \App\Message\PirateReconnaissanceDue::KIND,
        \App\Message\PirateAttackDue::KIND,
        \App\Message\PirateConvoyDue::KIND,
        \App\Message\PirateSurvivorsDue::KIND,
        \App\Message\MarketConvoyDue::KIND,
        \App\Message\GuildDockOrderDue::KIND,
        \App\Message\GuildAtelierShipmentDue::KIND,
        \App\Message\GuildHallConstructionDue::KIND,
        \App\Message\GuildAtelierManufacturingDue::KIND,
    ];
    public const HELD_UNTIL_DUE = [
        'universe',
        \App\Message\NativeNpcDue::KIND,
        self::HALL_FLEET,
        self::NORTHPOL_FLEET,
        \App\Message\VoraclysDue::KIND,
        \App\Message\VoraclysColonyDue::KIND,
        \App\Message\NorthpolWaveDue::KIND,
        \App\Message\NorthpolConvoyDue::DEPARTURE,
        \App\Message\NorthpolConvoyDue::DELIVERY,
        \App\Message\AdventCaptureDue::KIND,
        \App\Message\PlayerCombatSimulationDue::EXPIRY,
        \App\Message\GuildDockOrderDue::KIND,
        \App\Message\GuildAtelierShipmentDue::KIND,
        \App\Message\GuildHallConstructionDue::KIND,
        \App\Message\GuildAtelierManufacturingDue::KIND,
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\Column(length: 30)]
    public string $kind;
    #[ORM\Column]
    public int $targetId;
    #[ORM\Column(length: 36)]
    public string $token;
    #[ORM\Column]
    public \DateTimeImmutable $dueAt;
}
