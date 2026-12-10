<?php

namespace App\Service\Wiki;

use App\Service\Catalog\GameCatalog;

/** Exemples publics du catalogue de référence, sans état d’univers ou de joueur. */
final class ResearchReference
{
    public function __construct(private readonly GameCatalog $catalog)
    {
    }

    public function enrich(array $section): array
    {
        if (!in_array($section['id'], ['calcul-progression', 'calcul-voyage'], true)) {
            return $section;
        }
        $definition = $this->catalog->get('technologies', 'cryogenic_reserves');
        if ($this->catalog->researchBalanceProfile($definition) === null) {
            return $section;
        }
        if ($section['id'] === 'calcul-voyage') {
            $section['paragraphs'][] = $this->cryogenics($definition);
            return $section;
        }

        $rules = $this->catalog->rules();
        $weights = $rules['research_linear_bonus_weights'];
        $bars = [];
        foreach ([
            'engineering_foundations' => 'Soutien',
            'vector_propulsion' => 'Spécialisation',
            'weapons_engineering' => 'Majeures',
            'cryogenic_reserves' => 'Cryogénie',
        ] as $slug => $label) {
            $profile = $this->catalog->researchBalanceProfile($this->catalog->get('technologies', $slug));
            if ($profile !== null) {
                $bars[] = $label . ' : coût ' . $this->growth($profile['cost']) . ' ; durée ' . $this->growth($profile['duration']) . '.';
                if (isset($profile['superior_cost'])) {
                    $bars[] = $label . ', coût au rang Supérieur : ' . $this->growth($profile['superior_cost']) . '.';
                }
            }
        }
        $section['calculations'][] = [
            'title' => 'Barème de référence des recherches',
            'explanation' => 'Le coût d’entrée aux rangs Intermédiaire et Supérieur vaut ' . $this->number($rules['research_rank_entry_material_percent']) . ' % du prix du seul niveau requis du rang précédent de la même famille, hors électricité. Les niveaux précédents ne sont pas cumulés.',
            'formula' => sprintf('Bonus continu (cas courant) = plafond × (%s × B + %s × I + %s × S) / (%s × niveau maximum)',
                $weights['basic'], $weights['intermediate'], $weights['superior'], array_sum($weights)),
            'variables' => ['B, I et S sont les niveaux Basique, Intermédiaire et Supérieur. L’espionnage, la colonisation et la navigation intergalactique suivent leurs règles propres.', ...$bars],
            'example' => $this->cryogenics($definition),
        ];

        return $section;
    }

    private function cryogenics(array $definition): string
    {
        $max = (int) $definition['max_level'];
        $ranks = array_fill_keys(GameCatalog::TIERS, $max);
        $capacity = $this->catalog->technologyBonus($definition, $ranks, (float) $definition['effect']['max_bonus']);
        $saving = $this->catalog->travelFuelResearchReduction($definition, $ranks);
        $increments = $reductions = [];
        foreach (GameCatalog::TIERS as $rank) {
            $one = [$rank => 1];
            $increments[] = '+' . $this->number(100 * $this->catalog->technologyBonus($definition, $one, (float) $definition['effect']['max_bonus']));
            $reductions[] = $this->number(100 * $this->catalog->travelFuelResearchReduction($definition, $one));
        }
        return 'Réservoirs cryogéniques : par niveau Basique / Intermédiaire / Supérieur, ' . implode(' / ', $increments)
            . ' points de capacité et ' . implode(' / ', $reductions) . ' points d’économie. À ' . implode('/', $ranks)
            . ' : capacité ×' . $this->number(1 + $capacity) . ' et consommation en trajet −' . $this->number($saving * 100)
            . ' %. L’orbite et les vols déjà lancés ne changent pas.';
    }

    private function growth(array $segments): string
    {
        $start = 2;
        $steps = [];
        foreach ($segments as $segment) {
            $end = $segment['max_level'] ?? null;
            $steps[] = '+' . $this->number(100 * ($segment['multiplier'] - 1)) . ' % par niveau '
                . ($end === null ? 'dès le niveau ' . $start : 'du niveau ' . $start . ' au ' . $end);
            if ($end === null) {
                break;
            }
            $start = $end + 1;
        }
        return implode(', ', $steps);
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
    }
}
