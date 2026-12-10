<?php
namespace App\Service\Universe;

use App\Entity\{CombatEvent, Planet, PlanetBuilding, PlanetDefense, PlanetNpcShip, PlanetOccupation};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ResourceService;
use App\Service\Player\LeaderboardService;
use Psr\Clock\ClockInterface;

final class NpcDevelopment
{
    public function __construct(private GameManager $manager, private GameRepository $repo, private GameCatalog $catalog,
        private ResourceService $resources, private LeaderboardService $leaderboard, private NpcOrderPlanner $planner, private PlanetNpcSeeder $seeder, private NpcDevelopmentScheduler $scheduler,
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
                $developmentAt = $now->getTimestamp() + $this->chooseOrder($planet, $buildings, $points['inventory']);
            }
            $planet->npcDevelopment['development_at'] = $developmentAt;
            $this->scheduler->schedule($planet, $now->setTimestamp(min($developmentAt, $raidAt ?? $developmentAt)));
        });
    }

    private function chooseOrder(Planet $planet, array $buildings, array $inventory): int
    {
        $order = $this->planner->choose($planet, $buildings, $planet->npcDevelopment['research'], $this->resources->snapshot($planet), inventory: $inventory);
        if ($order === null || !$order['funded']) return 300;
        $this->resources->consume($planet, $order['plan']['costs']);
        $planet->npcDevelopment['order'] = array_intersect_key($order, array_flip(['group', 'slug', 'level', 'tier']));
        $planet->npcDevelopment['next_group'] = $order['next_group'];
        return $order['plan']['duration'];
    }

    private function finish(Planet $planet, array $order): void
    {
        $slug = $order['slug'];
        $tier = $order['tier'] ?? 'basic';
        if ($order['group'] === 'technologies') {
            $ranks = $planet->npcDevelopment['research'][$slug] ?? [];
            if (is_int($ranks)) $ranks = ['basic' => $ranks];
            $ranks[$tier] = $order['level'];
            $planet->npcDevelopment['research'][$slug] = $ranks;
            return;
        }
        $class = match ($order['group']) {
            'buildings' => PlanetBuilding::class, 'ships' => PlanetNpcShip::class, 'defenses' => PlanetDefense::class,
        };
        $row = $this->repo->one($class, ['planet' => $planet, 'slug' => $slug, 'tier' => $tier]) ?? new $class();
        $row->planet = $planet;
        $row->slug = $slug;
        $row->tier = $tier;
        if ($row instanceof PlanetBuilding) {
            $row->level = $order['level'];
        } else {
            ++$row->quantity;
        }
        $this->manager->save($row);
    }
}
