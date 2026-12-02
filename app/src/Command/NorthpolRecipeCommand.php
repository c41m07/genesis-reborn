<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\{NorthpolEdition, Player};
use App\Service\Northpol\{NorthpolAdministration, NorthpolPublication, NorthpolRecipe};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\When;

#[When(env: 'dev')]
#[AsCommand(name: 'app:northpol:recipe', description: 'Ouvrir une édition de recette Northpol sur une base locale dédiée.')]
final class NorthpolRecipeCommand extends Command
{
    public const DATABASE = 'genesis_northpol_recipe';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NorthpolAdministration $administration,
        private readonly NorthpolPublication $publication,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('admin', InputArgument::REQUIRED, 'Identifiant d’un administrateur de recette.');
        $this->addArgument('universe', InputArgument::REQUIRED, 'Identifiant de l’univers de recette.');
        $this->addArgument('system', InputArgument::REQUIRED, 'Identifiant du système de destination dans cet univers.');
        $this->addArgument('first-day', InputArgument::REQUIRED, 'Premier jour des vagues, date civile de Paris (AAAA-MM-JJ).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $db = $this->em->getConnection();
        if (($db->getParams()['dbname'] ?? null) !== self::DATABASE || $db->fetchOne('SELECT DATABASE()') !== self::DATABASE) {
            $output->writeln('<error>Recette refusée : utilisez uniquement la base MariaDB dédiée genesis_northpol_recipe.</error>');

            return self::FAILURE;
        }
        foreach (['admin', 'universe', 'system'] as $name) {
            if (filter_var($input->getArgument($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $output->writeln('<error>Les identifiants doivent être des entiers positifs.</error>');

                return self::INVALID;
            }
        }

        $actor = $this->em->find(Player::class, (int) $input->getArgument('admin'));
        if (!$actor instanceof Player) {
            $output->writeln('<error>Administrateur de recette introuvable.</error>');

            return self::FAILURE;
        }
        $universeId = (int) $input->getArgument('universe');
        $systemId = (int) $input->getArgument('system');

        try {
            $preview = $this->administration->preview($actor, $universeId, $systemId, (string) $input->getArgument('first-day'));
            $edition = $this->em->getRepository(NorthpolEdition::class)->findOneBy([
                'universe' => $universeId, 'startsAt' => $preview['schedule']->waves[1],
            ]);
            if ($edition?->publishedAt !== null && $edition->destinationSystem?->id !== $systemId) {
                throw new \DomainException('Une édition existe déjà à cette date dans un autre système.');
            }
            $edition = $edition?->publishedAt !== null ? $edition : $this->administration->saveDraft($actor, $preview);
            $published = $this->publication->publish($actor, $edition, NorthpolRecipe::plans(), NorthpolRecipe::packages());
        } catch (\DomainException $error) {
            $output->writeln('<error>'.$error->getMessage().'</error>');

            return self::FAILURE;
        }

        $output->writeln(($published ? 'Édition de recette ouverte : ' : 'Édition de recette déjà ouverte : ').'/evenements/northpol/'.$edition->id);
        $output->writeln('Compositions et cadeaux fictifs. Jouez depuis un compte membre de cet univers de test.');

        return self::SUCCESS;
    }
}
