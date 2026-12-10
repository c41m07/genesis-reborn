<?php

namespace App\Service\Universe;

use App\Entity\Planet;
use App\Service\Catalog\GameCatalog;
use App\Service\Queue\OperationCalculator;
use App\Service\Requirement\{CatalogAccess, RequirementChecker};

/** Une décision pour une colonie, à partir de ses seuls stocks et niveaux acquis. */
final class NpcOrderPlanner
{
    private const PROJECTS = [
        'ships' => ['fighter', 'heavy_fighter'],
        'buildings' => NpcInfrastructure::BUILDINGS,
        'technologies' => ['engineering_foundations', 'naval_engineering', 'nanomaterial_synthesis',
            'weapons_engineering', 'weapon_calibration', 'tactical_intelligence', 'structural_armor'],
        'defenses' => ['ground_turret_anti_light'],
    ];

    public function __construct(private GameCatalog $catalog, private OperationCalculator $calculator,
        private RequirementChecker $requirements, private CatalogAccess $access) {}

    /** Le roulement est persisté uniquement après paiement. Une commande porte sur un niveau ou une unité. */
    public function choose(Planet $planet, array $buildings, array $research, array $stocks, array $busy = [], array $replacements = [], array $inventory = []): ?array
    {
        $config = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe);
        $goals = [];
        foreach (GameCatalog::TIERS as $tier) {
            foreach (['ships' => 'fighter', 'defenses' => 'ground_turret_anti_light'] as $group => $slug) {
                $this->prerequisites($config['catalog'], $group, $slug, $tier, $goals);
            }
        }
        foreach ($replacements as [$group, $slug, $tier]) {
            $this->prerequisites($config['catalog'], $group, $slug, $tier, $goals);
        }
        $groups = array_keys(self::PROJECTS);
        $start = $planet->npcDevelopment['next_group'] ?? 0;
        for ($offset = 0; $offset < count($groups); ++$offset) {
            $index = ($start + $offset) % count($groups);
            $group = $groups[$index];
            if (in_array($group, $busy, true)) continue;
            $levels = match ($group) {
                'buildings' => $buildings, 'technologies' => $research, default => [],
            };
            $infrastructure = in_array($group, ['buildings', 'technologies'], true);
            $projects = [];
            $models = self::PROJECTS[$group];
            if ($infrastructure) $models = array_unique([...$models, ...array_keys($goals[$group] ?? [])]);
            foreach ($models as $slug) {
                $base = $config['catalog'][$group][$slug];
                if (!$this->catalog->isAvailable($base)) continue;
                foreach (array_reverse(GameCatalog::availableTiers($base)) as $tier) {
                    $definition = $this->catalog->withTier($base, $tier);
                    $ranks = $levels[$slug] ?? [];
                    if (is_int($ranks)) $ranks = ['basic' => $ranks];
                    $level = ($ranks[$tier] ?? 0) + 1;
                    if ($level > ($definition['effect']['tier_max_levels'][$tier] ?? $definition['max_level'] ?? PHP_INT_MAX)
                        || ($inventory[$group][$slug][$tier] ?? 0) >= 2147483647
                        || !$this->unlocked($planet, $group, $definition, $buildings, $research, $config['catalog'])) continue;

                    $plan = $this->calculator->calculate($definition, $group, $level, 1, $buildings, $config, $research);
                    if ($plan['duration'] > 2147483647) continue;
                    $funded = true;
                    foreach ($plan['costs'] as $resource => $cost) {
                        if ($cost <= ($stocks[$resource]['stock'] ?? 0)) continue;
                        if ($cost > ($stocks[$resource]['capacity'] ?? 0) || ($stocks[$resource]['rate'] ?? 0) <= 0) continue 2;
                        $funded = false;
                    }
                    $storage = $definition['storage_resource'] ?? null;
                    $full = $storage !== null && $stocks[$storage]['stock'] >= $stocks[$storage]['capacity'];
                    // Donner la priorité aux producteurs manquants et aux dépôts pleins, puis aux
                    // niveaux qui ouvrent effectivement les rangs de la garnison.
                    $priority = [
                        $full || ($level === 1 && isset($definition['production_resource'])) ? 0 : 1,
                        $level <= ($goals[$group][$slug][$tier] ?? 0) ? 0 : 1,
                        $level, -GameCatalog::tierFactor($tier),
                    ];
                    $projects[] = compact('group', 'slug', 'tier', 'level', 'plan', 'priority', 'funded');
                }
            }
            usort($projects, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);
            foreach ($projects as $project) {
                // Un projet civil atteignable peut attendre ses ressources. L’appelant
                // garde alors les stocks pour lui au lieu de financer encore des unités.
                if ($project['funded'] || $infrastructure) return $project + ['next_group' => ($index + 1) % count($groups)];
            }
        }
        return null;
    }

    public function unlocked(Planet $planet, string $group, array $definition, array $buildings, array $research, array $catalog): bool
    {
        $tier = $definition['_tier'];
        if (!$this->catalog->isAvailable($definition)) return false;
        if ($group === 'technologies' && !$this->access->hasLocalResearchLaboratory($buildings, $tier)) return false;
        if ($planet->owner !== null && $this->access->acquired($planet->owner, $planet, $group, $definition['slug'], $tier)) return true;
        return $this->requirements->check($this->requirements->forTier($definition, $tier), $buildings, $research, [], $catalog) === [];
    }

    /** Niveaux nécessaires aux deux modèles de garnison, y compris les dépendances indirectes. */
    private function prerequisites(array $catalog, string $group, string $slug, string $tier, array &$goals): void
    {
        $base = $catalog[$group][$slug];
        if (!in_array($tier, GameCatalog::availableTiers($base), true) || !$this->catalog->isAvailable($base)) return;
        $requirements = $this->requirements->forTier($base, $tier);
        if ($group === 'technologies') $requirements['buildings'][] = ['slug' => 'lab', 'tier' => $tier, 'level' => 1];
        foreach ($requirements as $family => $entries) {
            foreach ($entries as $entry) {
                $model = is_array($entry) ? $entry['slug'] : $entry;
                $rank = $entry['tier'] ?? 'basic';
                $level = $entry['level'] ?? 1;
                if (($goals[$family][$model][$rank] ?? 0) >= $level) continue;
                $goals[$family][$model][$rank] = $level;
                $this->prerequisites($catalog, $family, $model, $rank, $goals);
            }
        }
    }
}
