<?php
namespace App\Service\Universe;

use App\Entity\{CombatEvent, Planet, PlanetBuilding, PlanetDefense, PlanetNpcShip, PlanetOccupation};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ResourceService;
use App\Service\Player\LeaderboardService;
use App\Service\Queue\OperationCalculator;
use App\Service\Requirement\RequirementChecker;
use Psr\Clock\ClockInterface;

final class NpcDevelopment
{
    /** Le roulement donne la main à chaque activité, y compris au chantier naval d’un monde sans flotte. */
    private const PROJECTS = [
        'ships' => ['fighter', 'heavy_fighter'],
        'buildings' => NpcInfrastructure::BUILDINGS,
        'technologies' => ['engineering_foundations', 'tactical_intelligence', 'weapon_calibration', 'intelligence_countermeasures', 'structural_armor', 'naval_engineering'],
        'defenses' => ['ground_turret_anti_light'],
    ];

    public function __construct(private GameManager $manager, private GameRepository $repo, private GameCatalog $catalog,
        private ResourceService $resources, private LeaderboardService $leaderboard, private OperationCalculator $calculator,
        private RequirementChecker $requirements, private PlanetNpcSeeder $seeder, private NpcDevelopmentScheduler $scheduler,
        private NpcRaids $raids, private ClockInterface $clock) {}

    public function advance(int $id, string $token): void
    {
        // Lire le contexte avant la transaction : après attente du verrou univers, les quotas
        // doivent voir les départs validés par les autres workers sous MariaDB REPEATABLE READ.
        $planet = $this->repo->find(Planet::class, $id);
        if ($planet === null) return;
        $universe = $planet->solarSystem->galaxy->universe;
        $this->manager->transaction(function () use ($planet, $universe, $token) {
            $this->manager->lockCurrent($universe);
            $this->manager->lockCurrent($planet);
            if (!$planet->npcPlanet || $planet->owner !== null || $planet->npcNextActionAt === null
                || !hash_equals($planet->npcDevelopment['token'] ?? '', $token)) return;
            $now = $this->clock->now();
            if (!$universe->isAccessible($now)) {
                $planet->npcNextActionAt = null;
                return;
            }
            if ($planet->npcNextActionAt > $now) {
                $this->scheduler->schedule($planet, $planet->npcNextActionAt);
                return;
            }
            if ($this->repo->one(CombatEvent::class, ['planet' => $planet, 'status' => 'pending'])
                || $this->repo->one(PlanetOccupation::class, ['planet' => $planet, 'status' => 'active'])) {
                $this->scheduler->schedule($planet, $now->modify('+5 minutes'));
                return;
            }
            $this->seeder->seed($planet);
            $this->manager->flush();
            $planet->npcDevelopment['research'] ??= $this->catalog->npcPreset($planet->conquestLevel)['research'];
            $planet->npcDevelopment['starting_level'] ??= $planet->conquestLevel;
            $this->resources->materialize($planet, $now, true);
            // Une échéance de raid peut réveiller le PNJ au milieu d’un chantier payé.
            // Les anciens états ont une seule échéance, celle du développement.
            $developmentAt = $planet->npcDevelopment['development_at'] ?? $planet->npcNextActionAt->getTimestamp();
            $develop = $developmentAt <= $now->getTimestamp();
            if ($develop && isset($planet->npcDevelopment['order'])) {
                $this->finish($planet, $planet->npcDevelopment['order']);
                unset($planet->npcDevelopment['order']);
                $this->manager->flush();
            }
            $buildings = $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $planet]);
            $points = $this->leaderboard->nativeNpcPoints($planet, $buildings, $planet->npcDevelopment['research']);
            $planet->conquestLevel = max($planet->npcDevelopment['starting_level'], intdiv($points['total'], Planet::NPC_POINTS_PER_LEVEL));
            $raidAt = null;
            if ($planet->conquestLevel >= NpcRaids::MINIMUM_LEVEL) {
                $raidAt = $this->raids->depart($planet, $points, $now);
            }
            if ($develop) {
                $developmentAt = $now->getTimestamp() + $this->chooseOrder($planet, $buildings);
            }
            $planet->npcDevelopment['development_at'] = $developmentAt;
            $this->scheduler->schedule($planet, $now->setTimestamp(min($developmentAt, $raidAt ?? $developmentAt)));
        });
    }

    private function chooseOrder(Planet $planet, array $buildings): int
    {
        $config = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe);
        $research = $planet->npcDevelopment['research'];
        $stocks = $this->resources->materialize($planet);
        $groups = array_keys(self::PROJECTS);
        $start = $planet->npcDevelopment['next_group'] ?? 0;
        for ($offset = 0; $offset < count($groups); ++$offset) {
            $index = ($start + $offset) % count($groups);
            $group = $groups[$index];
            $candidates = self::PROJECTS[$group];
            $levels = match ($group) {
                'buildings' => $buildings, 'technologies' => $research, default => [],
            };
            $levelOf = static fn (string $slug): int => (int) ($levels[$slug]['basic'] ?? $levels[$slug] ?? 0);
            usort($candidates, static fn (string $a, string $b): int => $levelOf($a) <=> $levelOf($b));
            foreach ($candidates as $slug) {
                $definition = $this->catalog->withTier($config['catalog'][$group][$slug], 'basic');
                $level = $levelOf($slug) + 1;
                if (!$this->catalog->isAvailable($definition) || $level > ($definition['max_level'] ?? PHP_INT_MAX)
                    || ($group === 'technologies' && empty($buildings['lab']['basic']))
                    || $this->requirements->check($this->requirements->forLevel($definition, $level), $buildings, $research, [], $config['catalog']) !== []) continue;
                $plan = $this->calculator->calculate($definition, $group, $level, 1, $buildings, $config, $research);
                foreach ($plan['costs'] as $resource => $amount) {
                    if ($amount > ($stocks[$resource]->currentStock ?? 0)) continue 2;
                }
                $this->resources->consume($planet, $plan['costs']);
                $planet->npcDevelopment['order'] = ['group' => $group, 'slug' => $slug, 'level' => $level];
                $planet->npcDevelopment['next_group'] = ($index + 1) % count($groups);
                return max(1, (int) ceil($plan['duration'] / Planet::NPC_SPEED));
            }
        }
        // Un stock insuffisant est revérifié après production, sans lancer de commande gratuite.
        return 300;
    }

    private function finish(Planet $planet, array $order): void
    {
        $slug = $order['slug'];
        if ($order['group'] === 'technologies') {
            $planet->npcDevelopment['research'][$slug] = $order['level'];
            return;
        }
        $class = match ($order['group']) {
            'buildings' => PlanetBuilding::class, 'ships' => PlanetNpcShip::class, 'defenses' => PlanetDefense::class,
        };
        $row = $this->repo->one($class, ['planet' => $planet, 'slug' => $slug, 'tier' => 'basic']) ?? new $class();
        $row->planet = $planet;
        $row->slug = $slug;
        if ($row instanceof PlanetBuilding) {
            $row->level = $order['level'];
        } else {
            ++$row->quantity;
        }
        $this->manager->save($row);
    }
}
