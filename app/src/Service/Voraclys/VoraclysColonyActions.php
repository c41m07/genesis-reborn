<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{Fleet, GameEvent, Planet, PlayerDiscovery, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Colony\{ActionGuard, ResourceService};
use App\Service\Player\{RelationResolver, VacationCalendar};
use Psr\Clock\ClockInterface;

final readonly class VoraclysColonyActions
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repo,
        private ActionGuard $guard,
        private ResourceService $resources,
        private VoraclysColonyEffects $effects,
        private VoraclysSchedule $schedule,
        private RelationResolver $relations,
        private VacationCalendar $vacations,
        private ClockInterface $clock,
    ) {}

    private function canAid(PlayerUniverse $member, Planet $planet, string $repair): bool
    {
        if (!$member->isPlayerControlled() || !$planet->owner?->isPlayerControlled()
            || $planet->solarSystem->galaxy->universe->id !== $member->universe->id
            || $planet->owner->universe->id !== $member->universe->id) {
            return false;
        }
        if ($planet->owner->id === $member->id) {
            return true;
        }
        if (!$this->repo->one(PlayerDiscovery::class, ['playerUniverse' => $member, 'solarSystem' => $planet->solarSystem])) {
            return false;
        }
        if ($repair === 'works') {
            $guild = $this->relations->guild($member);
            return $guild !== null && $guild->id === $this->relations->guild($planet->owner)?->id;
        }
        return $this->relations->allied($member, $planet->owner);
    }

    public function visible(PlayerUniverse $member, GameEvent $event, Planet $planet): bool
    {
        $state = $planet->voraclysDamage[$event->id] ?? null;
        return $state !== null && $event->universe?->id === $member->universe->id
            && ($member->id === $planet->owner?->id || ($event->parameters['voraclys']['phase'] ?? null) !== 'assault')
            && $state['owner'] === $planet->owner?->id && $state['acquisition'] === $planet->acquisitionKey()
            && $this->canAid($member, $planet, $state['rules']['repair']);
    }

    /** Le dépôt a déjà limité ces planètes aux systèmes découverts du joueur. */
    public function mapRecoveries(PlayerUniverse $member, array $knownPlanets): array
    {
        $targets = [];
        $owners = [];
        foreach ($knownPlanets as $planet) {
            if (!$planet->voraclysDamage || !$planet->owner?->isPlayerControlled() || $planet->owner->universe->id !== $member->universe->id
                || $planet->solarSystem->galaxy->universe->id !== $member->universe->id) {
                continue;
            }
            foreach ($planet->voraclysDamage ?? [] as $eventId => $state) {
                if ($state['stage'] !== 'repair' || $state['owner'] !== $planet->owner->id || $state['acquisition'] !== $planet->acquisitionKey()) {
                    continue;
                }
                $targets[] = [$planet, $eventId, $state];
                if ($planet->owner->id !== $member->id) {
                    $owners[$planet->owner->id] = $planet->owner;
                }
            }
        }
        $relations = $owners ? $this->relations->rankingPlayerRelations($member, $this->relations->guild($member), array_values($owners)) : [];
        $links = [];
        foreach ($targets as [$planet, $eventId, $state]) {
            $relation = $relations[$planet->owner->id]['relation'] ?? '';
            $allowed = $state['rules']['repair'] === 'works' ? ['guild'] : ['guild', 'allied-guild', 'commander'];
            if ($planet->owner->id === $member->id || in_array($relation, $allowed, true)) {
                $links[$planet->id][$eventId] = $state['name'] ?? 'Voraclys';
            }
        }
        return $links;
    }

    public function shipments(PlayerUniverse $member, Planet $planet, array $state): array
    {
        if ($state['stage'] !== 'repair' || !in_array($state['rules']['repair'], ['relief', 'works'], true)) {
            return [];
        }
        return $this->repo->all(Fleet::class, [
            'playerUniverse' => $member, 'destination' => $planet, 'mission' => 'transport', 'status' => 'traveling',
        ]);
    }

    public function act(PlayerUniverse $member, GameEvent $event, Planet $planet, string $action, string $key, string $selection, int $fleetId): void
    {
        $this->manager->transaction(function () use ($member, $event, $planet, $action, $key, $selection, $fleetId): void {
            $this->guard->lockMembership($member, true);
            $this->manager->lockCurrent($event);
            $this->manager->lockCurrent($planet);
            if (!$this->visible($member, $event, $planet) || $this->vacations->isActive($member)
                || ($action !== 'aid' && $planet->owner->id !== $member->id)) {
                throw new \DomainException('Cette action n’est pas accessible à votre empire.');
            }
            if (!$this->guard->receipt($member, $key)) {
                return;
            }
            $at = $this->clock->now();
            $state = $planet->voraclysDamage[$event->id];
            switch ($action) {
                case 'tribute':
                    if (!in_array($event->status, ['planned', 'active'], true) || $state['stage'] !== 'engaged' || $state['rules']['first'] !== 'tribute'
                        || $state['bite'] !== 1 || !empty($state['paid'])) {
                        throw new \DomainException('Le tribut ne peut plus être versé.');
                    }
                    $this->schedule->postponeBiteLocked($event, $state['rules']['tribute_hours'] * 3600);
                    $this->resources->consume($planet, ['metal' => $state['rules']['tribute_metal']], true);
                    $planet->voraclysDamage[$event->id]['paid'] = true;
                    break;
                case 'start':
                    $this->effects->startLocked($event, $planet, $selection, $at);
                    break;
                case 'claim':
                    $this->repo->lockedPlanetResources($planet);
                    $this->effects->claimLocked($event, $planet, $at);
                    break;
                case 'aid':
                    if ($state['stage'] !== 'repair' || !in_array($state['rules']['repair'], ['relief', 'works'], true)
                        || !isset($state['projects'][$selection]) || $state['projects'][$selection] <= $at->getTimestamp()) {
                        throw new \DomainException('Ce chantier n’accepte plus de ravitaillement.');
                    }
                    $fleet = $this->repo->find(Fleet::class, $fleetId);
                    if ($fleet) {
                        $this->manager->lockCurrent($fleet);
                    }
                    if (!$fleet || $fleet->playerUniverse->id !== $member->id || $fleet->mission !== 'transport'
                        || $fleet->destination?->id !== $planet->id || $fleet->status !== 'traveling'
                        || !$fleet->arrivalAt || $fleet->arrivalAt <= $at) {
                        throw new \DomainException('Choisissez votre propre transport en route vers cette colonie.');
                    }
                    $fleet->navigation['voraclys_aid'] = ['event' => $event->id, 'project' => $selection, 'acquisition' => $planet->acquisitionKey()];
                    break;
                default:
                    throw new \DomainException('Action inconnue.');
            }
        });
    }

    /** Le transport et la planète ont déjà été verrouillés et la réception autorisée.
     * Seuls les matériaux nécessaires au chantier choisi sont consommés, le surplus suit le dépôt habituel.
     * @return array<string,float> Quantités effectivement remises au chantier.
     */
    public function unloadAidLocked(Fleet $fleet, Planet $planet, array $freight): array
    {
        $aid = $fleet->navigation['voraclys_aid'] ?? null;
        if (!$aid) {
            return [];
        }
        unset($fleet->navigation['voraclys_aid']);
        $state = $planet->voraclysDamage[$aid['event']] ?? [];
        $deadline = $state['projects'][$aid['project']] ?? null;
        $now = $this->clock->now();
        if (!$deadline || $deadline <= $now->getTimestamp() || $state['owner'] !== $planet->owner?->id
            || $aid['acquisition'] !== $planet->acquisitionKey() || !$this->canAid($fleet->playerUniverse, $planet, $state['rules']['repair'])) {
            return [];
        }
        $remaining = ($deadline - $now->getTimestamp()) * $state['rules']['aid_materials'] - ($state['aid_credit'][$aid['project']] ?? 0);
        $required = ceil($remaining / ($state['rules']['rebuild_hours'] * 3600));
        $delivered = [];
        foreach (VoraclysProduction::MATERIALS as $slug) {
            $quantity = min($required, floor(max(0, $freight[$slug] ?? 0)));
            if ($quantity > 0) {
                $delivered[$slug] = $quantity;
                $required -= $quantity;
            }
        }
        if ($delivered) {
            $this->effects->accelerateLocked($planet, $aid['event'], $aid['project'], array_sum($delivered), $now);
        }
        return $delivered;
    }
}
