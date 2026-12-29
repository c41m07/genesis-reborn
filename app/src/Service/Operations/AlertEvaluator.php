<?php
namespace App\Service\Operations;

use App\Service\ProcessHeartbeat;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class AlertEvaluator
{
    public function __construct(
        #[Autowire('%env(int:OPS_ALERT_SIGNAL_SECONDS)%')] private int $signalSeconds=120,
        #[Autowire('%env(int:OPS_ALERT_RELAY_SECONDS)%')] private int $relaySeconds=300,
        #[Autowire('%env(int:OPS_ALERT_EXHAUSTED_COUNT)%')] private int $exhaustedCount = 1,
        #[Autowire('%env(int:OPS_ALERT_STALLED_COUNT)%')] private int $stalledCount = 1,
    ) { if (min($signalSeconds, $relaySeconds, $exhaustedCount, $stalledCount) < 1) throw new \InvalidArgumentException('Seuil d’alerte invalide.'); }
    public function evaluate(array $snapshot, array $states, ?int $failedCount, ?string $backupStatus=null, array $recentFailures=[]): array
    {
        $conditions=[];$unknown=false;
        $signals = array_column($snapshot['processes'], null, 'service');
        foreach (array_keys(ProcessHeartbeat::MONITORED_SERVICES) as $key) {
            $process = $signals[$key] ?? null;
            $state = $states[$key] ?? null;
            if (in_array($state,['exited','dead','paused'],true)) {
                $conditions[$key]=['status'=>'alert','message'=>$key.' : processus arrêté ou en pause (supervision : '.$state.').','grace'=>0];
            } elseif ($state!=='running' && $state!=='restarting') {
                $conditions[$key]=['status'=>'unknown','message'=>$key.' : supervision indisponible.'];$unknown=true;
            } elseif ($process === null || $process['status']==='unknown') {
                $conditions[$key]=['status'=>'unknown','message'=>$key.' : signal illisible ou horodatage incohérent.'];$unknown=true;
            } elseif ($state==='restarting' || $process['status']==='missing') {
                $conditions[$key]=['status'=>'alert','message'=>$key.' : redémarrage ou aucun signal reçu depuis le début de l’observation.','grace'=>$this->signalSeconds];
            } else {
                $late=$process['age_seconds']>=$this->signalSeconds;
                $conditions[$key]=['status'=>$late?'alert':'ok','message'=>$key.' : dernier signal il y a '.$process['age_seconds'].' secondes.','grace'=>0];
            }
        }
        if (!$snapshot['outbox_available']) {
            $conditions['outbox']=['status'=>'unknown','message'=>'Collecte des relais indisponible.'];$unknown=true;
        } else {
            $delay=$snapshot['outbox_pending'][0]['overdue_seconds']??0;
            $conditions['outbox']=['status'=>$delay>=$this->relaySeconds?'alert':'ok','message'=>'Retard maximal des publications en attente : '.$delay.' secondes.','grace'=>0];
        }
        $fleetHealth = $snapshot['fleet_health'] ?? [];
        if (!($fleetHealth['available'] ?? false)) {
            $conditions['missions']=['status'=>'unknown','message'=>'Collecte des voyages de flotte indisponible.'];$unknown=true;
        } else {
            $conditions['missions']=['status'=>$fleetHealth['total']>0?'alert':'ok','message'=>$fleetHealth['unscheduled'].' voyage(s) sans jeton de départ et '.$fleetHealth['overdue'].' en retard au-delà du seuil de leur univers.','grace'=>0];
        }
        if (isset($snapshot['occupation_health'])) {
            $count = $snapshot['occupation_health']['total'];
            $unknown = $unknown || $count === null;
            $conditions['occupations'] = ['status' => $count === null ? 'unknown' : ($count >= $this->stalledCount ? 'alert' : 'ok'),
                'message' => $count === null ? 'Suivi des occupations indisponible.' : $count.' occupation(s) sans progression.', 'grace' => 0];
        }
        if (isset($fleetHealth['exhausted'])) {
            $conditions['transports'] = ['status' => $fleetHealth['exhausted'] >= $this->exhaustedCount ? 'alert' : 'ok',
                'message' => $fleetHealth['exhausted'].' transport(s) ayant épuisé les reprises automatiques.', 'grace' => 0];
        }
        $conditions['failed']=['status'=>$failedCount===null?'unknown':($failedCount>0?'alert':'ok'),'message'=>$failedCount===null?'Transport d’échecs indisponible.':$failedCount.' message(s) dans le transport d’échecs.','grace'=>0];
        if ($failedCount > 0) {
            $details = [
                'Des tâches différées ont échoué et restent dans la file. Un rappel peut concerner les mêmes messages.',
                'État au moment du relevé :',
                $conditions['worker']['message'],
                $conditions['simulation-worker']['message'],
            ];
            if ($recentFailures === []) {
                $details[] = 'Aucun détail récent disponible. RabbitMQ fournit uniquement le nombre de messages en attente.';
            } else {
                $details[] = 'Dernier échec observé par worker sur 24 h (le lien avec les messages encore en file est inconnu) :';
                array_push($details, ...$recentFailures);
            }
            $details[] = 'Pour examiner les journaux depuis le dossier de déploiement :';
            $details[] = 'docker compose --env-file .env.prod -f compose.prod.yaml logs --timestamps --tail=100 worker simulation-worker';
            $conditions['failed']['message'] .= "\n".implode("\n", $details);
        }
        $unknown=$unknown||$failedCount===null||!$snapshot['database_healthy'];
        if ($backupStatus!==null) {
            $unknown=$unknown||$backupStatus==='unknown';
            $conditions['backup']=['status'=>$backupStatus==='running'?'pending':($backupStatus==='unknown'?'unknown':($backupStatus==='ok'?'ok':'alert')),'message'=>$backupStatus==='running'?'Sauvegarde en cours, réussite pas encore confirmée.':($backupStatus==='ok'?'Sauvegarde récente et intégrité vérifiée.':'Sauvegarde échouée, trop ancienne ou contrôle indisponible.'),'grace'=>0];
        }
        $conditions['collection']=['status'=>$unknown?'alert':'ok','message'=>$unknown?'Un relevé d’exploitation (processus, base, transport ou sauvegarde) est indisponible ; les états inconnus ne prouvent pas un rétablissement.':'Toutes les collectes sont disponibles.','grace'=>0];
        return $conditions;
    }
}
