<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use App\Service\Operations\WorkerFailureDiagnostic;
use Psr\Log\{AbstractLogger, LoggerInterface};

final class FailureRetryLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $logger) {}

    /** Le listener Messenger reçoit l'exception et son texte brut, parfois une requête SQL. */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $type = WorkerFailureDiagnostic::knownType($context['class'] ?? '') ?? 'inconnu';
        $this->logger->log($level, 'Échec Messenger · {type} · relances {count} · {decision}', [
            'type' => $type, 'count' => (int) ($context['retryCount'] ?? 0),
            'decision' => isset($context['delay']) ? 'nouvelle tentative' : 'transfert vers failed',
        ]);
    }
}
