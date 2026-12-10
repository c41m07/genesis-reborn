<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Operations\Failure\LegacyFailureImport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:operations:failed-import', description: 'Simuler, sauvegarder, vérifier, importer ou restituer la file historique hors ligne.')]
final class FailedImportCommand extends Command
{
    public function __construct(private readonly LegacyFailureImport $import)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::OPTIONAL, 'simulate, backup, verify, apply ou rollback', 'simulate')
            ->addOption('backup', null, InputOption::VALUE_REQUIRED, 'Chemin absolu de la copie chiffrée');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $count = $this->import->run($input->getArgument('operation'), $input->getOption('backup'));
        } catch (\DomainException $error) {
            $output->writeln($error->getMessage());
            return Command::FAILURE;
        } catch (\Throwable) {
            $output->writeln('Opération interrompue. Vérifier la connexion, la clé et la copie avant reprise.');
            return Command::FAILURE;
        }
        $output->writeln(sprintf('Opération terminée pour %d message(s).', $count));
        return Command::SUCCESS;
    }
}
