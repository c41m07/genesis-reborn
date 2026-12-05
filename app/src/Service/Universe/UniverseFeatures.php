<?php

declare(strict_types=1);

namespace App\Service\Universe;

use App\Entity\Universe;
use App\Service\Northpol\NorthpolPublicationAvailability;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class UniverseFeatures
{
    public const OPTIONS = [
        'guilds_enabled' => ['Guildes autorisées', true],
        'planet_conquest' => ['Conquête de planètes PNJ autorisée', true],
        Universe::PIRATE_CAMPAIGN_FEATURE => ['Campagne pirate', true],
        Universe::GUILD_HALL => ['Hall de guilde', true],
        Universe::NAVIGATION => ['Navigation intergalactique', true],
        Universe::NORTHPOL => ['Publication de la Défense de Northpol', false],
        Universe::FORGOTTEN_EMPIRES => ['Empires oubliés, vacances et occupations', false],
        Universe::INACTIVITY_WARNINGS => ['Courriels d’inactivité à J14 et J27', false],
    ];

    public function __construct(
        private NorthpolPublicationAvailability $northpol,
        #[Autowire('%env(bool:GUILD_HALL_ENABLED)%')] private bool $hall,
        #[Autowire('%env(bool:FORGOTTEN_EMPIRES_ENABLED)%')] private bool $empires,
        #[Autowire('%env(bool:EMPIRE_INACTIVITY_WARNINGS_ENABLED)%')] private bool $warnings,
    ) {}

    public static function defaults(): array
    {
        return array_map(static fn (array $option): bool => $option[1], self::OPTIONS);
    }

    /** Un ancien formulaire peut omettre des clés. Seuls les choix transmis sont enregistrés. */
    public static function submitted(array $values): array
    {
        $choices = [];
        foreach (array_intersect_key($values, self::OPTIONS) as $key => $value) {
            if (in_array($key, ['guilds_enabled', 'planet_conquest'], true)) {
                $choices[$key] = filter_var($value, FILTER_VALIDATE_BOOL);
                continue;
            }
            $choices[$key] = match ($value) {
                '1', 1, true => true,
                '0', 0, false => false,
                default => throw new \DomainException('Choix invalide pour « '.self::OPTIONS[$key][0].' ».'),
            };
        }
        return $choices;
    }

    public function forForm(Universe $universe, array $catalogFeatures): array
    {
        return array_replace($catalogFeatures, [
            Universe::GUILD_HALL => $universe->featureEnabled(Universe::GUILD_HALL, $this->hall),
            Universe::NORTHPOL => $this->northpol->isEnabled($universe),
            Universe::FORGOTTEN_EMPIRES => $universe->featureEnabled(Universe::FORGOTTEN_EMPIRES, $this->empires),
            Universe::INACTIVITY_WARNINGS => $universe->featureEnabled(Universe::INACTIVITY_WARNINGS, $this->warnings),
        ]);
    }
}
