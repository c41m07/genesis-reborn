<?php
namespace App\Controller;

use App\Service\Player\PlayerTime;

use App\Entity\{Galaxy,Planet};
use App\Repository\GameRepository;
use App\Service\Fleet\FleetVisibility;
use App\Service\Voraclys\VoraclysRoaming;
use App\Service\Guild\GuildRelayTraffic;
use App\Service\PirateCampaign\PirateCampaignTraffic;
use App\Service\Universe\UniverseContext;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;

final class FleetSurveillanceController extends AbstractController
{
    #[Route('/flottes/surveillance',name:'app_fleet_surveillance',methods:['GET'])]
    public function surveillance(Request $request,UniverseContext $context,GameRepository $repo,FleetVisibility $visibility,ClockInterface $clock,\App\Service\Fleet\OrbitRequestView $orbits, PirateCampaignTraffic $campaign, \App\Service\Market\MarketTraffic $marketTraffic, GuildRelayTraffic $guildRelay, \App\Service\Fleet\FleetWatch $watch, VoraclysRoaming $roaming): Response
    {
        $member=$context->membership();
        $incoming = $visibility->incoming($member, includeDetails: !$request->query->has('galaxy'));
        $showAlerts = $request->query->getBoolean('alerts');
        $signals = $watch->read($member, $incoming, $showAlerts && !$request->query->getInt('watchGalaxy') ? $watch::MOVEMENT_LIMIT : 1, $showAlerts);
        $alerts = $signals['alerts'];
        $payload=['hasUrgent' => $alerts !== [], 'hasRelayInfo' => $signals['movements'] !== [], 'membership'=>$member->id,'serverNow'=>$clock->now()->format(DATE_ATOM),
            'html'=>$this->renderView('ui/incoming_attacks_list.html.twig', [
                'attacks' => $incoming,
                'campaign_incoming' => $request->query->getBoolean('campaign') ? $campaign->forViewer($member)['incoming'] : [],
            ])];
        if ($request->query->getBoolean('voraclysVisits')) {
            $payload['visitsHtml'] = $this->renderView('colony/_voraclys_visits.html.twig', [
                'visits' => $roaming->visitsFor($member, $clock->now()), 'timezone' => PlayerTime::timezone($member->player),
            ]);
        }
        if ($showAlerts) {
            $guildOnly = $request->query->getBoolean('guildAlerts');
            $payload['alertHtml'] = $this->renderView('ui/fleet_alerts.html.twig', [
                'alerts' => $alerts, 'movements' => $signals['movements'], 'limited' => $signals['limited'], 'guildOnly' => $guildOnly, 'relayPanel' => $request->query->getBoolean('relayPanel'), 'galaxy' => $request->query->getInt('watchGalaxy'), 'timezone' => PlayerTime::timezone($member->player),
            ]);
        }
        if($request->query->getBoolean('orbits')) {
            $colony=null;
            if($request->query->has('colony')) {
                $colony=$repo->find(Planet::class,$request->query->getInt('colony'));
                if(!$colony || $colony->owner?->id!==$member->id || $colony->solarSystem->galaxy->universe->id!==$member->universe->id) throw $this->createNotFoundException('Colonie inaccessible.');
            }
            $rows=$orbits->forMember($member,$colony);
            $payload+=['orbitVersion'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR)),
                'orbitHtml'=>$this->renderView('ui/orbit_requests_list.html.twig',['orbit_requests'=>$rows])];
        }
        if($request->query->has('galaxy')) {
            $galaxy=$repo->find(Galaxy::class,$request->query->getInt('galaxy'));
            if(!$galaxy || $galaxy->universe->id!==$member->universe->id) throw $this->createNotFoundException('Galaxie inaccessible dans cet univers.');
            $signals = [];
            $stacks = [];
            $now = $clock->now();
            foreach ($repo->activeVoraclys($member, $now) as $event) {
                $signal = $roaming->signal($event, $now);
                if ($signal['galaxy'] !== $galaxy->id || in_array($signal['phase'], ['defeated', 'devoured', 'withdrawn'], true)) {
                    continue;
                }
                $system = $signal['system'];
                $stack = $stacks[$system] ?? 0;
                $stacks[$system] = $stack + 1;
                $signals[] = [
                    'system' => $system, 'event' => $event->id, 'phase' => $signal['phase'],
                    'marker' => $this->renderView('universe/_voraclys_marker.html.twig', compact('signal', 'stack')),
                    'sighting' => $this->renderView('universe/_voraclys_sighting.html.twig', [
                        'signal' => $signal, 'preferences' => $member->player->preferences,
                    ]),
                ];
            }
            $payload['voraclys'] = $signals;
            $overview = $request->query->getBoolean('overview');
            $map = $visibility->forMap($member, $galaxy, $alerts, $overview);
            $flights = $map['flights'];
            $traffic = $campaign->forGalaxy($member, $galaxy, $overview);
            $commercial = $marketTraffic->forViewer($member, $overview ? null : $galaxy);
            $payload+=['overview'=>$overview,'relayTraffic'=>$guildRelay->forMap($member, $overview ? null : $galaxy, $flights),'marketTraffic'=>$commercial,'galaxy'=>$galaxy->id,'flights'=>$flights,'guildFilterAvailable'=>$map['guildFilterAvailable'],'campaignTraffic'=>$traffic,
                'fleetLog'=>$this->renderView('universe/_fleet_log.html.twig', [
                    'galaxy_market_traffic' => $commercial, 'galaxy_v2_flights' => $flights, 'galaxy_campaign_traffic' => $traffic,
                ])];
        }
        return $this->json($payload,headers:['Cache-Control'=>'private, no-store']);
    }
}
