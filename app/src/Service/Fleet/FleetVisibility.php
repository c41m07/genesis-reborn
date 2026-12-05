<?php
namespace App\Service\Fleet;

use App\Entity\{Fleet,FleetShip,Galaxy,GuildHallConvoy,Planet,PlayerDiscovery,PlayerUniverse,SolarSystem};
use App\Service\Guild\GuildCommandSortieDeparture;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Player\{LeaderboardService,RelationResolver};
use Psr\Clock\ClockInterface;

final class FleetVisibility
{
    public const MISSIONS=['explore'=>'Exploration','spy'=>'Espionnage','colonize'=>'Colonisation','transport'=>'Transport','attack'=>'Attaque','conquer'=>'Conquête JcE','defend'=>'Défense','orbit'=>'Mise en orbite','station'=>'Stationnement','voraclys_assault'=>'Assaut contre Voraclys','voraclys_defend'=>'Secours contre Voraclys','voraclys_intercept'=>'Interception de Voraclys',GuildHallConvoy::MISSION=>'Convoi du Hall de guilde',GuildCommandSortieDeparture::MISSION=>'Sortie de guilde'];
    private const STATUSES=['traveling'=>'En vol','returning'=>'Retour','attacking'=>'Combat','defending'=>'Défense','orbiting'=>'En orbite','occupying'=>'Occupation JcE','orbit_pending'=>'Demande d’orbite','station_waiting'=>'Stationnement en attente'];

    public function __construct(private GameRepository $repo,private RelationResolver $relations,private AttackDetection $detection,
        private GameCatalog $catalog,private LeaderboardService $leaderboard,private ClockInterface $clock,
        private TransportService $transports, private OrbitPolicy $orbitPolicy, private OrbitRequestState $orbitRequests, private FleetWatch $watch, private \App\Service\Voraclys\VoraclysSorties $hunts, private IntergalacticMapProjection $intergalacticMap) {}

    /** @return array{flights:list<array>, guildFilterAvailable:bool} */
    public function forMap(PlayerUniverse $viewer, ?Galaxy $galaxy, ?array $alerts = null, bool $overview = false): array
    {
        if (!$galaxy || !$this->canRead($viewer) || $galaxy->universe->id !== $viewer->universe->id) {
            return ['flights' => [], 'guildFilterAvailable' => false];
        }
        $alerts ??= $this->watch->active($viewer);
        $approaches = array_column(array_filter($alerts, static fn (array $alert) => $alert['flight'] !== null), null, 'flight');
        $known = $this->knownSystems($viewer);
        $level = $this->detection->level($viewer);
        $now = $this->clock->now();
        $fleets = $this->repo->activeFleetsInUniverse($viewer->universe, $overview ? null : $galaxy);
        $guilds = $this->mapGuilds($viewer, $fleets);
        $viewerGuild = $guilds[$viewer->id] ?? null;
        $visible = [];
        $withComposition = [];
        $guildTracks = [];
        $allies = [];
        $sharedApproaches = [];
        $trackedApproaches = [];
        foreach ($fleets as $fleet) {
            $origin = $this->sortieSystem($fleet, 'origin') ?? $this->origin($fleet)->solarSystem;
            $destination = $this->sortieSystem($fleet, 'target') ?? $fleet->destination?->solarSystem ?? $fleet->destinationSystem;
            if (!$destination || $origin->galaxy->universe->id !== $viewer->universe->id
                || $destination->galaxy->universe->id !== $viewer->universe->id
                || (!$overview && $origin->galaxy->id !== $galaxy->id && $destination->galaxy->id !== $galaxy->id)) {
                continue;
            }
            $owner = $fleet->playerUniverse;
            $guildPeer = $viewerGuild !== null && $owner->id !== $viewer->id
                && ($guilds[$owner->id] ?? null) === $viewerGuild;
            $guildFlight = $guildPeer && isset($known[$origin->id], $known[$destination->id]);
            $allies[$owner->id] ??= $guildPeer || $this->relations->allied($viewer, $owner);
            $approach = $fleet->status === 'traveling' && AttackDetection::isAttackMission($fleet->mission)
                ? $approaches[$fleet->id] ?? null : null;
            if ($approach && $approach['planet'] !== $fleet->destination?->id) {
                $approach = null;
            }
            // Une requête sur la galaxie de départ ne doit pas confirmer une origine inconnue.
            if (!$overview && $approach && !isset($known[$origin->id]) && $destination->galaxy->id !== $galaxy->id) {
                continue;
            }
            if (!$this->visible($viewer, $fleet, $known, $level, $now, $allies[$owner->id], $guildFlight)) {
                if (!$approach) {
                    continue;
                }
                $sharedApproaches[$fleet->id] = true;
            }

            if ($approach) {
                $trackedApproaches[$fleet->id] = $approach;
            }
            $visible[] = $fleet;
            if ($guildFlight) {
                $guildTracks[$fleet->id] = true;
            } elseif (!isset($sharedApproaches[$fleet->id])) {
                $withComposition[] = $fleet;
            }
        }

        // Un contact partagé par la guilde autorise uniquement la lecture du trajet.
        $shipsByFleet = $this->shipsByFleet($withComposition);
        $rows = [];
        foreach ($visible as $fleet) {
            $row = $this->row($viewer, $fleet, $known, $shipsByFleet[$fleet->id] ?? [], isset($guildTracks[$fleet->id]) || isset($sharedApproaches[$fleet->id]));
            if (IntergalacticNavigation::usesV2($fleet->navigation)) {
                $row = $this->projectIntergalacticFlight($viewer, $overview ? null : $galaxy, $fleet, $row, $known, $trackedApproaches[$fleet->id] ?? null);
            } elseif (isset($trackedApproaches[$fleet->id])) {
                $knownOrigin = $row['originSystemId'] !== null;
                $row['watchStart'] = $knownOrigin ? $fleet->departureAt->format(DATE_ATOM) : $approaches[$fleet->id]['detectedAt'];
                $row['watchApproach'] = true;
                if (isset($sharedApproaches[$fleet->id])) {
                    unset($row['guildFlight']);
                    $row['relationLabel'] = $approaches[$fleet->id]['relay'] ? 'Relais de guilde' : 'Surveillance en orbite';
                }
                // Une origine inconnue ne donne ni l’heure du départ ni les étapes antérieures.
                if (!$knownOrigin) {
                    $row['departureAt'] = $row['progressBase'] = $row['progressAt'] = null;
                    $row['localLegs'] = [['systemId' => $row['destinationSystemId'], 'from' => 10,
                        'to' => $fleet->destination->position, 'start' => 0, 'end' => 1]];
                } else {
                    $activeLeg = $fleet->navigation['active'] ?? null;
                    if (($activeLeg['status'] ?? null) === $fleet->status) {
                        $row['progressAt'] = $activeLeg['at'] ?? null;
                        $row['progressBase'] = $activeLeg['progress'] ?? null;
                    }
                    $row['localLegs'] = $this->localLegs($fleet, $known, false);
                }
            } else {
                $row['localLegs'] = $row['departureAt'] && !($row['recallRoute']['hidden'] ?? false)
                    ? $this->localLegs($fleet, $known, $row['ownedByCurrentPlayer']) : [];
            }
            $rows[] = $row;
        }

        foreach ($alerts as $alert) {
            if ($alert['battle'] === null || (!$overview && $alert['galaxy'] !== $galaxy->id)) {
                continue;
            }
            // Un témoin du combat voit le lieu, sans recevoir les trajets ni l’identité des participants.
            $rows[] = ['id' => -$alert['battle'], 'watchBattle' => true, 'mission' => 'attack',
                'missionLabel' => 'Combat en cours', 'status' => 'attacking', 'statusLabel' => 'Combat',
                'destinationName' => $alert['name'], 'destinationCoordinates' => $alert['coordinates'],
                'destinationSystemId' => $alert['system'], 'destinationPlanetId' => $alert['planet'],
                'destinationGalaxy' => explode(':', $alert['coordinates'], 2)[0], 'arrivalAt' => null];
        }

        return ['flights' => $rows, 'guildFilterAvailable' => $viewerGuild !== null];
    }

    /** La carte ne doit pas dévoiler la trajectoire, ni l'heure de départ, d'une approche détectée sans origine connue. */
    private function projectIntergalacticFlight(PlayerUniverse $viewer, ?Galaxy $galaxy, Fleet $fleet, array $row, array $known, ?array $approach): array
    {
        $row['intergalactic'] = true;
        $row['recallRoute'] = null;
        $row['forwardRoute'] = true;
        $own = $row['ownedByCurrentPlayer'];
        $hostile = !$own && AttackDetection::isAttackMission($fleet->mission);
        if ($hostile && $row['originSystemId'] === null) {
            $row['ownerName'] = 'Commandant inconnu';
        }
        $incoming = $hostile && $fleet->status === 'traveling'
            && ($approach !== null || $fleet->destination?->owner?->id === $viewer->id);
        if ($incoming) {
            $row['watchApproach'] = true;
            if ($approach !== null && ($row['guildFlight'] ?? false)) {
                unset($row['guildFlight']);
                $row['relationLabel'] = $approach['relay'] ? 'Relais de guilde' : 'Surveillance en orbite';
            }
            $row['departureAt'] = $row['progressAt'] = $row['progressBase'] = null;
            // L'alerte reste un repère sur la cible : pas de faux trajet pendant le corridor.
            return $row + ['mapLegs' => [], 'localLegs' => [], 'transitRanges' => []];
        }

        if ($fleet->status === 'returning') {
            $landing = $fleet->returnPlanet ?? $fleet->homePlanet;
            $system = $landing->solarSystem;
            $coordinates = $fleet->navigation['return_target'] ?? null;
            if (($coordinates[0] ?? null) !== $system->id || ($coordinates[4] ?? null) !== $landing->position) {
                // Sans point d’arrivée confirmé, ne pas annoncer un port à partir de l’ancien trajet.
                $row['destinationName'] = 'Port non confirmé';
                $row['destinationCoordinates'] = $row['destinationPlanetId'] = $row['destinationSystemId'] = null;
                return $row + ['mapLegs' => [], 'localLegs' => [], 'transitRanges' => []];
            }
            $row['originName'] = isset($fleet->navigation['recall']) ? 'Point de rappel' : ($fleet->destination?->name ?? $fleet->destinationSystem?->name ?? 'Retour');
            if (!$own && (!isset($known[$row['destinationSystemId']]) || !isset($known[$system->id]))) {
                // Sans connaissance des deux systèmes, le retour ne donne aucune position supplémentaire.
                $row['originName'] = 'Origine non découverte';
                $row['destinationName'] = 'Port non découvert';
                $row['destinationCoordinates'] = $row['destinationPlanetId'] = $row['destinationSystemId'] = null;
                return $row + ['mapLegs' => [], 'localLegs' => [], 'transitRanges' => []];
            }
            $row['destinationPlanetId'] = $landing->id;
            $row['destinationGalaxyId'] = $system->galaxy->id;
            $row['destinationGalaxy'] = $system->galaxy->coordinateCode();
            $row['destinationSystemId'] = $system->id;
            $row['destinationX'] = $system->coordX;
            $row['destinationY'] = $system->coordY;
            $row['destinationName'] = $landing->name;
            $row['destinationCoordinates'] = $landing->coordinates();
        }

        return $row + $this->intergalacticMap->project($fleet, $galaxy?->id, $known, $own);
    }

    /**
     * Relire les adhésions actuelles à chaque réponse de carte, en une requête.
     * Une alliance personnelle ou entre guildes ne donne pas accès aux sondes.
     * @param list<Fleet> $fleets
     * @return array<int, int>
     */
    private function mapGuilds(PlayerUniverse $viewer, array $fleets): array
    {
        if (!$this->catalog->forUniverse($viewer->universe)['features']['guilds_enabled']) {
            return [];
        }
        $memberships = [$viewer->id => $viewer];
        foreach ($fleets as $fleet) {
            $owner = $fleet->playerUniverse;
            if ($owner->isPlayerControlled() && $owner->player->lockedAt === null) {
                $memberships[$owner->id] = $owner;
            }
        }
        $guilds = [];
        foreach ($this->repo->guildMemberships(array_values($memberships), $viewer->universe) as $member) {
            $guilds[$member->playerUniverse->id] = $member->guild->id;
        }

        return $guilds;
    }

    /**
     * Les durées figées au départ placent les frontières de l’hyperespace sur la progression du vol.
     * La carte ne reçoit que les segments locaux autorisés, sans carburant ni vitesse des vaisseaux.
     * @return list<array{systemId:int, from:int, to:int, start:float, end:float}>
     */
    private function localLegs(Fleet $fleet, array $known, bool $own): array
    {
        $navigation = $fleet->navigation;
        $duration = $navigation['seconds'] ?? 0;
        $segments = [];
        $elapsed = 0.0;
        if ($duration <= 0 || !in_array($fleet->status, ['traveling', 'returning'], true)) {
            return [];
        }
        foreach ($navigation['legs'] ?? [] as $leg) {
            $start = $elapsed / $duration;
            $elapsed += $leg['seconds'];
            $systemId = $leg['from'][0];
            if ($leg['hyper'] || $systemId !== $leg['to'][0] || (!$own && !isset($known[$systemId]))) {
                continue;
            }
            $segments[] = [
                'systemId' => $systemId,
                'from' => $leg['from'][4] ?? 10,
                'to' => $leg['to'][4] ?? 10,
                'start' => $start,
                'end' => $elapsed / $duration,
            ];
        }

        return $segments;
    }

    public function incoming(PlayerUniverse $viewer, bool $includeDetails = true): array
    {
        if (!$this->canRead($viewer)) return [];
        $known = $this->knownSystems($viewer);
        $level = $this->detection->level($viewer);
        $now = $this->clock->now();
        $missions = array_values(array_diff(array_keys(self::MISSIONS), ['spy']));
        $visible = [];
        foreach ($this->repo->incomingFleets($viewer, $missions) as $fleet) {
            // Réutiliser les mêmes protections que la carte : origine découverte,
            // univers, espionnage privé et préavis des attaques restent autoritaires.
            if ($this->visible($viewer, $fleet, $known, $level, $now, false)) $visible[] = $fleet;
        }
        $hunts = $this->hunts->incomingPursuits($viewer, $now);
        if (!$visible && !$hunts) return [];
        // Les attaques détectées restent prioritaires quand les transports s’ajoutent au panneau.
        usort($visible, static function (Fleet $left, Fleet $right): int {
            $leftHostile = AttackDetection::isAttackMission($left->mission);
            $rightHostile = AttackDetection::isAttackMission($right->mission);
            return ($rightHostile <=> $leftHostile)
                ?: (($left->arrivalAt?->getTimestamp() ?? PHP_INT_MAX) <=> ($right->arrivalAt?->getTimestamp() ?? PHP_INT_MAX))
                ?: ($left->id <=> $right->id);
        });
        // Charger les effectifs seulement pour les flottes visibles, en une lecture ciblée.
        $shipsByFleet = $this->shipsByFleet($visible);
        $transportIds = [];
        foreach ($visible as $fleet) {
            if ($fleet->mission === 'transport') {
                $transportIds[] = $fleet->id;
            }
        }
        $reports = $this->repo->incomingTransportReportStates($viewer, $transportIds);
        $detailIds = [];
        $enemies = [];
        if ($includeDetails) {
            foreach ($visible as $fleet) {
                if ($this->canShareDeparture($viewer, $fleet, $known, $now, isset($reports[$fleet->id]), $enemies)) {
                    $detailIds[] = $fleet->id;
                }
            }
        }
        $departures = $this->repo->incomingFleetDepartureDetails($viewer, $detailIds);
        $rows = [];
        foreach ($visible as $fleet) {
            $row = $this->row($viewer, $fleet, $known, $shipsByFleet[$fleet->id] ?? []);
            // Le retrait du rapport masque le lien, pas la flotte ni son manifeste autorisé.
            if (isset($reports[$fleet->id]) && !$reports[$fleet->id]['removed']) {
                $row['transportReportId'] = $reports[$fleet->id]['id'];
            }
            if (isset($departures[$fleet->id])) {
                $detail = $this->departureDetail($viewer, $fleet->mission, $departures[$fleet->id]);
                if ($detail !== null) {
                    $row['incomingDetail'] = $detail;
                }
            }
            $rows[] = $row;
        }
        if (!$hunts) return $rows;
        $rows = [...$hunts, ...$rows];
        usort($rows, static function (array $left, array $right): int {
            $hostile = ['attack', 'conquer', 'voraclys_pursuit'];
            return (in_array($right['mission'], $hostile, true) <=> in_array($left['mission'], $hostile, true))
                ?: strcmp($left['arrivalAt'] ?? '9999', $right['arrivalAt'] ?? '9999');
        });
        return $rows;
    }

    /** @param array<int, bool> $enemies Relation relue une fois par expéditeur. */
    private function canShareDeparture(
        PlayerUniverse $viewer,
        Fleet $fleet,
        array $known,
        \DateTimeImmutable $now,
        bool $hasTransportReport,
        array &$enemies,
    ): bool {
        $sender = $fleet->playerUniverse;
        if (!in_array($fleet->mission, ['transport', 'defend', 'orbit'], true)
            || $fleet->status !== 'traveling' || !$fleet->arrivalAt || $fleet->arrivalAt <= $now
            || !$sender->isPlayerControlled() || $sender->player->lockedAt !== null
            || $sender->universe->id !== $viewer->universe->id
            || $fleet->destination?->owner?->id !== $viewer->id
            || !isset($known[$fleet->homePlanet->solarSystem->id])
        ) {
            return false;
        }

        $enemies[$sender->id] ??= $this->relations->enemy($viewer, $sender);
        if ($enemies[$sender->id]) {
            return false;
        }
        if ($fleet->mission === 'transport') {
            return $hasTransportReport && $this->transports->canReceive($sender, $fleet->destination);
        }
        if ($fleet->mission === 'defend') {
            // Un renfort envoyé à un occupant peut viser une colonie dont le
            // propriétaire n’est pas l’hôte de la mission.
            return $fleet->orbitDurationSeconds === 0;
        }

        $request = $this->orbitRequests->read($fleet);
        return ($request['recipient_id'] ?? null) === $viewer->id
            && ($request['planet_id'] ?? null) === $fleet->destination->id
            && in_array($request['status'] ?? null, ['pending', 'accepted_manual', 'accepted_auto'], true)
            && $this->orbitPolicy->canRequest($sender, $fleet->destination);
    }

    /**
     * @param array{ships:array, freight:array} $departure
     * @return array{ships:list<array{label:string,tier:string,quantity:int}>,resources:array<string,array{label:string,stock:float}>}|null
     */
    private function departureDetail(PlayerUniverse $viewer, string $mission, array $departure): ?array
    {
        $definitions = $this->catalog->forUniverse($viewer->universe)['catalog']['ships'];
        $tiers = $this->catalog->tiers();
        $ships = [];
        foreach ($departure['ships'] as $ship) {
            if (!is_array($ship) || !is_string($ship['slug'] ?? null) || !is_string($ship['tier'] ?? null)
                || !is_int($ship['quantity'] ?? null) || $ship['quantity'] <= 0
                || !isset($definitions[$ship['slug']]['label'], $tiers[$ship['tier']]['label'])
            ) {
                return null;
            }
            $key = $ship['slug'].':'.$ship['tier'];
            $ships[$key] ??= [
                'label' => $definitions[$ship['slug']]['label'],
                'tier' => $tiers[$ship['tier']]['label'],
                'quantity' => 0,
            ];
            $ships[$key]['quantity'] += $ship['quantity'];
        }
        if ($ships === []) {
            return null;
        }

        if ($mission !== 'transport') {
            // Les ordres de défense et d’orbite n’autorisent pas de fret.
            return ['ships' => array_values($ships), 'resources' => []];
        }
        $freight = [];
        foreach ($this->catalog->rules()['resources'] as $slug => $label) {
            // Le fret au départ ne contient que la charge choisie. Le stock
            // d’hydrogène brut de la flotte y ajouterait la réserve de carburant.
            $value = $departure['freight'][$slug] ?? 0;
            if ((is_float($value) || is_int($value)) && is_finite((float) $value) && $value > 0) {
                $freight[$slug] = ['label' => $label, 'stock' => (float) $value];
            }
        }
        return ['ships' => array_values($ships), 'resources' => $freight];
    }

    private function canRead(PlayerUniverse $viewer): bool
    {
        return $viewer->isPlayerControlled() && $viewer->player->lockedAt===null && $viewer->universe->isAccessible($this->clock->now());
    }

    private function knownSystems(PlayerUniverse $viewer): array
    {
        $known=[];
        foreach($this->repo->all(PlayerDiscovery::class,['playerUniverse'=>$viewer]) as $discovery)
            if($discovery->solarSystem->galaxy->universe->id===$viewer->universe->id) $known[$discovery->solarSystem->id]=true;
        foreach($this->repo->planets($viewer->universe,$viewer) as $planet) $known[$planet->solarSystem->id]=true;
        return $known;
    }

    private function visible(PlayerUniverse $viewer,Fleet $fleet,array $known,int $level,\DateTimeImmutable $now,bool $allied, bool $guildFlight = false): bool
    {
        $origin=$this->origin($fleet)->solarSystem;$target=$fleet->destination?->solarSystem??$fleet->destinationSystem;
        if(!isset(self::STATUSES[$fleet->status]) || !$target || $fleet->playerUniverse->universe->id!==$viewer->universe->id
            || $origin->galaxy->universe->id!==$viewer->universe->id || $target->galaxy->universe->id!==$viewer->universe->id) return false;
        if($fleet->playerUniverse->id===$viewer->id) return true;
        // La mission d’origine n’indique pas la nouvelle route. Ne pas exposer un repli
        // privé à l’ancien destinataire par les règles de visibilité de la mission initiale.
        if (FleetStationing::isPortRecovery($fleet)) return false;
        // Même guilde et destinations déjà connues : seule la carte reçoit ces sondes.
        if($fleet->mission==='spy') return $guildFlight;
        $recipient=$fleet->destination?->owner?->id===$viewer->id;
        if ($fleet->mission === GuildCommandSortieDeparture::MISSION) {
            if ($recipient && $fleet->status === 'traveling') {
                return $this->detection->detected($fleet, $now, $level);
            }

            // Hors de l’alerte de la cible, seule la carte de la guilde montre
            // le trajet, et seulement si ses deux systèmes réels sont connus.
            return $guildFlight;
        }
        if($recipient && $fleet->status==='traveling' && AttackDetection::isAttackMission($fleet->mission)) return $this->detection->detected($fleet,$now,$level);
        if ($recipient && $fleet->status === 'returning' && isset($fleet->navigation['recall']) && AttackDetection::isAttackMission($fleet->mission)) {
            return $guildFlight || ($allied && isset($known[$origin->id], $known[$target->id]));
        }
        return $recipient || ($allied && isset($known[$origin->id],$known[$target->id]));
    }

    private function sortieSystem(Fleet $fleet, string $endpoint): ?SolarSystem
    {
        $id = $fleet->navigation[$endpoint][0] ?? null;
        if ($fleet->mission !== GuildCommandSortieDeparture::MISSION || !is_int($id)) {
            return null;
        }
        $system = $this->repo->find(SolarSystem::class, $id);

        return $system instanceof SolarSystem && $system->galaxy->universe->id === $fleet->playerUniverse->universe->id
            ? $system : null;
    }

    private function origin(Fleet $fleet): Planet
    {
        $id=$fleet->status==='station_waiting'?($fleet->navigation['station']['position_planet_id']??0):($fleet->navigation['station']['route_origin_id']??0);
        $planet=$fleet->mission==='station' && $id?$this->repo->find(Planet::class,$id):null;
        return $planet && $planet->solarSystem->galaxy->universe->id===$fleet->playerUniverse->universe->id?$planet:$fleet->homePlanet;
    }

    /**
     * @param list<Fleet> $fleets
     * @return array<int,list<FleetShip>>
     */
    private function shipsByFleet(array $fleets): array
    {
        $ships = [];
        foreach (array_chunk($fleets, 250) as $batch) {
            foreach ($this->repo->all(FleetShip::class, ['fleet' => $batch]) as $ship) {
                $ships[$ship->fleet->id][] = $ship;
            }
        }
        return $ships;
    }

    /** @param list<FleetShip> $preparedShips */
    private function row(PlayerUniverse $m,Fleet $fleet,array $known,array $preparedShips, bool $shareGuildTrack = false): array
    {
        $originPlanet=$this->origin($fleet);
        $originSystem=$this->sortieSystem($fleet, 'origin') ?? $originPlanet->solarSystem;
        $destinationSystem=$this->sortieSystem($fleet, 'target') ?? $fleet->destination?->solarSystem ?? $fleet->destinationSystem;
        $isOwnFleet=$fleet->playerUniverse->id===$m->id;$targetsOwnColony=$fleet->destination?->owner?->id===$m->id;
        $ships = $shareGuildTrack ? [] : array_values(array_filter(
            $preparedShips,
            static fn (FleetShip $ship): bool => $ship->quantity > 0,
        ));
        $shipsSummary = $isOwnFleet ? implode(' · ', array_map(fn (FleetShip $ship): string => $ship->quantity.' × '.($m->universe->gameSettings['catalog_overrides']['ships'][$ship->slug]['label'] ?? $this->catalog->displayLabel($ship->slug)).' ('.$this->catalog->tiers()[$ship->tier]['label'].')', $ships)) : null;
        $relationLabel = $isOwnFleet ? 'Votre empire' : ($targetsOwnColony ? 'Flotte entrante' : 'Allié');
        $recallRoute=null;
        if(isset($fleet->navigation['recall']) && $fleet->status==='returning') {
            $returnPlanet=$fleet->returnPlanet??$fleet->homePlanet;
            $canSeeRoute=$isOwnFleet || (isset($known[$originSystem->id],$known[$destinationSystem->id],$known[$returnPlanet->solarSystem->id]));
            $recallRoute=$canSeeRoute?['startProgress'=>(float)$fleet->navigation['recall']['progress'],
                'returnSystemId'=>$returnPlanet->solarSystem->id,'returnName'=>$returnPlanet->name,
                'returnPosition'=>$returnPlanet->position]:['hidden'=>true];
        }
        $progressState=($fleet->navigation['active']['status']??null)===$fleet->status?$fleet->navigation['active']:null;

        $seeOrigin=$isOwnFleet || isset($known[$originSystem->id]);
        $incomingAttack=!$isOwnFleet && $targetsOwnColony && AttackDetection::isAttackMission($fleet->mission) && $fleet->status==='traveling';
        $row = [
            'id' => $fleet->id,
            'mission' => $fleet->mission,
            'missionLabel' => self::MISSIONS[$fleet->mission] ?? 'Mission',
            'status' => $fleet->status,
            'statusLabel' => self::STATUSES[$fleet->status],
            'relationLabel' => $shareGuildTrack ? 'Guilde' : $relationLabel,
            'ownerName' => $fleet->playerUniverse->getDisplayName(),
            'originSystemId' => $seeOrigin?$originSystem->id:null,
            'originGalaxy' => $seeOrigin?$originSystem->galaxy->coordinateCode():null,
            'originX' => $seeOrigin?$originSystem->coordX:null,
            'originY' => $seeOrigin?$originSystem->coordY:null,
            'originName' => $seeOrigin?$originPlanet->name:'Origine non découverte',
            'originCoordinates' => $seeOrigin?$originPlanet->coordinates():null,
            'destinationPlanetId' => $fleet->destination?->id,
            'destinationGalaxyId' => $destinationSystem->galaxy->id,
            'destinationSystemId' => $destinationSystem->id,
            'destinationGalaxy' => $destinationSystem->galaxy->coordinateCode(),
            'destinationX' => $destinationSystem->coordX,
            'destinationY' => $destinationSystem->coordY,
            'destinationName' => $fleet->getDestinationName() ?? $destinationSystem->name,
            'destinationCoordinates' => $fleet->destination?->coordinates() ?? ($destinationSystem->galaxy->coordinateCode().':'.$destinationSystem->number()),
            'recallRoute'=>$recallRoute,
            'forwardRoute'=>$fleet->mission==='station' && isset($fleet->navigation['station']['route_origin_id']),
            'progressBase'=>$incomingAttack?null:($progressState['progress']??null),
            'progressAt'=>$incomingAttack?null:($progressState['at']??null),
            'departureAt' => $incomingAttack?null:$fleet->departureAt?->format(\DateTimeInterface::ATOM),
            'arrivalAt' => $fleet->arrivalAt?->format(\DateTimeInterface::ATOM),
            'ownedByCurrentPlayer' => $isOwnFleet,
        ];
        if ($isOwnFleet && FleetStationing::isPortRecovery($fleet)) {
            $state = $fleet->navigation['port_recovery'];
            $source = isset($state['from'][0]) ? $this->repo->find(SolarSystem::class, $state['from'][0]) : null;
            if ($source instanceof SolarSystem && $source->galaxy->universe->id === $m->universe->id) {
                $port = $fleet->status === 'returning' ? $fleet->returnPlanet : null;
                $target = $port?->solarSystem ?? $source;
                $row['originSystemId'] = $source->id;
                $row['originGalaxy'] = $source->galaxy->coordinateCode();
                $row['originX'] = $source->coordX;
                $row['originY'] = $source->coordY;
                $row['originName'] = 'Position de repli';
                $row['originCoordinates'] = $state['label'];
                $row['destinationPlanetId'] = $port?->id;
                $row['destinationGalaxyId'] = $target->galaxy->id;
                $row['destinationSystemId'] = $target->id;
                $row['destinationGalaxy'] = $target->galaxy->coordinateCode();
                $row['destinationX'] = $target->coordX;
                $row['destinationY'] = $target->coordY;
                $row['destinationName'] = $port?->name ?? 'Repli en attente';
                $row['destinationCoordinates'] = $port?->coordinates() ?? $state['label'];
                $row['statusLabel'] = $port === null ? 'Repli en attente' : 'Repli';
                $row['forwardRoute'] = true;
            }
        }
        if ($fleet->mission === GuildCommandSortieDeparture::MISSION) {
            // La route du Centre est figée dans le sens réel du mouvement. La
            // colonie personnelle de base n’est pas le point de départ à l’aller.
            $position = $fleet->navigation['target'][4] ?? null;
            $isReturning = $fleet->status === 'returning';
            $targetPlanet = $isReturning ? ($position === 0 ? null : $fleet->homePlanet) : $fleet->destination;
            $coordinates = static fn (SolarSystem $system) => $system->galaxy->coordinateCode().':'.$system->number();
            $row['originName'] = $seeOrigin
                ? ($isReturning ? ($fleet->destination?->name ?? $originSystem->name) : 'Centre de commandement')
                : 'Origine non découverte';
            $row['originCoordinates'] = $seeOrigin ? $coordinates($originSystem) : null;
            $row['destinationPlanetId'] = $targetPlanet?->id;
            $row['destinationName'] = $targetPlanet?->name ?? 'Centre de commandement';
            $row['destinationCoordinates'] = $targetPlanet?->coordinates() ?? $coordinates($destinationSystem);
            $row['forwardRoute'] = true;
        }
        if ($shareGuildTrack) {
            return $row + ['guildFlight' => true];
        }

        return $row + [
            'shipCount' => array_sum(array_map(static fn (FleetShip $ship): int => $ship->quantity, $ships)),
            'fleetPoints' => $this->leaderboard->fleetPoints($fleet, $ships),
            'ships' => $shipsSummary,
        ];
    }
}
