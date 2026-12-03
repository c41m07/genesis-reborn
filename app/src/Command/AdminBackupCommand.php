<?php

namespace App\Command;

use App\Service\Admin\AdminDatabaseBackup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:backup:panel', description: 'Transmettre les demandes et résultats de sauvegarde du panneau.')]
final class AdminBackupCommand extends Command
{
    public function __construct(private AdminDatabaseBackup $backups)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'poll, ok ou failed')
            ->addArgument('token', InputArgument::OPTIONAL);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getArgument('action');
        if ($action === 'poll') {
            $output->writeln($this->backups->poll() ?? 'idle');
        } elseif (in_array($action, ['ok', 'failed'], true)) {
            $this->backups->finish((string) $input->getArgument('token'), $action === 'ok');
        } else {
            return Command::INVALID;
        }
        return Command::SUCCESS;
    }
}
