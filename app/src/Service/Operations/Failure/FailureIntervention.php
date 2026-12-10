<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use App\Message\{AdventCaptureDue, FailureReceiptStamp, FleetArrived};
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class FailureIntervention
{
    public const REASONS = ['obsolete' => 'Tâche obsolète', 'duplicate' => 'Effet déjà constaté', 'cancelled' => 'Retrait décidé après vérification'];

    public function __construct(private Connection $db, private FailureInspection $inspection, private FailureCipher $cipher,
        private FailureLedger $ledger, #[Autowire(service: 'app.operations.async_retry_sender')] private SenderInterface $async) {}

    public function archive(int $id, int $actor, string $reason, bool $confirmed): string
    {
        // Une publication à l’issue inconnue peut déjà se trouver chez un
        // worker. Son verrou de session empêche le retrait pendant le handler.
        $lock = 'genesis_failed_retry_'.$id;
        if (!(int) $this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock])) {
            return $this->audit($id, $actor, 'archive', 'Traitement en cours');
        }
        try {
            return $this->db->transactional(function () use ($id, $actor, $reason, $confirmed): string {
                $row = $this->target($id, $actor);
                if (!$confirmed || !isset(self::REASONS[$reason]) || !in_array($row['status'], ['pending', 'publishing'], true)) {
                    return $this->audit($id, $actor, 'archive', 'Retrait refusé');
                }
                $this->db->update('failed_task', ['status' => 'archived', 'action_at' => $this->ledger->now(),
                    'archived_diagnosis' => $row['diagnosis'].' · '.$row['explanation'], 'token_hash' => null, 'sealed_message' => null], ['id' => $id]);
                return $this->audit($id, $actor, 'archive', 'Message archivé', self::REASONS[$reason]);
            });
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public function retry(int $id, int $actor, bool $resume = false): string
    {
        // Valider le reçu avant toute publication externe. Une coupure laisse
        // une publication à vérifier et ne rend jamais le bouton réutilisable.
        $claimed = $this->db->transactional(function () use ($id, $actor, $resume): bool {
            $row = $this->target($id, $actor);
            if ($row['status'] !== ($resume ? 'publishing' : 'pending') || $row['diagnosis'] !== 'Encore pertinent') {
                $this->audit($id, $actor, 'retry', 'Relance refusée');
                return false;
            }
            $this->db->update('failed_task', ['status' => 'publishing', 'action_at' => $this->ledger->now()], ['id' => $id]);
            $this->audit($id, $actor, 'retry', 'Publication réservée');
            return true;
        });
        if (!$claimed) {
            return 'Relance refusée';
        }
        return $this->db->transactional(function () use ($id, $actor, $resume): string {
            $row = $this->target($id, $actor);
            if ($row['status'] !== 'publishing' || $row['diagnosis'] !== 'Encore pertinent') {
                if (!$resume) {
                    $this->db->executeStatement("UPDATE failed_task SET status = 'pending' WHERE id = ? AND status = 'publishing'", [$id]);
                }
                return $this->audit($id, $actor, 'retry', 'État modifié avant publication');
            }
            $stored = $this->db->fetchAssociative('SELECT receipt, sealed_message FROM failed_task WHERE id = ?', [$id]);
            $message = unserialize($this->cipher->open($stored['sealed_message']), ['allowed_classes' => [FleetArrived::class, AdventCaptureDue::class]]);
            if (!$message instanceof FleetArrived && !$message instanceof AdventCaptureDue) {
                throw new \LogicException('Message incompatible avec le diagnostic.');
            }
            // Les deux familles admissibles sont routées sur async. Le worker
            // réutilise ses propres verrous et le contenu initial inchangé.
            try {
                $this->async->send(new Envelope($message, [new FailureReceiptStamp(FailureReceiptStamp::child($stored['receipt']), $id)]));
            } catch (\Throwable) {
                return $this->audit($id, $actor, 'retry', 'Publication à vérifier');
            }
            $this->db->update('failed_task', ['status' => 'queued', 'sealed_message' => null], ['id' => $id]);
            return $this->audit($id, $actor, 'retry', 'Remis en file');
        });
    }

    private function target(int $id, int $actor): array
    {
        $account = $this->db->fetchAssociative('SELECT roles, locked_at FROM player WHERE id = ? FOR UPDATE', [$actor]);
        if (!$account || $account['locked_at'] !== null || !in_array('ROLE_ADMIN', json_decode($account['roles'], true, flags: JSON_THROW_ON_ERROR), true)) {
            throw new AccessDeniedException();
        }
        return $this->inspection->locked($id) ?? throw new \OutOfBoundsException('Message introuvable.');
    }

    private function audit(int $id, int $actor, string $action, string $result, ?string $reason = null): string
    {
        $this->db->insert('admin_audit_log', ['actor_id' => $actor, 'action' => 'failed_'.$action, 'target_type' => 'failed_task',
            'target_id' => $id, 'created_at' => $this->ledger->now(),
            'details' => json_encode(array_filter(['result' => $result, 'reason' => $reason]), JSON_THROW_ON_ERROR)]);
        return $result;
    }
}
