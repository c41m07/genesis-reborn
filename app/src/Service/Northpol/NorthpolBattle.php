<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Service\Combat\CombatSimulator;

/** Calcule une vague à partir d’un instantané serveur, sans effets PvP ou écriture de flotte. */
final readonly class NorthpolBattle
{
    private const RAIDERS = 'northpol_raiders';

    public function __construct(private CombatSimulator $simulator) {}

    /** @return array<string,int> Coût des pirates détruits, hors pertes des défenseurs. */
    public function destroyedPirateValue(array $raiders, array $losses): array
    {
        $value = [];
        foreach ($raiders as $unit) {
            $key = self::RAIDERS.':'.$unit['slug'].($unit['tier'] === 'basic' ? '' : ':'.$unit['tier']);
            $lost = $losses[$key] ?? 0;
            if ($lost === 0) {
                continue;
            }
            if (!isset($unit['replacement_cost']) || $lost < 0 || $lost > $unit['quantity']) {
                throw new \DomainException('Valeur ou pertes pirates incohérentes pour cette vague.');
            }
            foreach ($unit['replacement_cost'] as $resource => $price) {
                if ($price > 0) {
                    $total = ($value[$resource] ?? 0) + $lost * $price;
                    if (!is_int($total)) {
                        throw new \DomainException('Valeur des pertes pirates trop élevée.');
                    }
                    $value[$resource] = $total;
                }
            }
        }

        return $value;
    }

    /**
     * @param list<array{fleetId: int, membershipId: int, units: list<array<string,mixed>>}> $defenders Flottes admissibles au moment de la coupure.
     * @param list<array<string,mixed>> $raiders Profils PNJ figés pour l’édition.
     * @param array<string,array<string,int|float>> $modifiers Réglages figés avec les profils, indépendants du catalogue ultérieur.
     * @return array{victory: bool, damageByMembership: array<int,float>, battle: array<string,mixed>}
     */
    public function resolve(array $defenders, array $raiders, array $modifiers, int $rounds, int $seed, float $recharge): array
    {
        if ($raiders === []) {
            throw new \DomainException('Une vague de Northpol exige des unités PNJ.');
        }

        $membershipsByFleet = [];
        $participants = [[
            'id' => self::RAIDERS,
            'role' => 'attacker',
            'camp' => 'raiders',
            'arrival_round' => 1,
            'units' => $raiders,
        ]];
        foreach ($defenders as $fleet) {
            $fleetId = $fleet['fleetId'];
            $memberId = $fleet['membershipId'];
            if ($fleetId <= 0 || $memberId <= 0 || isset($membershipsByFleet[$fleetId]) || $fleet['units'] === []) {
                throw new \DomainException('Une flotte de Northpol est vide, invalide ou dupliquée.');
            }
            $membershipsByFleet[$fleetId] = $memberId;
            $participants[] = [
                'id' => (string) $fleetId,
                'role' => 'defender',
                'camp' => 'northpol',
                'arrival_round' => 1,
                'units' => $fleet['units'],
                'score_owner' => (string) $memberId,
            ];
        }

        // Les deux camps restent uniques : la retraite des attaquants au dernier
        // round est donc une défense réussie selon les règles natives du moteur.
        $battle = $this->simulator->simulate($participants, [], $modifiers, $rounds, $seed, shieldRechargePercent: $recharge);
        $damage = [];
        foreach ($battle['rounds'] as $round) {
            if (isset($round['damage_by_score_owner'])) {
                foreach ($round['damage_by_score_owner'] as $memberId => $amount) {
                    if ($amount > 0) {
                        $damage[(int) $memberId] = ($damage[(int) $memberId] ?? 0.0) + $amount;
                    }
                }
                continue;
            }

            // En format détaillé, seuls les tirs sortants vers les PNJ comptent.
            // Le préfixe d’une unité provient de l’identifiant de flotte figé.
            foreach ($round['shots'] as $shot) {
                $fleetId = (int) explode(':', $shot['attacker'], 2)[0];
                $memberId = $membershipsByFleet[$fleetId] ?? null;
                if ($memberId !== null && $shot['damage'] > 0) {
                    $damage[$memberId] = ($damage[$memberId] ?? 0.0) + $shot['damage'];
                }
            }
        }
        ksort($damage, SORT_NUMERIC);

        return ['victory' => $battle['outcome'] === 'defender_wins', 'damageByMembership' => $damage, 'battle' => $battle];
    }
}
