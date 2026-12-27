<?php

namespace App\Command;

use App\Service\Checklist\ChecklistDefaut;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Partie 1 a : pose le modèle de checklist par défaut sur les prestations à planifier qui n'en ont pas.
 * Sans option : simulation (liste seulement). --appliquer : enregistre. Une checklist déjà écrite n'est
 * jamais remplacée ; les missions déjà validées gardent leur checklist (copiée à la validation).
 */
#[AsCommand(name: 'app:checklist:modele-par-defaut', description: 'Pose le modèle de checklist par défaut sur les prestations qui n\'en ont pas (simulation par défaut).')]
final class ChecklistModeleParDefautCommand extends Command
{
    public function __construct(private readonly ChecklistDefaut $defaut)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('appliquer', null, InputOption::VALUE_NONE, 'Enregistrer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $liste = $this->defaut->sansModele();
        if ([] === $liste) {
            $io->success('Toutes les prestations ont déjà une checklist : rien à changer.');

            return Command::SUCCESS;
        }
        $io->table(['Prestation sans checklist', 'Modèle posé'], array_map(fn ($s) => [$s->getName(), ChecklistDefaut::avecLinge($s->getName()) ? 'par défaut + linge (16 tâches)' : 'par défaut (14 tâches)'], $liste));
        if (!$input->getOption('appliquer')) {
            $io->note('Simulation : rien n\'a été enregistré. Pour appliquer : php bin/console app:checklist:modele-par-defaut --appliquer');

            return Command::SUCCESS;
        }
        $n = $this->defaut->appliquer($liste);
        $io->success(sprintf('%d prestation(s) mise(s) à jour. Les missions déjà validées gardent leur checklist.', $n));

        return Command::SUCCESS;
    }
}
