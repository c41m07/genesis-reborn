<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\{Planet, PlayerUniverse};
use App\Service\Fleet\{DestinationCatalogue, IntergalacticDeparturePolicy};
use Twig\Attribute\AsTwigFunction;

final readonly class ReportAttackExtension
{
    public function __construct(
        private DestinationCatalogue $destinations,
        private IntergalacticDeparturePolicy $departures,
    ) {}

    #[AsTwigFunction('report_attack_available')]
    public function available(PlayerUniverse $viewer, ?Planet $origin, Planet $target): bool
    {
        if ($origin?->owner?->id !== $viewer->id || $target->owner?->id === $viewer->id
            || !$this->destinations->canPrefill($viewer, $target, 'attack')) {
            return false;
        }
        try {
            $this->departures->corridor($viewer, $origin, $target, 'attack', false);
        } catch (\DomainException) {
            return false;
        }

        return true;
    }
}
