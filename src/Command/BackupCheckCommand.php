<?php

namespace App\Command;

use App\Entity\ScheduledTaskRun;
use App\Service\Monitoring\ScheduledTaskMonitor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Session 4, point B10 : chaque heure (conteneur cron du vrai site). Échoue si
 * la dernière sauvegarde RÉUSSIE a plus de MAX_AGE_HOURS heures (ou s'il n'y en a
 * aucune) : une alerte aux administrateurs par série d'échecs.
 */
#[AsCommand(name: 'app:backup:check', description: 'Alerte si la dernière sauvegarde réussie a plus de 26 h.')]
final class BackupCheckCommand extends Command
{
    public const MAX_AGE_HOURS = 26;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ScheduledTaskMonitor $monitor,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $last = $this->em->getRepository(ScheduledTaskRun::class)->findOneBy(
            ['command' => 'app:backup:record', 'status' => ScheduledTaskRun::STATUS_SUCCESS],
            ['id' => 'DESC'],
        );
        $limit = new \DateTimeImmutable(sprintf('-%d hours', self::MAX_AGE_HOURS));
        $at = $last?->getFinishedAt() ?? $last?->getStartedAt();
        if (null === $at) {
            $this->monitor->failureReason('app:backup:check', sprintf('Aucune sauvegarde réussie enregistrée (limite : %d h). Vérifier la crontab de l\'hôte (bin/ops/backup.sh).', self::MAX_AGE_HOURS));
            $output->writeln('Aucune sauvegarde réussie.');

            return Command::FAILURE;
        }
        $when = $at->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y à H:i');
        if ($at < $limit) {
            $this->monitor->failureReason('app:backup:check', sprintf('Dernière sauvegarde réussie le %s : plus de %d h. Vérifier la crontab de l\'hôte (bin/ops/backup.sh).', $when, self::MAX_AGE_HOURS));
            $output->writeln('Sauvegarde trop ancienne.');

            return Command::FAILURE;
        }
        $this->monitor->successMessage('app:backup:check', 'Dernière sauvegarde réussie le '.$when.'.');
        $output->writeln('Sauvegarde récente.');

        return Command::SUCCESS;
    }
}
