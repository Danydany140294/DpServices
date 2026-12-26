<?php

namespace App\Command;

use App\Service\Vitrine\VitrineRetention;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Partie 5 : efface les demandes de la vitrine sans suite, 12 mois après le dernier échange.
 * Sans option : simulation (liste seulement). --appliquer : efface, seulement si l'option est activée
 * dans Paramètres (désactivée par défaut). Prévue pour une tâche planifiée quotidienne.
 */
#[AsCommand(name: 'app:vitrine:purger-demandes', description: 'Efface les demandes de la vitrine sans suite après 12 mois (simulation par défaut).')]
final class VitrinePurgerDemandesCommand extends Command
{
    public function __construct(private readonly VitrineRetention $retention)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('appliquer', null, InputOption::VALUE_NONE, 'Effacer (seulement si l\'option est activée dans Paramètres)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $liste = $this->retention->candidates();
        $io->text(sprintf('%d demande(s) de la vitrine sans suite depuis plus de %d mois.', \count($liste), VitrineRetention::MOIS));
        if ([] !== $liste) {
            $io->table(['N°', 'Demande', 'Dernier échange'], array_map(fn ($l) => [$l['id'], $l['nom'], $l['dernier']], $liste));
        }
        if (!$input->getOption('appliquer')) {
            $io->note('Simulation : rien n\'a été effacé.');

            return Command::SUCCESS;
        }
        if (!$this->retention->active()) {
            $io->warning('Option désactivée dans Paramètres (« Effacer les demandes de la vitrine sans suite ») : rien n\'a été effacé.');

            return Command::SUCCESS;
        }
        $n = $this->retention->effacer(array_column($liste, 'id'));
        $io->success(sprintf('%d demande(s) effacée(s).', $n));

        return Command::SUCCESS;
    }
}
