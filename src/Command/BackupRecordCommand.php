<?php

namespace App\Command;

use App\Service\Monitoring\ScheduledTaskMonitor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Session 4, point B10 : appelée par bin/ops/backup.sh (hôte) à la fin de chaque
 * sauvegarde. Le résultat apparaît dans Diagnostic › Tâches planifiées ; un échec
 * alerte les administrateurs (suivi de ScheduledTaskMonitor).
 */
#[AsCommand(name: 'app:backup:record', description: 'Enregistre le résultat de la sauvegarde quotidienne (appelée par bin/ops/backup.sh).')]
final class BackupRecordCommand extends Command
{
    public function __construct(private readonly ScheduledTaskMonitor $monitor)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('status', InputArgument::REQUIRED, 'ok ou failed')
            ->addOption('detail', null, InputOption::VALUE_REQUIRED, 'Résumé court (tailles, copie externe, motif d\'échec)', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = (string) $input->getArgument('status');
        // Texte venu du script : une ligne, sans caractères de contrôle, court.
        $detail = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $input->getOption('detail'))), 0, 200);
        if ('ok' === $status) {
            $this->monitor->successMessage('app:backup:record', '' === $detail ? 'Sauvegarde réussie.' : 'Sauvegarde réussie : '.$detail);
            $output->writeln('Sauvegarde enregistrée.');

            return Command::SUCCESS;
        }
        $this->monitor->failureReason('app:backup:record', 'Sauvegarde en échec'.('' === $detail ? '' : ' : '.$detail));
        $output->writeln('Échec de sauvegarde enregistré.');

        return Command::FAILURE;
    }
}
