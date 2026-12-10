<?php
namespace App\Service\Operations;

use App\Service\ProcessHeartbeat;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class AlertEvaluator
{
    public function __construct(
        #[Autowire('%env(int:OPS_ALERT_SIGNAL_SECONDS)%')] private int $signalSeconds=120,
        #[Autowire('%env(int:OPS_ALERT_RELAY_SECONDS)%')] private int $relaySeconds=300,
    ) { if ($signalSeconds<1 || $relaySeconds<1) throw new \InvalidArgumentException('Seuil d’alerte invalide.'); }
    public function evaluate(array $snapshot, array $states, ?int $failedCount, ?string $backupStatus=null): array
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
        $conditions['failed']=['status'=>$failedCount===null?'unknown':($failedCount>0?'alert':'ok'),'message'=>$failedCount===null?'Transport d’échecs indisponible.':$failedCount.' message(s) dans le transport d’échecs.','grace'=>0];
        $unknown=$unknown||$failedCount===null||!$snapshot['database_healthy'];
        if ($backupStatus!==null) {
            $unknown=$unknown||$backupStatus==='unknown';
            $conditions['backup']=['status'=>$backupStatus==='running'?'pending':($backupStatus==='unknown'?'unknown':($backupStatus==='ok'?'ok':'alert')),'message'=>$backupStatus==='running'?'Sauvegarde en cours, réussite pas encore confirmée.':($backupStatus==='ok'?'Sauvegarde récente et intégrité vérifiée.':'Sauvegarde échouée, trop ancienne ou contrôle indisponible.'),'grace'=>0];
        }
        $conditions['collection']=['status'=>$unknown?'alert':'ok','message'=>$unknown?'Un relevé d’exploitation (processus, base, transport ou sauvegarde) est indisponible ; les états inconnus ne prouvent pas un rétablissement.':'Toutes les collectes sont disponibles.','grace'=>0];
        return $conditions;
    }
}
