<?php

namespace App\Command;

use App\Service\Acquisition\DonneesProspects;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * SUITE B11 : conservation des prospects. Sans --appliquer : simple liste (simulation). Avec --appliquer : effacement,
 * seulement si une durée est réglée dans Paramètres (désactivée par défaut). Aucune tâche planifiée ne la lance.
 */
#[AsCommand(name: 'app:prospects:conservation', description: 'Prospects trop anciens : simulation, ou effacement avec --appliquer')]
class ProspectsConservationCommand extends Command
{
    public function __construct(private readonly DonneesProspects $donnees)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('appliquer', null, InputOption::VALUE_NONE, 'Effacer vraiment (sinon : simulation)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $mois = $this->donnees->dureeConservationMois();
        if (null === $mois) {
            $output->writeln('Conservation désactivée (Paramètres) : rien à faire.');

            return Command::SUCCESS;
        }
        $liste = $this->donnees->simulerConservation();
        $output->writeln(sprintf('%d prospect(s) sans échange depuis %d mois :', count($liste), $mois));
        foreach ($liste as $l) {
            $output->writeln(sprintf('- n° %d %s (%s, entré le %s)', $l['id'], $l['nom'], $l['statut'], $l['entre_le']));
        }
        if (!$input->getOption('appliquer')) {
            $output->writeln('Simulation : rien n\'est effacé. Ajoutez --appliquer pour effacer.');

            return Command::SUCCESS;
        }
        $output->writeln($this->donnees->appliquerConservation().' prospect(s) effacé(s) ou anonymisé(s).');

        return Command::SUCCESS;
    }
}
