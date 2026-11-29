<?php

declare(strict_types=1);

namespace App\Service\Player;

use App\Entity\{Player, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;

final readonly class ColonyOrderPreferences
{
    public function __construct(private GameManager $manager, private GameRepository $repo, private ClockInterface $clock) {}

    public function save(Player $player, PlayerUniverse $member, array $positions): void
    {
        $this->manager->transaction(function () use ($player, $member, $positions): void {
            $this->manager->lockCurrent($player);
            if ($player->currentPlayerUniverse?->id !== $member->id || $member->player?->id !== $player->id
                || !$member->isPlayerControlled() || !$member->universe->isAccessible($this->clock->now())) {
                throw new \DomainException('Votre univers actif a changé. Rouvrez les préférences.');
            }

            $owned = $this->repo->planets($member->universe, $member);
            $order = [];
            foreach ($owned as $planet) {
                $key = $planet->acquisitionKey();
                $rank = filter_var($positions[$key] ?? null, FILTER_VALIDATE_INT);
                if ($rank === false || $rank < 1 || $rank > count($owned) || isset($order[$rank])) {
                    throw new \DomainException('Vérifiez la liste de vos colonies et attribuez une position différente à chacune.');
                }
                $order[$rank] = $key;
            }
            if (count($positions) !== count($owned) || !$owned) {
                throw new \DomainException('Votre liste de colonies a changé. Vérifiez son ordre avant de l’enregistrer.');
            }
            ksort($order, SORT_NUMERIC);
            $player->preferences['colonyOrder'][$member->id] = array_values($order);
        });
    }
}
