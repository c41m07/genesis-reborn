<?php

declare(strict_types=1);

namespace App\Service\Player;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class RegistrationTerms
{
    // Conserver le gabarit associé dans legal/terms lorsque le texte change.
    public const VERSION = 'alpha-1';

    public function __construct(
        #[Autowire('%env(REGISTRATION_TERMS_VERSION)%')]
        private readonly string $configuredVersion,
    ) {
    }

    public function activeVersion(): ?string
    {
        if ($this->configuredVersion === '') {
            return null;
        }
        if ($this->configuredVersion !== self::VERSION) {
            throw new \LogicException('La version des CGU configurée est inconnue.');
        }

        return self::VERSION;
    }
}
