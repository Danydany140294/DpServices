<?php

namespace App\Command;

use App\Service\Demo\DemoSite;
use App\Service\Transfert\Transfert;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Partie 4 B : import sur le nouveau site. Sans option : simulation (rien n'est écrit).
 * Avec --appliquer : tout ou rien, relançable sans doublon, refusé si la base a déjà des missions.
 * Aucun e-mail n'est envoyé : les liens d'activation partent quand l'admin le décide (Utilisateurs → Plus).
 */
#[AsCommand(name: 'app:transfert:importer', description: 'Importe un export (simulation, puis --appliquer) sur un site neuf.')]
final class TransfertImporterCommand extends Command
{
    public function __construct(private readonly Transfert $transfert, private readonly DemoSite $demo)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dossier', InputArgument::REQUIRED, 'Dossier écrit par app:transfert:exporter (hors du projet)')
            ->addOption('appliquer', null, InputOption::VALUE_NONE, 'Enregistrer après confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // Lot 11, partie 5 : jamais sur la base de démonstration (elle se remplace avec app:demo:reset).
        if ($this->demo->actif()) {
            $io->error(DemoSite::REFUS_COMMANDE);

            return Command::FAILURE;
        }
        $dossier = (string) $input->getArgument('dossier');
        try {
            $plan = $this->transfert->planImport($dossier);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->title('Import prévu');
        $io->table(['Action', 'Élément', 'Détail'], array_map(fn ($l) => [$l['action'], $l['quoi'], $l['detail']], $plan['lignes']));
        $this->recap($io, $plan);

        if (!$input->getOption('appliquer')) {
            $io->note('Simulation : rien n\'a été enregistré. Pour importer : php bin/console app:transfert:importer "'.$dossier.'" --appliquer');

            return Command::SUCCESS;
        }
        if ($input->isInteractive() && !$io->confirm('Importer maintenant ?', false)) {
            $io->warning('Annulé : rien n\'a été enregistré.');

            return Command::SUCCESS;
        }
        try {
            $r = $this->transfert->importer($dossier);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $io->error('Rien n\'a été importé : '.$e->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('Import terminé : %d élément(s) créé(s). Vérifiez le récapitulatif ci-dessus dans l\'application.', $r['crees']));
        $io->text('Liens d\'activation : envoyez-les quand vous le décidez, depuis Utilisateurs → Plus → « Renvoyer le lien d\'activation ».');

        return Command::SUCCESS;
    }

    /** @param array{recap: array<string, list<string>>, codes: list<string>} $plan */
    private function recap(SymfonyStyle $io, array $plan): void
    {
        $io->section('À vérifier : propriétaire → logements');
        foreach ($plan['recap'] as $owner => $logements) {
            $io->text($owner.' → '.([] === $logements ? 'aucun logement' : implode(', ', $logements)));
        }
        if ([] !== $plan['codes']) {
            $io->section('Codes d\'accès à ressaisir (jamais exportés)');
            $io->listing($plan['codes']);
        }
    }
}
