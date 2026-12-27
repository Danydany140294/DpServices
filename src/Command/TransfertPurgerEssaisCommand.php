<?php

namespace App\Command;

use App\Service\Demo\DemoSite;
use App\Service\Transfert\PurgeEssais;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Partie 4 B : efface les essais (missions, prospects, devis, notifications, journaux) avant l'ouverture.
 * Sans option : simulation (compte seulement). Avec --appliquer : sauvegarde récente obligatoire, confirmation.
 * Ne touche jamais aux personnes, logements, réglages ni à la liste d'opposition.
 */
#[AsCommand(name: 'app:transfert:purger-essais', description: 'Efface les essais avant l\'ouverture (simulation, puis --appliquer avec une sauvegarde).')]
final class TransfertPurgerEssaisCommand extends Command
{
    public function __construct(private readonly PurgeEssais $purge, private readonly DemoSite $demo)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('appliquer', null, InputOption::VALUE_NONE, 'Effacer après confirmation')
            ->addOption('sauvegarde', null, InputOption::VALUE_REQUIRED, 'Fichier de sauvegarde (pg_dump) de moins de 24 h, hors du projet');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // Lot 11, partie 5 : jamais sur la base de démonstration (elle se remplace avec app:demo:reset).
        if ($this->demo->actif()) {
            $io->error(DemoSite::REFUS_COMMANDE);

            return Command::FAILURE;
        }
        $comptes = $this->purge->compter();
        $io->title('Essais à effacer');
        $io->table(['Élément', 'Nombre'], array_map(fn ($k, $v) => [$k, $v], array_keys($comptes), $comptes));
        $io->text('Gardés : personnes, logements et leurs photos, réglages, secteurs, prestations, tarifs, vitrine, liste d\'opposition.');
        if (!$input->getOption('appliquer')) {
            $io->note('Simulation : rien n\'a été effacé.');

            return Command::SUCCESS;
        }
        try {
            $sauvegarde = $this->purge->verifierSauvegarde($input->getOption('sauvegarde'));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->text('Sauvegarde vérifiée : '.$sauvegarde);
        if ($input->isInteractive() && !$io->confirm('Effacer définitivement ces essais ?', false)) {
            $io->warning('Annulé : rien n\'a été effacé.');

            return Command::SUCCESS;
        }
        $this->purge->effacer();
        $io->success('Essais effacés. Personnes, logements et réglages inchangés.');

        return Command::SUCCESS;
    }
}
