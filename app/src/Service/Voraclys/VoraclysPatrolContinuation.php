<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{GameEvent, Planet};
use App\Manager\GameManager;

/** Un siège conserve ses rapports et ses dégâts ; la patrouille ouvre un nouveau contact. */
final readonly class VoraclysPatrolContinuation
{
    public function __construct(private GameManager $manager) {}

    /** L'appelant détient les verrous de l'univers, de l'apparition et de la colonie. */
    public function resumeLocked(GameEvent $event, Planet $planet, \DateTimeImmutable $at): bool
    {
        $state = $event->parameters['voraclys'];
        if (isset($state['next_patrol']) || $at >= $event->endsAt || !$event->universe?->isAccessible($at)) {
            return false;
        }

        $pending = $state['pending_mechanics'] ?? null;
        $rules = $pending['rules'] ?? $state['rules'];
        $health = $pending === null
            ? VoraclysHealth::at($state, $at)
            : VoraclysHealth::carry($state, $rules, $pending['basis'], $pending['health'], $at);

        $patrol = new GameEvent();
        $patrol->name = $event->name;
        $patrol->description = $event->description;
        $patrol->type = $event->type;
        $patrol->status = $event->status;
        $patrol->visibleToPlayers = $event->visibleToPlayers;
        $patrol->universe = $event->universe;
        $patrol->startsAt = $at;
        $patrol->endsAt = $event->endsAt;
        $patrol->parameters = [
            'guided_key' => bin2hex(random_bytes(16)),
            'voraclys' => [
                'previous_siege' => $event->id,
                'depart_immediately' => true,
                'system' => $planet->solarSystem->id,
                'galaxy' => $planet->solarSystem->galaxy->id,
                'rules' => $rules,
                'phase' => 'resting',
                'health' => $health,
                'resting_since' => $at->getTimestamp(),
            ],
        ];

        // La nouvelle identité distingue les rapports, les flottes et les dégâts d'une
        // nouvelle chasse sans déplacer le cocon. Rien n'est publié hors transaction.
        $this->manager->save($patrol);
        $this->manager->flush();
        unset($event->parameters['voraclys']['pending_mechanics']);
        $event->parameters['voraclys']['next_patrol'] = $patrol->id;

        return true;
    }
}
