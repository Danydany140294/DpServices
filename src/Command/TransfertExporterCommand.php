<?php

namespace App\Command;

use App\Service\Transfert\Transfert;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Partie 4 B : export en deux temps, fichiers toujours hors du projet.
 *   1. --liste=C:\...\liste.csv : une ligne par propriétaire, logement et agent ; mettez « non » devant ce qui ne part pas.
 *   2. --depuis=C:\...\liste.csv --vers=C:\...\export-dossier : écrit transfert.json et les photos des logements.
 */
#[AsCommand(name: 'app:transfert:exporter', description: 'Exporte seulement les personnes, logements et réglages choisis, pour le nouveau site (deux étapes).')]
final class TransfertExporterCommand extends Command
{
    public function __construct(private readonly Transfert $transfert)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('liste', null, InputOption::VALUE_REQUIRED, 'Étape 1 : fichier CSV à créer (hors du projet)')
            ->addOption('depuis', null, InputOption::VALUE_REQUIRED, 'Étape 2 : la liste relue')
            ->addOption('vers', null, InputOption::VALUE_REQUIRED, 'Étape 2 : dossier d\'export à créer (hors du projet)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            if (null !== ($liste = $input->getOption('liste'))) {
                $n = $this->transfert->ecrireListe((string) $liste);
                $io->success(sprintf('%d ligne(s) écrites dans %s.', $n, $liste));
                $io->text(['Ouvrez ce fichier et mettez « non » dans la colonne « garder » devant chaque personne ou logement qui ne doit pas partir.',
                    'Puis : php bin/console app:transfert:exporter --depuis='.$liste.' --vers=DOSSIER_HORS_PROJET']);

                return Command::SUCCESS;
            }
            if (null === $input->getOption('depuis') || null === $input->getOption('vers')) {
                $io->error('Étape 1 : --liste=FICHIER.csv ; étape 2 : --depuis=FICHIER.csv --vers=DOSSIER.');

                return Command::INVALID;
            }
            $r = $this->transfert->exporter((string) $input->getOption('depuis'), (string) $input->getOption('vers'));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('Export écrit : %d personne(s), %d logement(s), %d photo(s). Aucun mot de passe, aucun code d\'accès.', $r['personnes'], $r['logements'], $r['photos']));
        if ($r['codes'] > 0) {
            $io->note(sprintf('%d logement(s) ont des codes d\'accès : ils ne sont pas exportés, il faudra les ressaisir sur le nouveau site.', $r['codes']));
        }
        $io->warning('Ce dossier contient des données personnelles : gardez-le hors du projet et effacez-le après l\'import.');

        return Command::SUCCESS;
    }
}
