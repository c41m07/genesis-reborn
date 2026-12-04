<?php

declare(strict_types=1);

namespace App\Service\Advent;

use App\Entity\{AdminAuditLog, AdventEdition, Player};
use App\Manager\GameManager;
use App\Service\Catalog\GameCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class AdventFutureOffers
{
    public const BRACKETS = ['beginner' => 'Débutant', 'intermediate' => 'Intermédiaire', 'veteran' => 'Vétéran'];

    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private ClockInterface $clock,
        private GameCatalog $catalog,
    ) {}

    /** @return array<int, string> */
    public function editableDoors(AdventEdition $edition): array
    {
        $now = $this->clock->now();
        if ($edition->plan !== 'consolidated' || $edition->closesAt <= $now) {
            return [];
        }

        $doors = [];
        foreach ($edition->doors as $number => $door) {
            if ($now < new \DateTimeImmutable($door['opens_at'])) {
                $doors[$number] = $door['opens_at'];
            }
        }

        return $doors;
    }

    /**
     * Le formulaire est construit d’après les offres existantes : impossible de
     * créer un choix, de changer son type, sa composition de coques, ou sa tranche.
     *
     * @return array<string, array{label: string, value: int, max: int, group: string}>
     */
    public function fields(AdventEdition $edition, int $day): array
    {
        $door = $edition->doors[$day];
        $fields = [];
        if (($door['options']['beginner'][0]['kind'] ?? '') === 'resources') {
            return ['metal' => [
                'label' => 'Métal de base ; le nano est calculé automatiquement',
                'value' => $door['options']['beginner'][0]['resources']['metal'],
                'max' => AdventSeasonPlan::baseResourceMetal($day),
                'group' => 'Toutes les tranches',
            ]];
        }
        foreach ($door['options'] as $bracket => $choices) {
            foreach ($choices as $choice => $offer) {
                $prefix = $bracket.'_'.$choice;
                $group = self::BRACKETS[$bracket].' · choix '.($choice + 1);
                if ($offer['kind'] === 'ship_pack') {
                    foreach ($offer['units'] as $index => $unit) {
                        $definition = $this->catalog->withTier($this->catalog->get('ships', $unit['slug']), $unit['tier']);
                        $fields[$prefix.'_unit_'.$index] = [
                            'label' => 'Quantité · '.($definition['name'] ?? $unit['slug']).' · '.match ($unit['tier']) {
                                'basic' => 'Basique', 'intermediate' => 'Intermédiaire', 'superior' => 'Supérieur',
                            },
                            'value' => $unit['quantity'],
                            'max' => max($unit['quantity'], $this->packQuantityLimit($definition, $offer['budget_metal'])),
                            'group' => $group,
                        ];
                    }
                } elseif ($offer['kind'] === 'ship_voucher' || $offer['kind'] === 'research_discount') {
                    $fields[$prefix.'_budget'] = [
                        'label' => 'Plafond du bon ou de la remise (équivalents métal)',
                        'value' => $offer['budget_metal'],
                        'max' => AdventSeasonPlan::milestoneBudget($day, AdventSeasonPlan::MULTIPLIERS[$bracket]),
                        'group' => $group,
                    ];
                }
            }
        }

        return $fields;
    }

    private function packQuantityLimit(array $definition, int $budgetMetal): int
    {
        $one = AdventSeasonPlan::twiceMetal($this->catalog->costs($definition, quantity: 1, operationGroup: 'ships'));

        return $one > 0 ? min(1000000, max(1, intdiv(2 * $budgetMetal, $one))) : 1;
    }

    public function prepare(AdventEdition $edition, int $day, array $submitted, string $reason): array
    {
        if (!isset($this->editableDoors($edition)[$day])) {
            throw new \DomainException('Cette porte n’est plus modifiable.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200 || preg_match('/[[:cntrl:]]/u', $reason)) {
            throw new \DomainException('Indiquez un motif de 5 à 200 caractères, sur une ligne.');
        }
        $fields = $this->fields($edition, $day);
        if ($fields === [] || array_diff_key($submitted, $fields) !== [] || array_diff_key($fields, $submitted) !== []) {
            throw new \DomainException('Les champs du barème ne correspondent plus aux choix de la porte.');
        }
        $values = [];
        foreach ($fields as $key => $field) {
            $value = $submitted[$key];
            if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[1-9][0-9]{0,8}\z/', (string) $value)
                || (int) $value > $field['max']) {
                throw new \DomainException('Quantité ou plafond invalide pour « '.$field['group'].' : '.$field['label'].' ».');
            }
            $values[$key] = (int) $value;
        }

        $before = $edition->doors[$day];
        $after = $before;
        foreach ($after['options'] as $bracket => &$choices) {
            foreach ($choices as $choice => &$offer) {
                $prefix = $bracket.'_'.$choice;
                if ($offer['kind'] === 'resources') {
                    $metal = $values['metal'] * AdventSeasonPlan::MULTIPLIERS[$bracket];
                    $offer['resources'] = ['metal' => $metal, 'nano' => intdiv($metal, 2)];
                } elseif ($offer['kind'] === 'ship_pack') {
                    $original = $offer;
                    $rawValue = 0;
                    foreach ($offer['units'] as $index => &$unit) {
                        $unit['quantity'] = $values[$prefix.'_unit_'.$index];
                        $definition = $this->catalog->withTier($this->catalog->get('ships', $unit['slug']), $unit['tier']);
                        $rawValue += AdventSeasonPlan::twiceMetal($this->catalog->costs($definition, quantity: $unit['quantity'], operationGroup: 'ships'));
                    }
                    unset($unit);
                    if ($offer['units'] === $original['units']) {
                        continue;
                    }
                    if ($rawValue > 2 * $offer['budget_metal']) {
                        throw new \DomainException('Le lot « '.self::BRACKETS[$bracket].' · choix '.($choice + 1).' » dépasse son budget approuvé.');
                    }
                    $offer['value_twice_metal'] = $rawValue;
                } elseif ($offer['kind'] === 'ship_voucher' || $offer['kind'] === 'research_discount') {
                    $offer['budget_metal'] = $values[$prefix.'_budget'];
                } else {
                    throw new \DomainException('Ce type de lot n’est pas modifiable.');
                }
            }
            unset($offer);
        }
        unset($choices);

        if ($after['options'] === $before['options']) {
            throw new \DomainException('Aucune modification de cadeau à confirmer.');
        }

        return compact('day', 'values', 'reason', 'before', 'after') + ['edition' => $edition->id];
    }

    public function edit(Player $actor, AdventEdition $edition, array $preview): void
    {
        $this->manager->transaction(function () use ($actor, $edition, $preview): void {
            $this->manager->lockCurrent($actor);
            if (!in_array('ROLE_ADMIN', $actor->getRoles(), true) || $actor->lockedAt !== null || $preview['edition'] !== $edition->id) {
                throw new \DomainException('La modification des cadeaux est indisponible.');
            }
            // Une attribution prend la même édition en lecture courante avant
            // le droit de la porte. L’horloge est relue une fois l’édition verrouillée.
            $this->manager->lockCurrent($edition);
            $day = $preview['day'];
            if (($edition->doors[$day] ?? null) !== $preview['before']) {
                throw new \DomainException('Le barème a changé depuis votre aperçu.');
            }
            $current = $this->prepare($edition, $day, $preview['values'], $preview['reason']);
            if ($current !== $preview) {
                throw new \DomainException('Le catalogue a changé depuis votre aperçu.');
            }
            if ($this->em->getConnection()->fetchOne(
                'SELECT id FROM advent_claim WHERE advent_edition_id = ? AND door = ? LIMIT 1 FOR UPDATE', [$edition->id, $day],
            ) !== false) {
                throw new \DomainException('Un cadeau a déjà été acquis pour cette porte ; elle ne peut pas être modifiée.');
            }
            if (!isset($this->editableDoors($edition)[$day])) {
                throw new \DomainException('Cette porte n’est plus modifiable.');
            }

            $after = $current['after'];
            $after['revision'] = ((int) ($current['before']['revision'] ?? 0)) + 1;
            $edition->doors[$day] = $after;

            $audit = new AdminAuditLog();
            $audit->actor = $actor;
            $audit->action = 'advent_future_offer_edited';
            $audit->targetType = 'advent_edition';
            $audit->targetId = $edition->id;
            $audit->details = ['day' => $day, 'reason' => $current['reason'], 'before' => $current['before'], 'after' => $after];
            $audit->createdAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $this->manager->save($audit);
        });
    }
}
