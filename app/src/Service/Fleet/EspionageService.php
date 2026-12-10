<?php
namespace App\Service\Fleet;

use App\Entity\{EspionageReport, Fleet, FleetShip, Planet, PlanetBuilding, PlanetDefense, PlayerDiscovery, PlayerTechnology, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ResourceService;
use App\Service\Notification\NotificationService;
use App\Service\Report\ReportNoticeWriter;
use App\Service\Universe\PlanetNpcSeeder;
use Psr\Clock\ClockInterface;
use App\Service\Player\VacationCalendar;

final class EspionageService
{
    public function __construct(private GameRepository $repo, private GameManager $manager, private GameCatalog $catalog, private ResourceService $resources, private PlanetNpcSeeder $npcSeeder, private NotificationService $notifications, private ReportNoticeWriter $reportNotices, private ClockInterface $clock, private EspionageMissionRandom $missionRandom, private VacationCalendar $vacations,
        private \App\Repository\FleetWatchRepository $watch, private \App\Service\Player\RelationResolver $relations,
        private \App\Service\Report\DiplomaticReportWriter $observerReports) {}

    /** Résout une mission d'espionnage dans la transaction d'arrivée de flotte. */
    public function resolve(Fleet $fleet, int $probeCount): EspionageReport
    {
        $target = $fleet->destination ?? throw new \LogicException('Destination d’espionnage absente.');
        $this->vacations->assertCanSendFleet($fleet->playerUniverse);
        if ($target->owner!==null && $this->vacations->isActive($target->owner)) throw new \DomainException('Cet empire est protégé par le mode vacances.');
        if ($probeCount < 1) throw new \LogicException('Une mission d’espionnage doit transporter une sonde.');
        $this->npcSeeder->seed($target);
        $this->manager->flush();
        $senderTech = $this->techLevel($fleet->playerUniverse, 'tactical_intelligence');
        $senderStealth = $this->techLevel($fleet->playerUniverse, 'signature_masking');
        $targetTech = $target->owner ? $this->techLevel($target->owner, 'tactical_intelligence') : $this->npcResearch($target, 'tactical_intelligence');
        $targetCounter = $target->owner ? $this->techLevel($target->owner, 'intelligence_countermeasures') : $this->npcResearch($target, 'intelligence_countermeasures');
        $settings = $this->catalog->all('espionage');
        $probesByTier = [];
        foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleet, 'slug' => 'probe']) as $probe) {
            $probesByTier[$probe->tier] = ($probesByTier[$probe->tier] ?? 0) + $probe->quantity;
        }
        $detectionChance = EspionageDetection::chance(
            $probesByTier, $targetCounter, $senderStealth, $this->repo->espionageLocalProbeCount($target), $settings,
        );
        // Le jeton et l’état du vol ont déjà été vérifiés sous verrou par l’arrivée.
        $random = $this->missionRandom->forMission($fleet->id);
        $detected = $random->getInt(1, 100) <= $detectionChance;
        $report = new EspionageReport();
        $report->sender = $fleet->playerUniverse;
        $report->target = $target;
        $report->targetOwnerName = $target->owner?->getDisplayName() ?? ($target->npcPlanet ? 'PNJ' : 'Planète libre');
        $report->createdAt = $this->clock->now();
        $report->probesSent = $probeCount;
        $report->detectionChance = $detectionChance;
        $report->senderEspionageLevel = $senderTech;
        $report->targetEspionageLevel = $targetTech;
        $report->targetCounterEspionageLevel = $targetCounter;
        $report->result = $detected ? 'detected' : 'success';
        $detail = $detected ? 'masked' : EspionageIntelligence::detail($probesByTier, $senderTech - $targetTech, $settings, $random);
        $report->snapshot = $this->snapshot($target, $detail);
        $report->intelCategories = count(array_intersect(['resources', 'fleets', 'defenses', 'buildings', 'research'], array_keys($report->snapshot)));
        if ($detected) {
            $report->detectedBy = $target->owner?->isPlayerControlled() ? $target->owner : null;
            $report->identifiedSenderName = $this->notifyTarget($fleet, $target);
            $this->notifyObservers($fleet, $target);
            $this->notifications->enqueue($fleet->playerUniverse, 'Vos sondes ont été détectées sur ' . $target->name . '. Les stocks et la présence de forces ont été relevés.',journalKind:'spy', reportCategory: 'spy');
        } else {
            $this->notifications->enqueue($fleet->playerUniverse, 'Rapport d’espionnage disponible : ' . $target->name . '.',journalKind:'spy', reportCategory: 'spy');
        }
        $this->manager->save($report);
        $this->reportNotices->espionageCreated($report);
        $this->manager->flush();
        return $report;
    }

    private function techLevel(PlayerUniverse $membership, string $slug): int
    {
        $rows=$this->repo->all(PlayerTechnology::class,['playerUniverse'=>$membership,'slug'=>$slug]);$value=0.0;foreach($rows as $row)$value+=$row->level*GameCatalog::tierFactor($row->tier);return max(0,(int)round($value));
    }

    private function npcResearch(Planet $planet, string $slug): int
    {
        if (!$planet->npcPlanet) return 0;
        $levels = $planet->nativeResearch($this->catalog->npcPreset($planet->conquestLevel))[$slug] ?? 0;
        if (is_int($levels)) return $levels;
        $value = 0.0;
        foreach ($levels as $tier => $level) $value += $level * GameCatalog::tierFactor($tier);
        return (int) round($value);
    }

    private function snapshot(Planet $planet, string $detail): array
    {
        $resources = $this->resources->snapshot($planet);
        if ($detail !== 'complete') {
            $resources = array_map(static fn (array $resource): array => [
                'label' => $resource['label'],
                'stock' => $resource['stock'],
            ], $resources);
        }
        $snapshot = ['detail' => $detail, 'resources' => $resources];
        if ($detail === 'masked') {
            $snapshot['presence'] = $this->repo->espionageForcePresence($planet);
            return $snapshot;
        }

        $universe = $planet->solarSystem->galaxy->universe;
        $fleets = [];
        foreach ($this->repo->espionageShipComposition($planet) as $ship) {
            $tier = $ship['tier'];
            $slug = $ship['slug'];
            $fleets[$slug.':'.$tier] = [
                'label' => $this->catalog->getTierForUniverse($universe, 'ships', $slug, $tier)['label'],
                'tier' => $tier,
                'quantity' => (int) $ship['quantity'],
            ];
        }
        $defenses = [];
        foreach ($this->repo->all(PlanetDefense::class, ['planet' => $planet]) as $defense) {
            if ($defense->quantity > 0) {
                $defenses[$defense->slug.':'.$defense->tier] = [
                    'label' => $this->catalog->getTierForUniverse($universe, 'defenses', $defense->slug, $defense->tier)['label'],
                    'tier' => $defense->tier,
                    'quantity' => $defense->quantity,
                ];
            }
        }
        $snapshot['fleets'] = $fleets;
        $snapshot['defenses'] = $defenses;
        if ($detail !== 'complete') {
            return $snapshot;
        }

        $buildings = [];
        foreach ($this->repo->all(PlanetBuilding::class, ['planet' => $planet]) as $building) {
            if ($building->level > 0) {
                $buildings[$building->slug][$building->tier] = [
                    'label' => $this->catalog->getTierForUniverse($universe, 'buildings', $building->slug, $building->tier)['label'],
                    'level' => $building->level,
                ];
            }
        }
        $research = [];
        if ($planet->owner) {
            foreach ($this->repo->all(PlayerTechnology::class, ['playerUniverse' => $planet->owner]) as $tech) {
                if ($tech->level > 0) {
                    $research[$tech->slug][$tech->tier] = [
                        'label' => $this->catalog->getTierForUniverse($universe, 'technologies', $tech->slug, $tech->tier)['label'],
                        'level' => $tech->level,
                    ];
                }
            }
        } elseif ($planet->npcPlanet) {
            foreach ($planet->nativeResearch($this->catalog->npcPreset($planet->conquestLevel)) as $slug => $ranks) {
                foreach (is_int($ranks) ? ['basic' => $ranks] : $ranks as $tier => $level) {
                    if ($level <= 0) continue;
                    $research[$slug][$tier] = [
                        'label' => $this->catalog->getTierForUniverse($universe, 'technologies', $slug, $tier)['label'],
                        'level' => $level,
                    ];
                }
            }
        }
        $snapshot['buildings'] = $buildings;
        $snapshot['research'] = $research;
        return $snapshot;
    }

    private function notifyObservers(Fleet $spy, Planet $target): void
    {
        $host = $target->owner;
        if (!$host?->isPlayerControlled()) {
            return;
        }
        // Une seule fiche privée par commandant présent, dans la transaction de résolution du vol.
        $seen = [$host->id => true, $spy->playerUniverse->id => true];
        foreach ($this->watch->stationed($this->clock->now(), $target) as $stationed) {
            $observer = $stationed->playerUniverse;
            if (isset($seen[$observer->id])) {
                continue;
            }
            $seen[$observer->id] = true;
            if ($this->relations->allied($observer, $host)) {
                $this->observerReports->record($observer, $host, 'spy_presence', 'detected', $target->coordinates());
                $this->notifications->enqueue($observer, 'Espionnage détecté sur '.$target->coordinates().' en présence de votre flotte.', journalKind: 'spy');
            }
        }
    }

    private function notifyTarget(Fleet $fleet, Planet $target): ?string
    {
        $owner = $target->owner;
        if (!$owner) return null;
        $known = (bool) $this->repo->one(PlayerDiscovery::class, ['playerUniverse' => $owner, 'solarSystem' => $fleet->homePlanet->solarSystem]);
        $name = $known ? $fleet->playerUniverse->getDisplayName() : null;
        $identity = $name !== null ? ' par ' . $name : '';
        $this->notifications->enqueue($owner, 'Sondes d’espionnage détectées sur ' . $target->name . ' depuis ' . $fleet->homePlanet->coordinates() . $identity . '.',journalKind:'spy');
        return $name;
    }
}
