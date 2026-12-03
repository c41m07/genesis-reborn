<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Player;
use App\Service\Player\PlayerTime;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PlayerTimeExtension extends AbstractExtension
{
    public function __construct(private readonly Security $security) {}

    public function getFunctions(): array
    {
        return [new TwigFunction('player_timezone', $this->timezone(...))];
    }

    public function timezone(): string
    {
        $viewer = $this->security->getUser();

        return PlayerTime::timezone($viewer instanceof Player ? $viewer : null);
    }
}
