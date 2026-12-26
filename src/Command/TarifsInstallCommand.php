<?php

namespace App\Command;

use App\Entity\TarifPrestation;
use App\Service\Tarif\TarifCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Session 4, point B8 : installe la grille tarifaire de référence sur un site
 * neuf (les fixtures n'existent pas en production et aucun écran ne gère les tarifs).
 * Ne fait RIEN si au moins un tarif existe déjà : jamais d'écrasement.
 */
#[AsCommand(name: 'app:tarifs:install', description: 'Installe la grille tarifaire de référence si aucun tarif n\'existe (jamais d\'écrasement).')]
final class TarifsInstallCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $existing = $this->em->getRepository(TarifPrestation::class)->count([]);
        if ($existing > 0) {
            $io->note(sprintf('%d tarif(s) déjà présent(s) : rien n\'est modifié.', $existing));

            return Command::SUCCESS;
        }
        foreach (TarifCatalog::entities() as $t) {
            $this->em->persist($t);
        }
        $this->em->flush();
        $io->success(sprintf('%d tarifs installés. Prestations à planifier et durées : php bin/console app:tarifs:mettre-a-jour', count(TarifCatalog::ITEMS)));

        return Command::SUCCESS;
    }
}
