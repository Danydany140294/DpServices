<?php

namespace App\Command;

use App\Repository\LeadRepository;
use App\Entity\ProspectionSend;
use App\Service\Prospection\ProspectionSender;
use App\Service\ActivityLogService;
use App\Entity\LeadActivity;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:monthly-follow-up', description: 'Relance mensuelle automatique des prospects à relancer')]
class MonthlyFollowUpCommand extends Command
{
    public function __construct(
        private LeadRepository $leadRepo,
        private ProspectionSender $sender,
        private EntityManagerInterface $em,
        private ActivityLogService $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $leads = $this->leadRepo->findBy(['status' => 'TO_FOLLOW_UP']);

        $output->writeln(count($leads) . ' prospect(s) à relancer trouvé(s).');

        // Décision 5 : mêmes règles et même plafond quotidien que les envois manuels.
        $sent = 0;
        $blocked = 0;
        foreach ($leads as $lead) {
            if (!$lead->getEmail()) {
                continue;
            }
            if (0 === $this->sender->remainingToday(ProspectionSend::CHANNEL_EMAIL)) {
                $output->writeln('Plafond quotidien atteint : les relances restantes partiront un autre jour.');
                break;
            }

            $subject = 'DP Services — Toujours intéressé(e) ?';
            $body = "Bonjour,\n\nNous revenons vers vous concernant nos services de ménage Airbnb à " . $lead->getCity() . ".\n\nÊtes-vous toujours intéressé(e) par un devis ou souhaitez-vous qu'on échange à nouveau ?\n\nCordialement,\nL'équipe DP Services";

            $send = $this->sender->sendEmail($lead, $subject, $body, 'auto');
            if (!in_array($send->getStatus(), [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED], true)) {
                ++$blocked;
                $output->writeln(sprintf('%s : %s', $lead->getCompanyName(), $send->getReason()));
                continue;
            }
            $activity = new LeadActivity();
            $activity->setLead($lead);
            $activity->setType('EMAIL');
            $activity->setResult($send->getStatus());
            $activity->setNote('Relance mensuelle automatique');
            $this->em->persist($activity);
            ++$sent;
        }

        $this->em->flush();
        $this->logger->log('Relance mensuelle', $sent.' email(s) envoyé(s) ou simulé(s), '.$blocked.' non envoyé(s)');
        $output->writeln($sent.' email(s) de relance envoyé(s) ou simulé(s), '.$blocked.' non envoyé(s).');

        return Command::SUCCESS;
    }
}