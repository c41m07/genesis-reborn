<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class NorthpolPublicationAvailability
{
    public function __construct(
        #[Autowire('%kernel.environment%')] private string $environment,
        #[Autowire('%env(bool:NORTHPOL_PUBLICATION_ENABLED)%')] private bool $enabled,
    ) {}

    public function isTest(): bool
    {
        return in_array($this->environment, ['dev', 'test'], true);
    }

    public function isEnabled(): bool
    {
        return $this->isTest() || $this->enabled;
    }
}
