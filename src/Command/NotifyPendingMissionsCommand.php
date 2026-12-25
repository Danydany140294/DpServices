<?php

namespace App\Command;

use App\Entity\CleaningRequest;
use App\Repository\CleaningRequestRepository;
use App\Service\NotificationService;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * J41 : relance les salariés qui n'ont pas consulté une mission assignée
 * depuis plus de 6h. À exécuter via cron (ex: toutes les heures).
 */
#[AsCommand(
    name: 'app:notify-pending-missions',
    description: 'Relance les missions assignées non consultées depuis plus de 6h.',
)]
class NotifyPendingMissionsCommand extends Command
{
    private const HOURS_THRESHOLD = 6;

    public function __construct(
        private readonly CleaningRequestRepository $repo,
        private readonly NotificationService $notificationService,
        private readonly EntityManagerInterface $em,
        private readonly LocalTime $localTime,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $threshold = new \DateTime(sprintf('-%d hours', self::HOURS_THRESHOLD));

        // Jamais de relance (SMS payant) pour une mission annulée, terminée,
        // en attente de validation ou déjà passée, ni pour un agent désactivé.
        $candidates = $this->repo->createQueryBuilder('cr')
            ->join('cr.assignedCleaner', 'u')
            ->where('cr.openedAt IS NULL')
            ->andWhere('cr.assignedAt <= :threshold')
            ->andWhere('cr.reminderSentAt IS NULL')
            ->andWhere('cr.status = :validated')
            ->andWhere('cr.scheduledDate >= :today')
            ->andWhere('u.active = true')
            ->setParameter('threshold', $threshold)
            ->setParameter('validated', CleaningRequest::STATUS_VALIDATED)
            ->setParameter('today', $this->localTime->earliestTodayForQuery())
            ->getQuery()
            ->getResult();

        $count = 0;
        foreach ($candidates as $cleaningRequest) {
            // Lot 2 : « déjà passée » se juge à l'heure du logement (La Réunion a deux à trois heures d'avance).
            if ($this->localTime->isPastDayForProperty($cleaningRequest->getScheduledDate(), $cleaningRequest->getProperty())) {
                continue;
            }
            $this->notificationService->notifyMissionReminder(
                $cleaningRequest->getAssignedCleaner(),
                $cleaningRequest
            );

            $cleaningRequest->setReminderSentAt(new \DateTime());
            ++$count;
        }

        $this->em->flush();

        $io->success(sprintf('%d relance(s) envoyée(s).', $count));

        return Command::SUCCESS;
    }
}
