<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{Fleet, FleetShip, GameEvent, Planet, PlanetDefense, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Fleet\{FleetDispatch, FleetFuelExpenseRecorder, FleetNavigation};
use App\Service\Notification\NotificationService;
use App\Service\Player\ProfileCosmetics;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class VoraclysHunt
{
    public const ROUND_SECONDS = 60;
    public const MAX_ROUNDS = 10;

    public function __construct(
        private GameRepository $game,
        private GameManager $manager,
        private VoraclysSchedule $schedule,
        private VoraclysRoaming $roaming,
        private VoraclysCombat $combat,
        private VoraclysBattleReports $reports,
        private VoraclysColonyEffects $effects,
        private VoraclysSorties $sorties,
        private FleetDispatch $dispatch,
        private FleetFuelExpenseRecorder $fuel,
        private FleetNavigation $navigation,
        private ProfileCosmetics $cosmetics,
        private NotificationService $notifications,
        private ClockInterface $clock,
    ) {}

    /** L’arrivée de flotte détient le verrou univers, puis ceux de la flotte et de l’apparition. */
    public function arriveLocked(GameEvent $event, Fleet $fleet, \DateTimeImmutable $at): bool
    {
        $state = $event->parameters['voraclys'] ?? [];
        $member = $fleet->playerUniverse;
        if (empty($state['rules']) || $event->type !== 'special' || !$event->visibleToPlayers
            || !isset($event->parameters['guided_key']) || !in_array($event->status, ['planned', 'active'], true)
            || $event->universe?->id !== $member->universe->id || !$member->isPlayerControlled()
            || ($fleet->navigation['voraclys_event'] ?? null) !== $event->id
            || $fleet->status !== 'traveling' || $fleet->homePlanet->owner?->id !== $member->id
            || $fleet->homePlanet->solarSystem->galaxy->universe->id !== $member->universe->id
            || $at < $event->startsAt) {
            return false;
        }
        $time = $at->getTimestamp();
        if ($fleet->mission === VoraclysSorties::ASSAULT) {
            $position = $this->roaming->at($event, $at);
            if (!in_array($position['phase'], ['resting', 'assault'], true)
                || ($state['phase'] === 'resting' && $at >= $event->endsAt)
                || $fleet->destinationSystem?->id !== $position['system']
                || $fleet->destinationSystem->galaxy->id !== $state['galaxy']
                || $fleet->destinationSystem->galaxy->universe->id !== $event->universe->id) {
                return false;
            }
            if ($state['phase'] === 'resting') {
                $state['contact_system'] = $position['system'];
                $state['phase'] = 'assault';
                $state['round'] = $state['bite'] = 0;
                $state['contact_health'] = $state['health'];
                $state['contact_rest'] = $state['resting_since'];
            }
            if (!$state['round']) {
                $state['first_contact'] = min($time, $state['first_contact'] ?? $time);
                $state['round_due'] = $state['first_contact'] + self::ROUND_SECONDS;
                $state['health'] = VoraclysHealth::percentageAt($state['contact_health'],
                    isset($state['contact_rest']) ? new \DateTimeImmutable('@'.$state['contact_rest']) : null,
                    new \DateTimeImmutable('@'.$state['first_contact']));
                $state['resting_since'] = null;
            }
        } elseif ($fleet->mission === VoraclysSorties::INTERCEPT) {
            // Le worker peut être en retard. Le contact suit l’heure nominale du vol, jamais l’heure de traitement.
            if ($state['phase'] !== 'pursuit' || empty($state['rules']['interception'])
                || $time < $state['started_at'] || $time >= $state['impact_at'] || $fleet->destination !== null
                || !$fleet->destinationSystem || $fleet->destinationSystem->id !== $state['target_system']
                || $fleet->destinationSystem->galaxy->universe->id !== $event->universe->id) {
                return false;
            }
            if (!isset($state['round_due']) || ($state['round'] === 0 && $time + self::ROUND_SECONDS < $state['round_due'])) {
                $state['round'] = 0;
                $state['round_due'] = $time + self::ROUND_SECONDS;
                $this->freezeDefense($state, $at);
            }
        } elseif ($fleet->mission === VoraclysSorties::DEFEND) {
            $planet = $fleet->destination;
            if (!in_array($state['phase'], ['pursuit', 'siege', 'moult', 'cocoon'], true) || !$planet
                || $planet->id !== ($state['target'] ?? null) || !$this->isTarget($event, $planet)
                || !$this->sorties->canDefend($member, $planet)) {
                return false;
            }
            $opening = !isset($state['round_due']) || ($state['round'] === 0 && $time + self::ROUND_SECONDS < $state['round_due']);
            if ($state['phase'] !== 'pursuit' && $opening) {
                $state['round'] = 0;
                $state['round_due'] = $time + self::ROUND_SECONDS;
                if ($time <= ($state['bite_due'] ?? $time)) {
                    $this->freezeDefense($state, $at);
                }
            }
        } else {
            return false;
        }
        // Un worker peut recevoir l’arrivée de demain avant le round d’hier. La date nominale,
        // conservée jusqu’au tir ou au retour, interdit de faire participer cette flotte trop tôt.
        $state['fleets'][$fleet->id] = $time;
        $state['members'][$member->id] = true;
        $fleet->status = 'voraclys_engaged';
        $fleet->arrivalAt = null;
        $fleet->dispatchToken = Uuid::v4()->toRfc4122();
        $event->parameters['voraclys'] = $state;
        $this->schedule->nextLocked($event);
        return true;
    }

    public function advance(int $id, string $token): void
    {
        $event = $this->game->find(GameEvent::class, $id);
        if (!$event instanceof GameEvent || !$event->universe) {
            return;
        }
        $this->manager->transaction(function () use ($event, $token): void {
            $this->manager->lockCurrent($event->universe);
            $this->manager->lockCurrent($event);
            $state = $event->parameters['voraclys'] ?? [];
            $now = $this->clock->now();
            if (!isset($state['token'], $state['due']) || !hash_equals($state['token'], $token) || $state['due'] > $now->getTimestamp()) {
                return;
            }
            $at = new \DateTimeImmutable('@'.$state['due']);
            $planet = isset($state['target']) ? $this->game->find(Planet::class, $state['target']) : null;
            // Une cible incohérente ne donne jamais le droit de verrouiller ni de libérer une colonie d’un autre univers.
            if ($planet && $planet->solarSystem->galaxy->universe->id === $event->universe->id) {
                $this->manager->lockCurrent($planet);
                // Une même échéance peut mordre puis terminer le siège. Hydrater les
                // stocks une seule fois préserve le prélèvement du premier effet.
                if (($planet->voraclysDamage[$event->id]['bite'] ?? 0) > 0 || ($state['bite_due'] ?? null) === $state['due']) {
                    $this->game->lockedPlanetResources($planet);
                }
            } else {
                $planet = null;
            }
            if (!in_array($event->status, ['active', 'planned'], true) || !$event->universe->isAccessible($now)
                || (isset($state['target']) && (!$planet || !$this->isTarget($event, $planet)))) {
                if ($planet) {
                    $this->effects->abandonLocked($event, $planet, $at);
                }
                $this->finish($event, $planet, $at, 'withdrawn');
                return;
            }
            if ($this->game->hasPendingVoraclysArrival($event, $at)) {
                $this->schedule->armLocked($event, $state['due'], $now->getTimestamp() + 5);
                return;
            }
            $fleets = $this->fleetsLocked($event, $at, $planet);
            if ($state['phase'] === 'assault' && !isset($state['target'])) {
                $first = reset($fleets);
                if (!$first) {
                    $this->finish($event, null, $at, 'withdrawn');
                    return;
                }
                $planet = $first->homePlanet;
                $this->manager->lockCurrent($planet);
                if ($planet->owner?->id !== $first->playerUniverse->id
                    || $planet->acquisitionKey() !== ($first->navigation['voraclys_origin_acquisition'] ?? null)
                    || !$this->effects->engageLocked($event, $planet)) {
                    $this->finish($event, null, $at, 'withdrawn');
                    return;
                }
                $event->parameters['voraclys'] += [
                    'target' => $planet->id, 'initiator' => $first->playerUniverse->id, 'target_acquisition' => $planet->acquisitionKey(),
                    'target_system' => $planet->solarSystem->id, 'target_galaxy' => $planet->solarSystem->galaxy->id,
                ];
            }
            if ($state['phase'] === 'pursuit') {
                // Les secours attendent à la colonie. Seules les flottes d’interception tirent en approche.
                $interceptors = array_filter($fleets, static fn (Fleet $fleet): bool => $fleet->mission === VoraclysSorties::INTERCEPT);
                if (($state['impact_at'] ?? $state['due']) === $state['due']) {
                    $this->reports->close($event, $at, 'impact');
                    foreach ($interceptors as $fleet) {
                        $this->release($event, $fleet, $at);
                    }
                    $this->impact($event, $planet, $at);
                } else {
                    $this->round($event, $planet, $interceptors, $at);
                }
            } else {
                // Le tir des secours arrivés à cet instant précède la morsure, même si les messages étaient inversés.
                $biteNow = ($state['bite_due'] ?? null) === $state['due'];
                if (($state['round_due'] ?? null) === $state['due'] || ($biteNow && $fleets && isset($state['round_due']))) {
                    $this->round($event, $planet, $fleets, $at);
                }
                if ($biteNow && in_array($event->parameters['voraclys']['phase'], ['siege', 'moult'], true)) {
                    $this->bite($event, $planet, $at);
                }
            }
            $this->schedule->nextLocked($event);
        });
    }

    private function isTarget(GameEvent $event, Planet $planet): bool
    {
        $state = $event->parameters['voraclys'];
        return $planet->owner?->isPlayerControlled() && $planet->owner->id === $state['initiator']
            && $planet->owner->universe->id === $event->universe->id && $planet->solarSystem->galaxy->universe->id === $event->universe->id
            && $planet->acquisitionKey() === $state['target_acquisition'] && $planet->solarSystem->id === $state['target_system']
            && $planet->solarSystem->galaxy->id === $state['target_galaxy'];
    }

    /** @return list<Fleet> L’ordre nominal départage deux arrivées, indépendamment de l’ordre des transactions MariaDB. */
    private function fleetsLocked(GameEvent $event, \DateTimeImmutable $at, ?Planet $planet, bool $all = false): array
    {
        $state = $event->parameters['voraclys'];
        $arrivals = $state['fleets'] ?? [];
        $ids = array_keys($arrivals);
        usort($ids, static fn(int $a, int $b): int => ($arrivals[$a] <=> $arrivals[$b]) ?: ($a <=> $b));
        $fleets = [];
        foreach ($ids as $id) {
            if (!$all && $arrivals[$id] > $at->getTimestamp()) {
                continue;
            }
            $fleet = $this->game->find(Fleet::class, $id);
            if ($fleet) {
                $this->manager->lockCurrent($fleet);
            }
            if (!$fleet || $fleet->status !== 'voraclys_engaged' || ($fleet->navigation['voraclys_event'] ?? null) !== $event->id
                || $fleet->playerUniverse->universe->id !== $event->universe->id) {
                unset($event->parameters['voraclys']['fleets'][$id]);
                continue;
            }
            if (!$all && (!$fleet->playerUniverse->isPlayerControlled() || ($fleet->mission === VoraclysSorties::DEFEND
                && (!$planet || !$this->sorties->canDefend($fleet->playerUniverse, $planet))))) {
                $this->release($event, $fleet, $at);
                continue;
            }
            $fleets[] = $fleet;
        }
        return $fleets;
    }

    private function impact(GameEvent $event, Planet $planet, \DateTimeImmutable $at): void
    {
        $state = &$event->parameters['voraclys'];
        if (isset($state['round_due'])) {
            // Un tour en cours est interrompu à l’impact, avant tout nouveau tir.
            $state['resting_since'] = $at->getTimestamp();
            unset($state['defense_base'], $state['defense_rest']);
        }
        unset($state['impact_at']);
        $state['phase'] = 'siege';
        $state['bite_due'] = $at->getTimestamp() + 3600 * $state['rules']['bite_hours'];
        $this->openDefense($event, $planet, $at);
        $this->notice($event, 'Voraclys atteint la colonie. La défense orbitale commence.');
    }

    private function round(GameEvent $event, Planet $planet, array $fleets, \DateTimeImmutable $at): void
    {
        $state = &$event->parameters['voraclys'];
        $phase = $state['phase'];
        $rest = $state['resting_since'] ?? null;
        $before = $state['defense_base'] ?? $state['health'];
        $idle = $state['defense_rest'] ?? $rest;
        unset($state['defense_rest'], $state['defense_base']);
        if ($rest !== null) {
            $this->freezeHealth($state, new \DateTimeImmutable('@'.max($rest, $at->getTimestamp() - self::ROUND_SECONDS)));
        }
        ++$state['round'];
        foreach ($fleets as $fleet) {
            $this->fuel->consumeCombatOrbitLocked($fleet);
        }
        $healthBefore = $state['health'];
        $result = $this->combat->strike($event, $fleets, in_array($phase, ['assault', 'pursuit'], true) ? null : $planet, $at->getTimestamp());
        if (!$result['present'] && $idle !== null) {
            $state['health'] = VoraclysHealth::percentageAt($before, new \DateTimeImmutable('@'.$idle), $at);
        }
        $this->reports->record($event, $planet, $fleets, $result, $healthBefore, $at);
        $column = $phase === 'assault' ? 'damage_attack' : ($phase === 'cocoon' ? 'damage_cocoon' : 'damage_defense');
        foreach ($result['damage'] as $member => $damage) {
            if ($damage > 0) {
                $state[$column][$member] = ($state[$column][$member] ?? 0) + $damage;
                $state['members'][$member] = true;
            }
        }
        $this->recordLosses($event, $result['losses']);
        if ($state['health'] <= 0) {
            if ($phase === 'cocoon') {
                $this->effects->cocoonDefeatedLocked($event, $planet, $at);
                $this->finish($event, $planet, $at, 'devoured', true);
            } else {
                $this->effects->endLocked($event, $planet, true, $at);
                $this->finish($event, $planet, $at, 'defeated');
            }
            return;
        }
        if ($result['survivors'] && $state['round'] < self::MAX_ROUNDS) {
            $state['round_due'] = $at->getTimestamp() + self::ROUND_SECONDS;
            return;
        }
        $this->reports->close($event, $at, $phase === 'assault' ? 'pursuit' : 'survived');
        unset($state['round_due']);
        $state['resting_since'] = $phase === 'cocoon' ? null : $at->getTimestamp();
        if ($phase === 'assault') {
            $state['phase'] = 'pursuit';
            $state['started_at'] = $at->getTimestamp();
            $state['impact_at'] = $state['started_at'] + 3600 * $state['rules']['pursuit_hours'];
            $this->notice($event, 'Voraclys a survécu. Il poursuit la colonie de départ du premier assaillant.');
        }
        // Les engagements arrivés hors ordre après cette échéance restent en attente du round suivant.
        foreach ($fleets as $fleet) {
            $this->release($event, $fleet, $at);
        }
        if (!empty($state['fleets'])) {
            if ($phase === 'assault') {
                foreach ($this->fleetsLocked($event, $at, $planet, true) as $fleet) {
                    $this->release($event, $fleet, new \DateTimeImmutable('@'.max($at->getTimestamp(), $state['fleets'][$fleet->id])));
                }
            } elseif ($phase === 'pursuit') {
                // Une arrivée ultérieure a pu précéder ce message dans le worker. Le prochain tour
                // repart de cette arrivée nominale, sans entraîner les secours qui attendent le siège.
                $future = array_filter($this->fleetsLocked($event, $at, $planet, true),
                    static fn (Fleet $fleet): bool => $fleet->mission === VoraclysSorties::INTERCEPT);
                if ($future) {
                    $first = reset($future);
                    $start = $state['fleets'][$first->id];
                    $state['round'] = 0;
                    $state['round_due'] = $start + self::ROUND_SECONDS;
                    $this->freezeDefense($state, new \DateTimeImmutable('@'.$start));
                }
            } else {
                $state['round'] = 0;
                $state['round_due'] = min($state['fleets']) + self::ROUND_SECONDS;
            }
        }
    }

    private function bite(GameEvent $event, Planet $planet, \DateTimeImmutable $at): void
    {
        $state = &$event->parameters['voraclys'];
        if ($state['phase'] === 'moult') {
            $this->effects->endLocked($event, $planet, false, $at);
            $this->finish($event, $planet, $at, 'devoured');
            return;
        }
        $number = ++$state['bite'];
        $this->effects->biteLocked($event, $planet, $number, $at);
        $choice = ['first', 'second', 'third'][$number - 1];
        $label = VoraclysRules::CHOICES[$choice][1][$state['rules'][$choice]];
        $this->notice($event, sprintf('Voraclys inflige sa morsure %d sur 3. %s.', $number, $label));
        if ($number < 3) {
            $state['bite_due'] = $at->getTimestamp() + $state['rules']['bite_hours'] * 3600;
            if (!isset($state['round_due'])) {
                $this->openDefense($event, $planet, $at);
            }
            return;
        }
        unset($state['bite_due']);
        $third = $state['rules']['third'];
        if ($third === 'moult') {
            $this->freezeHealth($state, $at);
            $state['resting_since'] = $at->getTimestamp();
            $consumed = $planet->voraclysDamage[$event->id]['consumed'] ?? 0;
            $state['health'] = min(100, $state['health'] + 100 * $consumed * $state['rules']['moult_health_per_unit'] / $state['rules']['max_health']);
            $this->reports->close($event, $at, 'moult');
            $state['phase'] = 'moult';
            $this->openDefense($event, $planet, $at);
            $state['bite_due'] = $at->getTimestamp() + self::MAX_ROUNDS * self::ROUND_SECONDS;
            return;
        }
        if ($third === 'breath') {
            // Le round à cette échéance a déjà pu débiter l’orbite et la composition des flottes.
            $this->manager->flush();
            $fleets = $this->fleetsLocked($event, $at, $planet);
            $result = $this->combat->strike($event, $fleets, null, $at->getTimestamp(), true);
            $this->recordLosses($event, $result['losses']);
            $this->reports->record($event, $planet, $fleets, $result, $state['health'], $at, true);
        }
        $this->effects->endLocked($event, $planet, false, $at);
        if ($third === 'cocoon') {
            $this->reports->close($event, $at, 'devoured');
            $state['phase'] = 'cocoon';
            $state['health'] = 100;
            $state['resting_since'] = null;
            $this->openDefense($event, $planet, $at);
            return;
        }
        $this->finish($event, $planet, $at, 'devoured');
    }

    /** L’absence de vaisseaux et de défenses actives laisse la créature récupérer jusqu’à la prochaine arrivée. */
    private function openDefense(GameEvent $event, Planet $planet, \DateTimeImmutable $at): void
    {
        $state = &$event->parameters['voraclys'];
        $state['round'] = 0;
        unset($state['round_due']);
        $fleets = $state['fleets'] ?? [];
        $start = $fleets ? min($fleets) : null;
        if ($state['phase'] !== 'cocoon' && array_sum(array_column($this->game->all(PlanetDefense::class, ['planet' => $planet]), 'quantity')) > 0) {
            $start = $at->getTimestamp();
        }
        if ($start !== null) {
            $state['round_due'] = max($start, $at->getTimestamp()) + self::ROUND_SECONDS;
            if ($start <= $at->getTimestamp()) {
                $this->freezeDefense($state, $at);
            }
        }
    }

    private function freezeDefense(array &$state, \DateTimeImmutable $at): void
    {
        if (isset($state['resting_since'])) {
            $state['defense_base'] = $state['health'];
            $state['defense_rest'] = $state['resting_since'];
        }
        // Un second worker peut enregistrer une arrivée nominalement antérieure au premier contact reçu.
        if (isset($state['defense_rest'])) {
            $state['health'] = $state['defense_base'];
            $state['resting_since'] = $state['defense_rest'];
        }
        $this->freezeHealth($state, $at);
    }

    private function freezeHealth(array &$state, \DateTimeImmutable $at): void
    {
        if (isset($state['resting_since']) && $state['phase'] !== 'cocoon') {
            $state['health'] = VoraclysHealth::percentageAt($state['health'], new \DateTimeImmutable('@'.$state['resting_since']), $at);
        }
        $state['resting_since'] = null;
    }

    private function recordLosses(GameEvent $event, array $losses): void
    {
        foreach ($losses as $member => $lost) {
            if ($lost > 0) {
                $state = &$event->parameters['voraclys'];
                $state['losses'][$member] = ($state['losses'][$member] ?? 0) + $lost;
            }
        }
    }

    private function finish(GameEvent $event, ?Planet $planet, \DateTimeImmutable $at, string $phase, bool $cocoonKilled = false): void
    {
        $state = &$event->parameters['voraclys'];
        // Inclure les renforts arrivés hors ordre. Un rechargement sous verrou doit revoir le débit du dernier round.
        $this->manager->flush();
        foreach ($this->fleetsLocked($event, $at, $planet, true) as $fleet) {
            $release = max($at->getTimestamp(), $state['fleets'][$fleet->id]);
            $this->release($event, $fleet, new \DateTimeImmutable('@'.$release));
        }
        $this->reports->close($event, $at, $cocoonKilled ? 'freed' : $phase);
        $state['phase'] = $phase;
        $state['resting_since'] = null;
        unset($state['round_due'], $state['bite_due'], $state['impact_at']);
        $this->schedule->armLocked($event, null);
        $message = match ($phase) {
            'defeated' => 'Voraclys est vaincu. La colonie est sauvée.',
            'withdrawn' => 'La chasse est interrompue. Voraclys se retire.',
            default => $cocoonKilled ? 'Le cocon de Voraclys est détruit.' : 'Voraclys a dévoré la colonie.',
        };
        $ids = array_keys($state['members'] ?? []);
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            $member = $this->game->find(PlayerUniverse::class, $id);
            if (!$member?->isPlayerControlled() || $member->universe->id !== $event->universe->id) {
                continue;
            }
            $attack = $state['damage_attack'][$id] ?? 0;
            $defense = $state['damage_defense'][$id] ?? 0;
            $report = sprintf('%s Votre bilan : %s dégâts en assaut, %s en défense, %d vaisseaux perdus.', $message,
                number_format($attack, 1, ',', ' '), number_format($defense, 1, ',', ' '), $state['losses'][$id] ?? 0);
            $initiator = $id === ($state['initiator'] ?? null);
            if ($phase === 'defeated' && (($initiator && $attack + $defense > 0) || (!$initiator && $defense > 0))) {
                $this->manager->lockCurrent($member->player);
                $this->cosmetics->grantVoraclysTitleLocked($member->player, $initiator, $at);
                $report .= $initiator ? ' Titre obtenu : Brise-croc de Voraclys.' : ' Titre obtenu : Garde du dernier rempart.';
            }
            $this->notifications->enqueue($member, $report, 'combat');
        }
    }

    private function notice(GameEvent $event, string $message): void
    {
        $recipients = [];
        foreach (array_keys($event->parameters['voraclys']['members'] ?? []) as $id) {
            $member = $this->game->find(PlayerUniverse::class, $id);
            if ($member?->isPlayerControlled() && $member->universe->id === $event->universe->id) {
                $recipients[] = $member;
            }
        }
        $this->notifications->enqueueMany($recipients, $message, 'combat');
    }

    private function release(GameEvent $event, Fleet $fleet, \DateTimeImmutable $at): void
    {
        unset($event->parameters['voraclys']['fleets'][$fleet->id]);
        $fleet->releaseOrbitFuel();
        $rows = $this->game->all(FleetShip::class, ['fleet' => $fleet]);
        if (array_sum(array_column($rows, 'quantity')) > 0) {
            // Le retour normal conserve les survivants, y compris si le port est conquis pendant le trajet.
            $fleet->returnPlanet = $fleet->homePlanet;
            $fleet->status = 'returning';
            $fleet->departureAt = $at;
            $fleet->arrivalAt = $at->modify('+'.max(1, $fleet->travelSeconds).' seconds');
            $this->navigation->beginLeg($fleet, $at);
            $this->dispatch->schedule($fleet);
            return;
        }
        foreach ($rows as $row) {
            $this->manager->remove($row);
        }
        $fleet->status = 'completed';
        $fleet->cargo = [];
        $fleet->reservedFuel = $fleet->storedFuel = 0;
        $fleet->arrivalAt = null;
        $fleet->dispatchToken = Uuid::v4()->toRfc4122();
    }
}
