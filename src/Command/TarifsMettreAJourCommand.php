<?php

namespace App\Command;

use App\Service\Tarif\TarifMiseAJour;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Partie 3 (27/12/2026) : met une base EXISTANTE à la grille tarifaire de référence.
 * Sans option : montre seulement les changements (rien n'est écrit).
 * Avec --appliquer : montre les changements, demande l'accord, puis les enregistre en une fois.
 * Jamais de suppression : un tarif remplacé est désactivé ; un devis déjà fait ne change jamais.
 */
#[AsCommand(name: 'app:tarifs:mettre-a-jour', description: 'Montre les changements de la grille tarifaire, puis les applique seulement avec --appliquer et votre accord.')]
final class TarifsMettreAJourCommand extends Command
{
    public function __construct(private readonly TarifMiseAJour $miseAJour)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('appliquer', null, InputOption::VALUE_NONE, 'Enregistrer les changements après confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $plan = $this->miseAJour->plan();
        if ([] === $plan) {
            $io->success('La grille tarifaire et les prestations sont déjà à jour : rien à changer.');

            return Command::SUCCESS;
        }
        $io->title('Changements prévus');
        $io->table(['Action', 'Tarif ou prestation', 'Détail'], array_map(static fn (array $l) => [$l['action'], $l['quoi'], $l['detail']], $plan));
        $io->text(sprintf('%d changement(s). Les devis déjà faits ne changent pas. Aucun tarif n\'est supprimé.', \count($plan)));

        if (!$input->getOption('appliquer')) {
            $io->note('Simulation : rien n\'a été enregistré. Pour appliquer : php bin/console app:tarifs:mettre-a-jour --appliquer');

            return Command::SUCCESS;
        }
        if ($input->isInteractive() && !$io->confirm('Appliquer ces changements ?', false)) {
            $io->warning('Annulé : rien n\'a été enregistré.');

            return Command::SUCCESS;
        }
        $this->miseAJour->appliquer($plan);
        $io->success(sprintf('%d changement(s) enregistré(s).', \count($plan)));

        return Command::SUCCESS;
    }
}
