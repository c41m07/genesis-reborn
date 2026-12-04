<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\{AdminAuditLog, GameEvent, Player, SolarSystem};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Universe\CoordinateResolver;
use App\Service\Voraclys\{VoraclysHealth, VoraclysRules};
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Modifie une apparition sans réécrire les engagements ni le siège qui les porte. */
final readonly class VoraclysMechanicsEditor
{
    private const EDITABLE_PHASES = ['resting', 'assault', 'pursuit', 'siege', 'moult'];

    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private GameRepository $game,
        private CoordinateResolver $coordinates,
        private ClockInterface $clock,
    ) {}

    public function canEdit(GameEvent $event): bool
    {
        $state = $event->parameters['voraclys'] ?? null;

        return $event->type === 'special' && $event->universe !== null && $event->visibleToPlayers
            && isset($event->parameters['guided_key']) && empty($event->parameters['archived_at'])
            && in_array($event->status, ['planned', 'active'], true) && $event->endsAt > $this->clock->now()
            && is_array($state) && empty($state['next_patrol'])
            && in_array($state['phase'] ?? '', self::EDITABLE_PHASES, true)
            && (!empty($state['rules']) || $event->startsAt > $this->clock->now());
    }

    /** @return array{rules:array, pending:bool, hunt:bool, current:bool, calendar:bool, coordinates:string, revision:string} */
    public function view(GameEvent $event): array
    {
        $state = $event->parameters['voraclys'];
        $system = $this->game->find(SolarSystem::class, (int) $state['system']);
        $pending = $state['pending_mechanics'] ?? null;
        $rules = $pending['rules'] ?? $state['rules'] ?? [];
        $rules['recovery_percent_per_hour'] ??= VoraclysHealth::RECOVERY_PER_HOUR;
        $canApply = $this->canApplyCurrent($event);

        return [
            'rules' => $rules,
            'pending' => $pending !== null,
            'hunt' => !empty($state['rules']),
            'current' => $canApply,
            'calendar' => $canApply && $event->startsAt > $this->clock->now() && empty($state['previous_siege']),
            'coordinates' => $system instanceof SolarSystem ? $system->galaxy->coordinateCode().':'.$system->number() : '',
            'revision' => $this->revision($event),
        ];
    }

    public function preview(Player $actor, GameEvent $event, array $input): array
    {
        $this->assertAdmin($actor);

        return $this->plan($event, $input);
    }

    public function confirm(Player $actor, GameEvent $event, array $input, array $review): void
    {
        $this->assertAdmin($actor);
        $this->manager->transaction(function () use ($actor, $event, $input, $review): void {
            $this->manager->lockCurrent($actor);
            $this->assertAdmin($actor);
            if ($event->universe === null) {
                throw new \DomainException('Cette apparition n’a pas d’univers.');
            }

            // Même ordre que la réservation d’une flotte et le réveil de la chasse.
            $this->manager->lockCurrent($event->universe);
            $this->manager->lockCurrent($event);
            $plan = $this->plan($event, $input, locked: true);
            if ($plan !== $review) {
                throw new \DomainException('L’apparition a changé. Vérifiez un nouvel aperçu.');
            }

            $state = $event->parameters['voraclys'];
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if ($plan['mode'] === 'cancel_next') {
                unset($state['pending_mechanics']);
            } elseif ($plan['mode'] === 'next') {
                $state['pending_mechanics'] = $plan['mechanics'];
            } else {
                if ($plan['calendar'] !== null) {
                    $start = $this->date($plan['calendar']['starts_at']);
                    $end = $this->date($plan['calendar']['ends_at']);
                    if ($start <= $now || $event->startsAt <= $now) {
                        throw new \DomainException('Ce créneau est échu.');
                    }
                    $event->startsAt = $start;
                    $event->endsAt = $end;
                    $state['system'] = $plan['calendar']['system'];
                    $state['galaxy'] = $plan['calendar']['galaxy'];
                }
                if ($plan['mechanics'] !== null) {
                    $change = $plan['mechanics'];
                    $state['health'] = VoraclysHealth::carry($state, $change['rules'], $change['basis'], $change['health'], $now);
                    $state['rules'] = $change['rules'];
                }
                $state['resting_since'] = max($now->getTimestamp(), $event->startsAt->getTimestamp());
                $state['current_rules_revision'] = bin2hex(random_bytes(16));
                unset($state['pending_mechanics']);
            }

            $state['mechanics_revision'] = bin2hex(random_bytes(16));
            $event->parameters = array_replace($event->parameters, ['voraclys' => $state]);
            $audit = new AdminAuditLog();
            $audit->actor = $actor;
            $audit->targetType = 'game_event';
            $audit->targetId = $event->id;
            $audit->action = 'voraclys_mechanics_edited';
            $audit->createdAt = $now;
            $audit->details = ['mode' => $plan['mode'], 'rules' => $plan['mechanics']['rules'] ?? null,
                'basis' => $plan['mechanics']['basis'] ?? null, 'health_percent' => $plan['mechanics']['health'] ?? null,
                'calendar' => $plan['calendar'], 'reason' => $plan['reason'], 'universe' => $event->universe->id];
            $this->manager->save($audit);
        });
    }

    private function plan(GameEvent $event, array $input, bool $locked = false): array
    {
        if (!$this->canEdit($event) || ($input['revision'] ?? null) !== $this->revision($event)) {
            throw new \DomainException('L’apparition a changé ou n’accepte plus de modification. Rouvrez sa fiche.');
        }
        $world = $event->universe;
        $now = $this->clock->now();
        if (!$world->isAccessible(max($event->startsAt, $now))) {
            throw new \DomainException('Cet univers ne permet plus de modifier l’apparition.');
        }

        $state = $event->parameters['voraclys'];
        $mode = $input['mode'] ?? '';
        if (!in_array($mode, ['current', 'next', 'cancel_next'], true)) {
            throw new \DomainException('Choisissez explicitement quand appliquer la modification.');
        }
        if ($mode === 'current' && !$this->canApplyCurrent($event)) {
            throw new \DomainException('Un engagement, un effet ou une flotte existe déjà. Seule la prochaine patrouille peut être modifiée.');
        }
        if ($mode === 'cancel_next' && !isset($state['pending_mechanics'])) {
            throw new \DomainException('Aucune modification de la prochaine patrouille n’est programmée.');
        }

        $reason = trim($input['reason'] ?? '');
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new \DomainException('Indiquez un motif de 1 à 1 000 caractères.');
        }

        $mechanics = null;
        if ($mode !== 'cancel_next' && !empty($state['rules'])) {
            $mechanics = $this->mechanics($state['rules'], $input);
        } elseif ($mode === 'next') {
            throw new \DomainException('Une observation simple n’ouvre pas de nouvelle chasse.');
        }

        $calendar = null;
        if ($mode === 'current' && !empty($input['change_calendar'])) {
            if ($event->startsAt <= $this->clock->now() || !empty($state['previous_siege'])) {
                throw new \DomainException('Les dates et le système restent fixes dès le premier départ de la patrouille.');
            }
            $start = $this->date($input['starts_at'] ?? '');
            $end = $this->date($input['ends_at'] ?? '');
            if ($start <= $this->clock->now() || $end <= $start || !$world->isAccessible($start) || ($world->endsAt && $end > $world->endsAt)) {
                throw new \DomainException('Choisissez une période à venir et entièrement dans le calendrier de l’univers.');
            }
            if ($this->game->voraclysOverlaps($world, $start, $end, $event->id, $locked)) {
                throw new \DomainException('Ce créneau chevauche une apparition dans cet univers.');
            }
            $system = $this->coordinates->system($world, $input['coordinates'] ?? '');
            $calendar = [
                'starts_at' => $start->format('Y-m-d\TH:i:s'), 'ends_at' => $end->format('Y-m-d\TH:i:s'),
                'system' => $system->id, 'galaxy' => $system->galaxy->id, 'coordinates' => $system->galaxy->coordinateCode().':'.$system->number(),
            ];
        } elseif (!empty($input['change_calendar'])) {
            throw new \DomainException('Le calendrier ne peut changer que pour l’apparition initiale encore à venir.');
        }
        if ($mode === 'current' && $mechanics === null && $calendar === null) {
            throw new \DomainException('Choisissez un nouveau créneau ou un système pour cette observation.');
        }

        return compact('mode', 'mechanics', 'calendar', 'reason');
    }

    private function mechanics(array $previous, array $input): array
    {
        $submitted = $input['rules'] ?? [];
        $rules = VoraclysRules::fromInput($submitted);
        $recovery = filter_var($submitted['recovery_percent_per_hour'] ?? null, FILTER_VALIDATE_INT);
        if ($recovery === false || $recovery < 0 || $recovery > 100) {
            throw new \DomainException('Récupération : indiquez entre 0 et 100 % de vie par heure.');
        }
        // Les attaques/interceptions héritées ne changent pas en éditant un barème.
        foreach (['interception', 'fleet_attacks'] as $key) {
            if (array_key_exists($key, $previous)) {
                $rules[$key] = $previous[$key];
            }
        }
        if ($rules['third'] === 'cocoon') {
            if (($previous['third'] ?? null) !== 'cocoon') {
                $rules['cocoon_drains_stocks'] = true;
            } elseif (array_key_exists('cocoon_drains_stocks', $previous)) {
                $rules['cocoon_drains_stocks'] = $previous['cocoon_drains_stocks'];
            }
        }
        $rules['recovery_percent_per_hour'] = $recovery;

        $basis = $input['basis'] ?? '';
        if (!in_array($basis, ['absolute', 'percent', 'set_percent'], true)) {
            throw new \DomainException('Choisissez explicitement ce que devient la vie actuelle.');
        }
        $health = null;
        if ($basis === 'set_percent') {
            $number = filter_var($input['health'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($number === false || !is_finite($number) || $number <= 0 || $number > 100) {
                throw new \DomainException('La vie forcée doit être supérieure à 0 et au plus égale à 100 %.');
            }
            $health = $number;
        }

        return compact('rules', 'basis', 'health');
    }

    private function canApplyCurrent(GameEvent $event): bool
    {
        $state = $event->parameters['voraclys'];
        if (($state['phase'] ?? null) !== 'resting' || !empty($state['fleets']) || !empty($state['members'])
            || isset($state['target']) || isset($state['due']) || ($state['round'] ?? 0) > 0 || ($state['bite'] ?? 0) > 0
            || ($state['health'] ?? 0) <= 0) {
            return false;
        }

        // Inclure les flottes encore en route, sans attendre leur inscription au premier round.
        return !$this->em->getConnection()->fetchOne(
            "SELECT f.id FROM fleet f JOIN player_universe m ON m.id = f.player_universe_id
             WHERE m.universe_id = ? AND f.status IN ('traveling', 'voraclys_engaged')
             AND f.mission IN ('voraclys_assault', 'voraclys_defend', 'voraclys_intercept')
             AND JSON_EXTRACT(f.navigation, '$.voraclys_event') = ? LIMIT 1",
            [$event->universe->id, $event->id],
            [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER],
        );
    }

    private function revision(GameEvent $event): string
    {
        $state = $event->parameters['voraclys'];

        return hash('sha256', json_encode([
            $event->id, $event->universe?->id, $event->status, $event->startsAt->getTimestamp(), $event->endsAt->getTimestamp(),
            $state['system'], $state['phase'], $state['rules'], $state['pending_mechanics'] ?? null, $state['mechanics_revision'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    private function assertAdmin(Player $actor): void
    {
        if ($actor->id === null || $actor->lockedAt !== null || !in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
            throw new \DomainException('Les réglages de Voraclys sont réservés à l’administration.');
        }
    }

    private function date(string $raw): \DateTimeImmutable
    {
        $format = strlen($raw) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
        $date = \DateTimeImmutable::createFromFormat('!'.$format, $raw, new \DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $raw) {
            throw new \DomainException('Choisissez une date et une heure valides.');
        }

        return $date;
    }
}
