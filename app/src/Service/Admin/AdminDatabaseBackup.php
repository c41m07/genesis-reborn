<?php

namespace App\Service\Admin;

use App\Entity\{AdminAuditLog, Player};
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

final class AdminDatabaseBackup
{
    private const ACTION = 'database_backup_requested';
    private const MAX_POLL_AGE = 180;

    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        #[Autowire('%kernel.project_dir%/var/operations/admin-backup.json')] private string $stateFile,
    ) {}

    public function overview(): array
    {
        $state = $this->readState();
        $available = $this->isRecent($state) && !$state['running'];
        $pending = $state['token'] !== null && $this->hasRequest($state['token']);

        return [
            'available' => $available && !$pending,
            'recent' => $this->isRecent($state),
            'pending' => $pending && !$state['running'],
            'running' => $state['running'],
            'token' => $state['token'],
            'result' => $state['result'],
            'finished' => $state['finished'],
            'lastSuccess' => $state['lastSuccess'],
        ];
    }

    public function request(Player $actor, string $token): bool
    {
        if (!is_file($this->stateFile)) {
            return false;
        }
        return $this->withRequestLock(function () use ($actor, $token): bool {
            $view = $this->overview();
            if (!$view['available'] || !hash_equals($view['token'], $token)) {
                return false;
            }

            // La contrainte unique du journal réunit deux clics ou deux administrateurs sur une seule demande.
            $entry = new AdminAuditLog();
            $entry->actor = $actor;
            $entry->action = self::ACTION;
            $entry->operationKey = $token;
            $entry->targetType = 'database';
            $entry->targetId = 0;
            $entry->createdAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $this->em->persist($entry);
            try {
                $this->em->flush();
            } catch (UniqueConstraintViolationException) {
                return false;
            }
            return true;
        });
    }

    /** Appelé par le seul job hôte, sous son verrou conservé jusqu’au résultat du dump. */
    public function poll(): ?string
    {
        return $this->withRequestLock(function (): ?string {
            $state = $this->readState();
            $now = $this->clock->now()->getTimestamp();
            $recent = $this->isRecent($state);
            $pending = $state['token'] !== null && !$state['running'] && $this->hasRequest($state['token']);
            if (!$recent && $pending) {
                $state['result'] = 'expired';
                $state['finished'] = $now;
            }
            if ($state['running']) {
                // Le verrou a été libéré pendant une tentative. Son résultat est inconnu, sans relance implicite.
                $state['result'] = 'unknown';
                $state['finished'] = $now;
            }
            $claimed = $recent && $pending;
            if (!$recent || $state['running']) {
                $state['token'] = bin2hex(random_bytes(16));
            }
            $state['running'] = $claimed;
            $state['heartbeat'] = $now;
            $this->save($state);
            return $claimed ? $state['token'] : null;
        });
    }

    public function finish(string $token, bool $success): void
    {
        $state = $this->readState();
        if (!$state['running'] || !hash_equals($state['token'], $token)) {
            throw new \LogicException('La demande de sauvegarde a déjà changé.');
        }
        $now = $this->clock->now()->getTimestamp();
        $state['running'] = false;
        $state['heartbeat'] = $now;
        $state['finished'] = $now;
        $state['result'] = $success ? 'ok' : 'failed';
        if ($success) {
            $state['lastSuccess'] = $now;
        }
        $state['token'] = bin2hex(random_bytes(16));
        $this->save($state);
    }

    /** Le passage hôte ne peut pas faire expirer un ticket entre sa validation et son inscription au journal. */
    private function withRequestLock(callable $operation): mixed
    {
        (new Filesystem())->mkdir(dirname($this->stateFile), 0700);
        $lock = fopen($this->stateFile.'.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Verrou de sauvegarde inaccessible.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Impossible de verrouiller la demande de sauvegarde.');
            }
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    private function hasRequest(string $token): bool
    {
        return $this->em->getRepository(AdminAuditLog::class)->count([
            'action' => self::ACTION,
            'operationKey' => $token,
        ]) > 0;
    }

    private function isRecent(array $state): bool
    {
        $age = $this->clock->now()->getTimestamp() - $state['heartbeat'];
        return $state['token'] !== null && $age >= 0 && $age <= self::MAX_POLL_AGE;
    }

    private function readState(): array
    {
        if (!is_file($this->stateFile)) {
            return ['heartbeat' => 0, 'running' => false, 'token' => null, 'result' => null, 'finished' => null, 'lastSuccess' => null];
        }
        return json_decode(file_get_contents($this->stateFile), true, flags: JSON_THROW_ON_ERROR);
    }

    private function save(array $state): void
    {
        // Remplacement atomique : le panneau peut lire pendant le passage du job hôte.
        (new Filesystem())->dumpFile($this->stateFile, json_encode($state, JSON_THROW_ON_ERROR));
    }
}
