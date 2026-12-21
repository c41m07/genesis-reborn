<?php
namespace App\Service\Requirement;
use App\Service\Catalog\GameCatalog;
final class RequirementChecker
{
    public function __construct(private GameCatalog $catalog) {}

    public function check(array $requirements, array $buildings, array $technologies, array $visited = [], ?array $definitions = null): array
    {
        $failures = [];
        $conditions = $this->conditions($requirements, $definitions, $visited);
        foreach ($this->missing($conditions, $buildings, $technologies) as [$group, $slug, $tier, $level]) {
            $definition = $definitions[$group][$slug] ?? $this->catalog->get($group, $slug);
            $failures[] = $this->catalog->withTier($definition, $tier)['label'].' · niveau '.$level;
        }
        return array_values(array_unique($failures));
    }

    /**
     * Développe les références de vaisseaux pour une même grille, indépendamment des niveaux des colonies.
     * @return list<array{string, string, string, int}>
     */
    public function conditions(array $requirements, ?array $definitions = null, array $visited = []): array
    {
        $conditions = [];
        foreach (['buildings', 'technologies'] as $group) {
            foreach ($requirements[$group] ?? [] as $entry) {
                $conditions[] = [$group, $entry['slug'], $entry['tier'] ?? 'basic', (int) $entry['level']];
            }
        }
        foreach ($requirements['ships'] ?? [] as $entry) {
            $slug = is_array($entry) ? $entry['slug'] : $entry;
            $tier = is_array($entry) ? ($entry['tier'] ?? 'basic') : 'basic';
            $key = $slug.':'.$tier;
            if (in_array($key, $visited, true)) {
                throw new \LogicException('Cycle de prérequis : '.implode(' → ', [...$visited, $key]));
            }
            $definition = $definitions['ships'][$slug] ?? $this->catalog->get('ships', $slug);
            $nested = $this->forTier($definition, $tier);
            array_push($conditions, ...$this->conditions($nested, $definitions, [...$visited, $key]));
        }
        return $conditions;
    }

    public function meets(array $requirements, array $buildings, array $technologies, ?array $definitions = null): bool
    {
        return $this->satisfied($this->conditions($requirements, $definitions), $buildings, $technologies);
    }

    /** @param list<array{string, string, string, int}> $conditions */
    public function satisfied(array $conditions, array $buildings, array $technologies): bool
    {
        // La capture s’arrête au premier manque sans construire les libellés de la fiche.
        return !$this->missing($conditions, $buildings, $technologies)->valid();
    }

    private function missing(array $conditions, array $buildings, array $technologies): \Generator
    {
        foreach ($conditions as $condition) {
            [$group, $slug, $tier, $level] = $condition;
            $levels = $group === 'buildings' ? $buildings : $technologies;
            if ($this->level($levels, $slug, $tier) < $level) {
                yield $condition;
            }
        }
    }

    public function forLevel(array $definition,int $level): array
    {
        return $this->forTier($definition,(string)($definition['_tier']??'basic'),$level);
    }
    public function forTier(array $definition,string $tier,int $level=1):array
    {
        return self::unlockRequirements($definition, $tier);
    }

    public static function unlockRequirements(array $definition, string $tier): array
    {
        return self::merge($definition['unlock_requirements']??[],$definition['tier_unlock_requirements'][$tier]??[]);
    }
    private function level(array $levels,string $slug,string $tier):int
    {
        $value=$levels[$slug]??0;
        if(is_numeric($value))return $tier==='basic'?(int)$value:0;
        return (int)($value[$tier]??0);
    }
    private static function merge(array $left,array $right):array
    {
        $result=[];
        foreach(array_unique([...array_keys($left),...array_keys($right)]) as $group){
            $entries=[];
            foreach([...($left[$group]??[]),...($right[$group]??[])] as $item){
                $key=is_array($item)?$item['slug'].':'.($item['tier']??'basic'):$item.':basic';
                if(!isset($entries[$key])||(int)($item['level']??0)>(int)($entries[$key]['level']??0))$entries[$key]=$item;
            }
            $result[$group]=array_values($entries);
        }
        return $result;
    }
}
