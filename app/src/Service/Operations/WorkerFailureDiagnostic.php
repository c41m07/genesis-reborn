<?php

declare(strict_types=1);

namespace App\Service\Operations;

use App\Message;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final readonly class WorkerFailureDiagnostic
{
    private const WORKERS = ['async' => 'worker', 'combat_simulation' => 'simulation-worker'];

    private const TASKS = [
        Message\AdventCaptureDue::class => 'capture de l’Avent',
        Message\CombatEventDue::class => 'combat',
        Message\EmpireReconstructionDue::class => 'reconstruction d’empire',
        Message\FleetArrived::class => 'arrivée de flotte',
        Message\GuildAtelierManufacturingDue::class => 'fabrication en atelier de guilde',
        Message\GuildAtelierShipmentDue::class => 'livraison de l’atelier de guilde',
        Message\GuildDockOrderDue::class => 'commande du chantier de guilde',
        Message\GuildHallConstructionDue::class => 'construction du Hall de guilde',
        Message\GuildProjectRewardsDue::class => 'récompenses de projet de guilde',
        Message\MarketConvoyDue::class => 'convoi de la Bourse',
        Message\NativeNpcDue::class => 'progression PNJ',
        Message\NorthpolConvoyDue::class => 'convoi Northpol',
        Message\NorthpolRewardsDue::class => 'récompenses Northpol',
        Message\NorthpolWaveDue::class => 'vague Northpol',
        Message\OccupationDue::class => 'occupation',
        Message\PirateAttackDue::class => 'attaque pirate',
        Message\PirateConvoyDue::class => 'convoi pirate',
        Message\PirateReconnaissanceDue::class => 'reconnaissance pirate',
        Message\PirateSurvivorsDue::class => 'survivants pirates',
        Message\PlayerCombatSimulationDue::class => 'simulation de combat',
        Message\QueueItemFinished::class => 'fin de tâche en file',
        Message\UniverseClosureDue::class => 'fermeture d’univers',
        Message\VoraclysColonyDue::class => 'action de Voraclys sur une colonie',
        Message\VoraclysDue::class => 'événement Voraclys',
    ];

    private const CAUSES = [
        DeadlockException::class => 'interblocage en base de données',
        LockWaitTimeoutException::class => 'délai d’attente d’un verrou dépassé',
        UniqueConstraintViolationException::class => 'contrainte d’unicité en base de données',
        ConnectionException::class => 'erreur de connexion à la base de données',
        \Doctrine\DBAL\Exception\DriverException::class => 'erreur du serveur de base de données',
        \Doctrine\DBAL\Exception::class => 'erreur de base de données',
        \TypeError::class => 'type de donnée incompatible',
        \DomainException::class => 'condition métier refusée',
        \LogicException::class => 'erreur de logique applicative',
        \RuntimeException::class => 'erreur d’exécution',
    ];

    public static function taskClasses(): array
    {
        return array_keys(self::TASKS);
    }

    public static function knownType(string $class): ?string
    {
        return isset(self::TASKS[$class]) ? substr($class, strrpos($class, '\\') + 1) : null;
    }

    public static function knownCause(?string $class): ?string
    {
        return isset(self::CAUSES[$class]) ? $class : null;
    }

    public static function causeLabel(?string $class): ?string
    {
        return self::CAUSES[$class ?? ''] ?? null;
    }

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/run')] private string $directory,
        private ClockInterface $clock,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
    ) {
    }

    // Après la décision de retenter (+100) et le transfert vers failed (-100).
    #[AsEventListener(priority: -150)]
    public function record(WorkerMessageFailedEvent $event): void
    {
        $worker = self::WORKERS[$event->getReceiverName()] ?? null;
        if ($worker === null || $event->willRetry()) {
            return;
        }

        $envelope = $event->getEnvelope();
        $messageClass = $envelope->getMessage()::class;
        $error = $event->getThrowable();
        if ($error instanceof HandlerFailedException) {
            $error = $error->getPrevious();
        }
        $cause = null;
        foreach (array_keys(self::CAUSES) as $class) {
            if ($error instanceof $class) {
                $cause = $class;
                break;
            }
        }

        // Ne conserver que des codes connus, sans enveloppe, texte d’exception ni trace.
        $record = [
            'time' => $this->clock->now()->getTimestamp(),
            'task' => isset(self::TASKS[$messageClass]) ? $messageClass : null,
            'cause' => $cause,
            'retries' => RedeliveryStamp::getRetryCountFromEnvelope($envelope),
        ];
        try {
            $this->filesystem->dumpFile($this->path($worker), json_encode($record, JSON_THROW_ON_ERROR));
        } catch (IOExceptionInterface) {
            // Le diagnostic facultatif ne doit pas perturber le traitement de l’échec.
            $this->logger->warning('Écriture du diagnostic d’échec du worker impossible.');
        }
    }

    /** @return list<string> Dernier échec définitif observé par worker dans les 24 heures. */
    public function recent(): array
    {
        $now = $this->clock->now()->getTimestamp();
        $lines = [];
        foreach (self::WORKERS as $worker) {
            try {
                $record = json_decode($this->filesystem->readFile($this->path($worker)), true);
            } catch (IOExceptionInterface) {
                continue;
            }
            if (!is_array($record) || !is_int($record['time'] ?? null) || $record['time'] < $now - 86400 || $record['time'] > $now
                || !is_int($record['retries'] ?? null) || $record['retries'] < 0
                || !is_string($record['task'] ?? '') || !is_string($record['cause'] ?? '')) {
                continue;
            }
            $lines[] = sprintf('%s UTC — %s — %s — %s (relances : %d).',
                gmdate('Y-m-d H:i:s', $record['time']), $worker,
                self::TASKS[$record['task'] ?? ''] ?? 'traitement non identifié',
                self::CAUSES[$record['cause'] ?? ''] ?? 'cause non identifiée',
                $record['retries'],
            );
        }
        return $lines;
    }

    private function path(string $worker): string
    {
        return $this->directory.'/'.$worker.'.last-failure.json';
    }
}
