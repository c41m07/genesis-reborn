<?php

namespace App\Command;

use App\Service\Fleet\TransportRecovery;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:transports:recover', description: 'Diagnostiquer ou republier une arrivée de transport en retard.')]
final class TransportRecoveryCommand extends Command
{
    public function __construct(private readonly TransportRecovery $service, private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('id', null, InputOption::VALUE_REQUIRED, 'Flotte à examiner')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Empreinte du trajet prévisualisé')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Reprise manuelle ciblée')
            ->addOption('auto', null, InputOption::VALUE_NONE, 'Lot automatique plafonné')
            ->addOption('after-id', null, InputOption::VALUE_REQUIRED, 'Curseur', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $manual = $input->getOption('apply');
        $auto = $input->getOption('auto');
        $id = $input->getOption('id');
        $revision = $input->getOption('revision');
        $after = filter_var($input->getOption('after-id'), FILTER_VALIDATE_INT);
        if ($after === false || $after < 0 || ($id !== null && (!ctype_digit($id) || (int) $id < 1))
            || ($auto && ($manual || $id !== null)) || ($manual && (!$id || !$revision))
            || (!$manual && $revision !== null)) {
            $output->writeln('Utiliser --apply avec --id et --revision, ou --auto seul.');
            return self::INVALID;
        }
        $rows = $this->service->candidates($after, $id === null ? null : (int) $id);
        if (!$auto || !$rows) {
            return $this->process($rows, $manual, $auto, $revision, $output);
        }

        // Le lot cède immédiatement la place aux actions de jeu. Le délai normal de MariaDB
        // peut dépasser celui du moniteur et empêcher de transmettre le curseur suivant.
        $previous = (int) $this->db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $this->db->executeStatement('SET SESSION innodb_lock_wait_timeout = 0');
        try {
            return $this->process($rows, false, true, null, $output);
        } finally {
            $this->db->executeStatement('SET SESSION innodb_lock_wait_timeout = '.$previous);
        }
    }

    private function process(array $rows, bool $manual, bool $auto, ?string $revision, OutputInterface $output): int
    {
        $failed = $manual && !$rows;
        foreach ($rows as $row) {
            $proof = hash('sha256', 'fleet:'.$row['id'].':'.$row['dispatch_token']);
            if ($manual && !hash_equals($proof, $revision)) {
                $output->writeln('Révision périmée.');
                return self::FAILURE;
            }
            $status = trim($row['dispatch_token']) === '' ? 'missing_token' : ($row['pending'] ? 'pending' : 'preview');
            if ($auto || $manual) {
                try {
                    $status = $this->service->recover($row, $manual);
                } catch (\Doctrine\DBAL\Exception $exception) {
                    if (!$auto) {
                        throw $exception;
                    }
                    // Une erreur ferme l'EntityManager. Reprendre après cette ligne au prochain passage
                    // et la revoir après le tour complet, même si ce verrou reste indisponible.
                    $output->writeln('état=unavailable');
                    $output->writeln('cursor='.$row['id']);
                    return self::FAILURE;
                }
            }
            $failed = $failed || ($manual && $status !== 'queued');
            $output->writeln(sprintf('univers=%d flotte=%d %s UTC=%s reprises_avant=%d état=%s%s',
                $row['universe_id'], $row['id'], $row['status'], $row['arrival_at'], $row['recovery_attempts'], $status,
                $manual || $auto ? '' : ' revision='.$proof));
        }
        $output->writeln('cursor='.(count($rows) === 25 ? $rows[24]['id'] : 0));
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
