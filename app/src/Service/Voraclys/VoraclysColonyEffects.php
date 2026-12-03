<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{GameEvent, OutboxMessage, Planet, PlanetBuilding, PlanetDefense};
use App\Manager\GameManager;
use App\Message\VoraclysColonyDue;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ResourceService;
use App\Service\Queue\QueueService;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class VoraclysColonyEffects
{
    public function __construct(
        private GameManager $manager,
        private GameRepository $repo,
        private ResourceService $resources,
        private GameCatalog $catalog,
        private QueueService $queues,
        private ClockInterface $clock,
    ) {}

    /** L'univers, l'événement et la planète sont déjà verrouillés par la chasse. */
    public function engageLocked(GameEvent $event, Planet $planet): bool
    {
        if (!$planet->owner?->isPlayerControlled() || $event->universe?->id !== $planet->owner->universe->id
            || $planet->solarSystem->galaxy->universe->id !== $event->universe->id) {
            return false;
        }
        if (isset($planet->voraclysDamage[$event->id])) {
            return $this->matches($event, $planet);
        }
        $planet->voraclysDamage[$event->id] = [
            'owner' => $planet->owner->id, 'acquisition' => $planet->acquisitionKey(),
            'stage' => 'engaged', 'name' => $event->name, 'bite' => 0, 'consumed' => 0,
            'rules' => $event->parameters['voraclys']['rules'],
        ];
        return true;
    }

    private function matches(GameEvent $event, Planet $planet): bool
    {
        $state = $planet->voraclysDamage[$event->id] ?? [];
        return isset($state['owner']) && $state['owner'] === $planet->owner?->id
            && $state['acquisition'] === $planet->acquisitionKey()
            && $event->universe?->id === $planet->owner->universe->id;
    }

    public function biteLocked(GameEvent $event, Planet $planet, int $number, \DateTimeImmutable $at): void
    {
        if (!$this->matches($event, $planet)) {
            return;
        }
        $state = $planet->voraclysDamage[$event->id];
        if ($state['stage'] !== 'engaged' || $state['bite'] + 1 !== $number || $number > 3) {
            return;
        }
        $rows = $this->resources->materialize($planet, $at);
        $rules = $state['rules'];
        $effect = $rules[['first', 'second', 'third'][$number - 1]];
        $state['bite'] = $number;
        $this->feedParasite($state, $rows, $at);
        switch ($effect) {
            case 'plunder':
            case 'hydrogen':
            case 'debris':
            case 'feast':
                $percent = $effect === 'feast' ? 100 : $rules['stock_percent'];
                $materials = $effect === 'hydrogen' ? ['hydrogen'] : VoraclysProduction::MATERIALS;
                foreach ($materials as $slug) {
                    if (!isset($rows[$slug])) {
                        continue;
                    }
                    $taken = $percent === 100 ? $rows[$slug]->currentStock : floor($rows[$slug]->currentStock * $percent / 100);
                    $rows[$slug]->currentStock -= $taken;
                    if ($effect === 'debris') {
                        $state['debris'][$slug] = $taken;
                    } else {
                        $state['consumed'] += $taken;
                    }
                }
                break;
            case 'walls':
            case 'breach':
                foreach ($this->repo->all(PlanetDefense::class, ['planet' => $planet]) as $defense) {
                    $quantity = (int) ceil($defense->quantity * $rules['defense_percent'] / 100);
                    $defense->quantity -= $quantity;
                    $held = $state['defenses'][$defense->slug][$defense->tier] ?? 0;
                    $state['defenses'][$defense->slug][$defense->tier] = $held + $quantity;
                }
                break;
            case 'parasite':
                $state['parasite_at'] = $at->getTimestamp();
                break;
            case 'mines':
            case 'shipyard':
                $state[$effect] = true;
                break;
            case 'cocoon':
                if (!empty($rules['cocoon_drains_stocks'])) {
                    foreach (['electricity', 'hydrogen'] as $resource) {
                        if (isset($rows[$resource])) {
                            $rows[$resource]->currentStock = 0.0;
                        }
                    }
                }
                $state['cocoon'] = true;
                break;
            case 'mark':
                $buildings = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe)['catalog']['buildings'];
                foreach ($this->repo->all(PlanetBuilding::class, ['planet' => $planet], ['level' => 'DESC', 'id' => 'ASC']) as $row) {
                    if ($row->level > 0 && isset($buildings[$row->slug]['production_resource'])) {
                        $state['marked'] = $row->slug;
                        break;
                    }
                }
                break;
            case 'core':
                $state['output_percent'] = 0;
                break;
        }
        if ($number === 3 && isset($state['marked'])) {
            $state['damaged_installation'] = $state['marked'];
        }
        $this->schedule($planet, $state);
        $planet->voraclysDamage[$event->id] = $state;
        $this->resources->refreshProduction($planet);
    }

    /** Le parasite prélève par heures entières, sans répéter les échéances déjà réglées. */
    private function feedParasite(array &$state, array $rows, \DateTimeImmutable $at): void
    {
        if (!isset($state['parasite_at'])) {
            return;
        }
        $hours = max(0, intdiv($at->getTimestamp() - $state['parasite_at'], 3600));
        foreach (array_keys(VoraclysRules::PARASITE_RESOURCES) as $resource) {
            $rate = $state['rules']['parasite_'.$resource.'_hour'] ?? 0;
            if ($rate <= 0 || !isset($rows[$resource])) {
                continue;
            }
            $taken = min(floor($rows[$resource]->currentStock), $rate * $hours);
            $rows[$resource]->currentStock -= $taken;
            $state['consumed'] += $taken;
        }
        $state['parasite_at'] += $hours * 3600;
    }

    public function endLocked(GameEvent $event, Planet $planet, bool $victory, \DateTimeImmutable $at): void
    {
        if (!$this->matches($event, $planet)) {
            return;
        }
        $state = $planet->voraclysDamage[$event->id];
        if ($state['stage'] !== 'engaged') {
            return;
        }
        if ($victory && $state['bite'] === 0) {
            unset($planet->voraclysDamage[$event->id]);
            return;
        }
        $rows = $this->resources->materialize($planet, $at);
        $this->feedParasite($state, $rows, $at);
        unset($state['parasite_at'], $state['token']);
        $planet->voraclysDamage[$event->id] = $state;
        $rules = $state['rules'];
        if ($victory || $rules['colony'] === 'scarred') {
            $this->finish($event->id, $planet, $at, !$victory);
            return;
        }
        $state['stage'] = 'repair';
        $state['output_percent'] = match ($rules['colony']) {
            'ravaged', 'evacuated' => 0,
            default => min($state['output_percent'] ?? 100, $rules['ration_percent']),
        };
        $state['evacuated'] = $rules['colony'] === 'evacuated';
        $planet->voraclysDamage[$event->id] = $state;
        if (in_array($rules['repair'], ['relief', 'works'], true)) {
            $this->startLocked($event, $planet, 'metal', $at);
        }
        $this->resources->refreshProduction($planet);
    }

    public function abandonLocked(GameEvent $event, Planet $planet, \DateTimeImmutable $at): void
    {
        if ($this->matches($event, $planet) && ($planet->voraclysDamage[$event->id]['bite'] ?? 0) > 0) {
            $this->finish($event->id, $planet, $at, false);
        } else {
            unset($planet->voraclysDamage[$event->id]);
        }
    }

    public function cocoonDefeatedLocked(GameEvent $event, Planet $planet, \DateTimeImmutable $at): void
    {
        if (!$this->matches($event, $planet)) {
            return;
        }
        $state = $planet->voraclysDamage[$event->id];
        if (empty($state['cocoon'])) {
            return;
        }
        // Un secteur déjà réparé a pu rester sous rationnement jusqu'à ce coup final.
        $this->resources->materialize($planet, $at);
        unset($state['cocoon']);
        $planet->voraclysDamage[$event->id] = $state;
        if ($state['stage'] === 'repair' && $state['rules']['repair'] === 'recapture') {
            $this->startLocked($event, $planet, 'metal', $at);
        } elseif ($state['stage'] === 'repair' && ($state['projects'] ?? null) === []) {
            $this->finish($event->id, $planet, $at, false);
            return;
        }
        $this->resources->refreshProduction($planet);
    }

    public function startLocked(GameEvent $event, Planet $planet, string $priority, \DateTimeImmutable $at): void
    {
        if (!$this->matches($event, $planet)) {
            throw new \DomainException('Cette colonie a changé de propriétaire.');
        }
        $state = $planet->voraclysDamage[$event->id];
        $rules = $state['rules'];
        if ($state['stage'] !== 'repair' || isset($state['projects']) || ($rules['repair'] === 'recapture' && !empty($state['cocoon']))) {
            throw new \DomainException('La reconstruction ne peut pas commencer à cette étape.');
        }
        $projects = ['all'];
        if ($rules['repair'] === 'gradual') {
            if (!in_array($priority, VoraclysProduction::MATERIALS, true)) {
                throw new \DomainException('Sélectionnez une production à rétablir en premier.');
            }
            $projects = [$priority, ...array_diff(VoraclysProduction::MATERIALS, [$priority])];
        } elseif ($rules['repair'] === 'works') {
            $projects = ['mines', 'shipyard'];
        }
        foreach ($projects as $i => $project) {
            $fraction = $rules['repair'] === 'gradual' ? ($i + 1) / count($projects) : 1;
            $state['projects'][$project] = $at->getTimestamp() + (int) ceil($fraction * $rules['rebuild_hours'] * 3600);
        }
        $this->schedule($planet, $state);
        $planet->voraclysDamage[$event->id] = $state;
    }

    /** Appelé après un versement volontaire qui a effectivement atteint la colonie. */
    public function accelerateLocked(Planet $planet, int $eventId, string $project, float $materials, \DateTimeImmutable $at): void
    {
        $state = $planet->voraclysDamage[$eventId];
        if (!isset($state['projects'][$project])) {
            return;
        }
        // Un petit convoi conserve sa fraction de seconde pour le prochain versement.
        $price = $state['rules']['aid_materials'];
        $credit = ($state['aid_credit'][$project] ?? 0) + (int) $materials * $state['rules']['rebuild_hours'] * 3600;
        $seconds = intdiv($credit, $price);
        $state['aid_credit'][$project] = $credit % $price;
        $state['projects'][$project] = max($at->getTimestamp(), $state['projects'][$project] - $seconds);
        $planet->voraclysDamage[$eventId] = $state;
        $this->progress($planet, $eventId, $at);
    }

    public function process(int $planetId, string $token): void
    {
        // Identifier les verrous hors transaction pour que la première lecture courante
        // suive le verrou commun à toutes les actions concurrentes de cet univers.
        $planet = $this->repo->find(Planet::class, $planetId);
        if (!$planet) {
            return;
        }
        $universe = $planet->solarSystem->galaxy->universe;
        $this->manager->transaction(function () use ($universe, $planet, $token): void {
            $this->manager->lockCurrent($universe);
            $this->manager->lockCurrent($planet);
            foreach ($planet->voraclysDamage ?? [] as $eventId => $state) {
                if (($state['token'] ?? null) !== $token || $state['owner'] !== $planet->owner?->id
                    || $state['acquisition'] !== $planet->acquisitionKey() || $state['due'] > $this->clock->now()->getTimestamp()) {
                    continue;
                }
                $this->repo->lockedPlanetResources($planet);
                // Un round, une morsure ou un retrait déjà échu peut mettre fin au parasite.
                // Laisser d'abord la chasse régler ses propres échéances dans l'ordre nominal.
                if (isset($state['parasite_at'])) {
                    $event = $this->repo->find(GameEvent::class, $eventId);
                    if (!$event) {
                        $this->finish((int) $eventId, $planet, $this->clock->now(), false);
                        return;
                    }
                    $this->manager->lockCurrent($event);
                    if (!in_array($event->status, ['planned', 'active'], true) || !$universe->isAccessible($this->clock->now())) {
                        $this->abandonLocked($event, $planet, $this->clock->now());
                        return;
                    }
                    $hunt = $event->parameters['voraclys'];
                    $deadlines = array_filter([$hunt['due'] ?? null, $hunt['round_due'] ?? null, $hunt['bite_due'] ?? null], 'is_int');
                    if ($deadlines && min($deadlines) <= $this->clock->now()->getTimestamp()) {
                        $this->schedule($planet, $state, $this->clock->now()->getTimestamp() + 60);
                        $planet->voraclysDamage[$eventId] = $state;
                        return;
                    }
                }
                $this->progress($planet, (int) $eventId, $this->clock->now());
                return;
            }
        });
    }

    private function progress(Planet $planet, int $eventId, \DateTimeImmutable $at): void
    {
        $state = $planet->voraclysDamage[$eventId];
        if (isset($state['parasite_at'])) {
            $this->feedParasite($state, $this->resources->materialize($planet, $at), $at);
        }
        $projects = $state['projects'] ?? [];
        asort($projects);
        foreach ($projects as $project => $due) {
            if ($due > $at->getTimestamp()) {
                break;
            }
            $step = new \DateTimeImmutable('@'.$due);
            $this->resources->materialize($planet, $step);
            unset($state['projects'][$project]);
            $closed = $project === 'shipyard' ? $this->closedQueues($planet) : [];
            if ($project === 'shipyard') {
                unset($state['shipyard'], $state['evacuated']);
            } elseif ($project === 'mines') {
                $state['restored'] = array_fill_keys(VoraclysProduction::MATERIALS, true);
            } else {
                $state['restored'][$project] = true;
            }
            $planet->voraclysDamage[$eventId] = $state;
            $this->queues->reopenVoraclysQueuesLocked($planet, $closed, $step);
            if ($state['projects'] === [] && empty($state['cocoon'])) {
                $this->finish($eventId, $planet, $step, false);
                return;
            }
            $this->resources->refreshProduction($planet);
        }
        $this->schedule($planet, $state);
        $planet->voraclysDamage[$eventId] = $state;
    }

    private function schedule(Planet $planet, array &$state, ?int $publishAt = null): void
    {
        $due = $state['projects'] ?? [];
        if (isset($state['parasite_at'])) {
            $due[] = $state['parasite_at'] + 3600;
        }
        $state['token'] = null;
        $state['due'] = $due ? min($due) : null;
        if ($state['due'] === null) {
            return;
        }
        $message = new OutboxMessage();
        $message->kind = VoraclysColonyDue::KIND;
        $message->targetId = $planet->id;
        $message->dueAt = new \DateTimeImmutable('@'.($publishAt ?? $state['due']));
        $state['token'] = $message->token = Uuid::v4()->toRfc4122();
        $this->manager->save($message);
    }

    private function closedQueues(Planet $planet): array
    {
        return array_filter(['building', 'shipyard', 'research'], static fn(string $type): bool => VoraclysProduction::queueClosed($planet, $type));
    }

    private function finish(int $eventId, Planet $planet, \DateTimeImmutable $at, bool $scar): void
    {
        $state = $planet->voraclysDamage[$eventId];
        $closed = $this->closedQueues($planet);
        $this->resources->materialize($planet, $at);
        unset($planet->voraclysDamage[$eventId]);
        foreach ($state['defenses'] ?? [] as $slug => $tiers) {
            foreach ($tiers as $tier => $quantity) {
                if (!$quantity) {
                    continue;
                }
                $defense = $this->repo->one(PlanetDefense::class, ['planet' => $planet, 'slug' => $slug, 'tier' => $tier]);
                if (!$defense) {
                    $defense = new PlanetDefense();
                    $defense->planet = $planet;
                    $defense->slug = $slug;
                    $defense->tier = $tier;
                    $this->manager->save($defense);
                }
                $defense->quantity += $quantity;
            }
        }
        $remaining = [];
        if (!empty($state['debris'])) {
            $remaining = array_filter($this->resources->deposit($planet, $state['debris'])['overflow']);
        }
        if ($scar || $remaining) {
            $planet->voraclysDamage[$eventId] = [
                'stage' => $remaining ? 'reserve' : 'scar', 'scar' => $scar,
                'owner' => $state['owner'], 'acquisition' => $state['acquisition'],
                'rules' => $state['rules'], 'debris' => $remaining, 'bite' => $state['bite'],
            ];
        }
        $this->queues->reopenVoraclysQueuesLocked($planet, $closed, $at);
        $this->resources->refreshProduction($planet);
    }

    public function claimLocked(GameEvent $event, Planet $planet, \DateTimeImmutable $at): void
    {
        if (!$this->matches($event, $planet) || $planet->voraclysDamage[$event->id]['stage'] !== 'reserve') {
            throw new \DomainException('Aucun débris en attente.');
        }
        $this->finish($event->id, $planet, $at, $planet->voraclysDamage[$event->id]['scar']);
    }
}
