<?php

namespace App\Service\Wiki;

use App\Service\Catalog\GameCatalog;

/** Exemples publics du catalogue de référence, sans état d’univers ou de joueur. */
final class CatalogueReference
{
    public function __construct(private readonly GameCatalog $catalog)
    {
    }

    public function enrich(array $section): array
    {
        if ($section['id'] === 'calcul-production') {
            $section['calculations'][] = $this->buildings();
            return $section;
        }
        if (!in_array($section['id'], ['calcul-progression', 'calcul-voyage', 'calcul-combat'], true)) {
            return $section;
        }
        if ($section['id'] === 'calcul-combat') {
            $cap = (float) ($this->catalog->rules()['defense_rebuild_max_percent'] ?? 40);
            $repair = $this->catalog->get('technologies', 'automated_defense_repair');
            $sample = $this->catalog->technologyBonus($repair, ['basic' => 25, 'intermediate' => 25], $cap);
            $section['paragraphs'][] = 'La reconstruction des défenses utilise les niveaux acquis des Drones réparateurs. '
                . 'À 25/25/0, le taux de référence est de ' . $this->number($sample) . ' %, avec un plafond de '
                . $this->number($cap) . ' %. Le nombre reconstruit est arrondi à l’entier inférieur par modèle et rang.';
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
        $section['calculations'][] = $this->infrastructure();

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
        $navigationPrice = $this->catalog->researchMaterialPrerequisite($this->catalog->get('technologies', 'intergalactic_navigation'));
        if ($navigationPrice !== null) {
            $propulsion = $this->catalog->withTier($this->catalog->get('technologies', $navigationPrice['slug']), $navigationPrice['tier'] ?? 'basic');
            $bars[] = 'Navigation intergalactique au niveau 1 : recette propre, de même valeur en matériaux que « ' . $propulsion['label'] . ' » au niveau '
                . $navigationPrice['level'] . '. L’électricité suit la durée de la Navigation. Du niveau 2 au niveau 5, chaque niveau réduit de 25 % le temps entre portes pour les nouveaux départs.';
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

    private function infrastructure(): array
    {
        $growth = $this->catalog->rules()['building_level_growth'] ?? [];
        $summaries = [];
        foreach ([
            ['lab', 'Laboratoire', $this->catalog->operationTimeReductionCap('technologies'), [10, 10, 1]],
            ['shipyard', 'Chantier', $this->catalog->operationTimeReductionCap('ships'), [20, 20, 1]],
            ['fortress', 'Bunker', (float) ($this->catalog->get('buildings', 'fortress')['effect']['max_bonus'] ?? 25), [8, 8, 1]],
        ] as [$slug, $name, $cap, $levels]) {
            $definition = $this->catalog->get('buildings', $slug);
            $max = (int) $definition['max_level'];
            $bonus = GameCatalog::infrastructureBonus(array_combine(GameCatalog::TIERS, $levels), $cap, $max, $growth);
            $summaries[] = $name . ' ' . implode('/', $levels) . ' : ' . $this->number($bonus)
                . ' % ; plafond de ' . $this->number($cap) . ' % à ' . implode('/', array_fill(0, 3, $max)) . '.';
        }
        return [
            'title' => 'Comprendre les rendements des infrastructures',
            'explanation' => 'Le laboratoire accélère les recherches ; le chantier accélère les vaisseaux ; le bunker augmente la structure des défenses. Le bonus est calculé avec les rangs installés sur la colonie.',
            'formula' => 'Bonus = plafond × ln(1 + 2 × contribution relative) / ln(3)',
            'variables' => ['La contribution relative compare les niveaux composés et pondérés des trois rangs installés à ceux du plafond.'],
            'example' => implode(' ', $summaries),
        ];
    }

    private function buildings(): array
    {
        $rules = $this->catalog->rules();
        $terms = $productionFactors = $storageFactors = [];
        foreach (array_combine(GameCatalog::TIERS, ['B', 'I', 'S']) as $rank => $symbol) {
            $terms[] = $symbol . ' × ' . $this->number($rules['building_level_growth'][$rank] ?? 1, 5) . '^' . $symbol;
            $productionFactors[] = $this->number($this->catalog->productionTierFactor($rank));
            $storageFactors[] = $this->number(GameCatalog::tierFactor($rank), 4);
        }
        $storage = $this->catalog->get('buildings', 'storage_metal');
        $levels = array_map(fn (string $rank): int => (int) ($this->catalog->withTier($storage, $rank)['max_level'] ?? 1), GameCatalog::TIERS);
        $capacity = $rules['base_storage_capacity'];
        foreach (GameCatalog::TIERS as $index => $rank) {
            $capacity += GameCatalog::compoundedLevels($levels[$index], $rank, $rules['building_level_growth'] ?? [])
                * GameCatalog::tierFactor($rank) * $rules['storage_capacity_per_level'];
        }
        return [
            'title' => 'Barème de référence des bâtiments',
            'explanation' => 'Les coefficients sont lus dans le catalogue. Le chapitre donne des exemples ; les fiches utilisent aussi les conditions de la colonie.',
            'formula' => 'Contributions par niveau composé : ' . implode(' ; ', $terms),
            'variables' => [
                'Les quatre extracteurs et la centrale sont limités au niveau 50 en Basique et en Intermédiaire. Les niveaux déjà acquis et les ordres payés restent valables.',
                'Facteurs de production Basique / Intermédiaire / Supérieur : ' . implode(' / ', $productionFactors) . '.',
                'Facteurs de stockage : ' . implode(' / ', $storageFactors) . ' ; capacité initiale '
                    . $this->number($rules['base_storage_capacity']) . ', apport de référence ' . $this->number($rules['storage_capacity_per_level']) . '.',
            ],
            'example' => 'Un dépôt de métal ' . implode('/', $levels) . ' fournit environ ' . $this->number(round($capacity)) . ' places au total.',
        ];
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

    private function number(float $value, int $decimals = 2): string
    {
        return rtrim(rtrim(number_format($value, $decimals, ',', ' '), '0'), ',');
    }
}
