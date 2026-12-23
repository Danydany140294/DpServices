<?php

namespace App\Command;

use App\Entity\OwnerReportDispatch;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use App\Service\EmailService;
use App\Service\Report\OwnerMonthlyReport;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Session 4, point A1 : envoi automatique du rapport du mois précédent, le 1er du mois.
 *
 * - Ne fait rien tant que la case « Envoi automatique » des Paramètres n'est pas cochée (défaut).
 * - Un propriétaire sans ménage terminé ni annulé dans le mois ne reçoit rien.
 * - Un même rapport ne part jamais deux fois tout seul : la ligne (propriétaire, mois)
 *   est enregistrée AVANT l'envoi, sous contrainte d'unicité ; si l'envoi échoue, elle est
 *   retirée pour que le passage suivant réessaie.
 */
#[AsCommand(name: 'app:owner-reports:send-monthly', description: 'Envoie à chaque propriétaire le rapport du mois précédent (si activé dans Paramètres).')]
final class OwnerReportsSendCommand extends Command
{
    public function __construct(
        private readonly CompanySettingsProvider $company,
        private readonly UserRepository $users,
        private readonly OwnerMonthlyReport $reports,
        private readonly EmailService $mail,
        private readonly EntityManagerInterface $em,
        private readonly ManagerRegistry $doctrine,
        private readonly ActivityLogService $journal,
        private readonly \App\Service\Monitoring\ScheduledTaskMonitor $monitor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('month', null, InputOption::VALUE_REQUIRED, 'Mois « AAAA-MM » (par défaut : le mois précédent)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->company->get()->isMonthlyReportAutoSend()) {
            $io->note('Envoi automatique des rapports désactivé (Paramètres) : rien n\'est envoyé.');
            $this->monitor->notConfigured('app:owner-reports:send-monthly', 'Désactivé dans Paramètres');

            return Command::SUCCESS;
        }
        $month = (string) ($input->getOption('month') ?? OwnerMonthlyReport::previousPeriod());
        if (null === OwnerMonthlyReport::parsePeriod($month)) {
            $io->error('Mois invalide (attendu : AAAA-MM, pas dans le futur).');

            return Command::INVALID;
        }

        $sent = $skipped = $failed = 0;
        foreach ($this->users->findByRole('ROLE_OWNER') as $owner) {
            /** @var User $owner */
            if (!$owner->isActive() || !$owner->getEmail()) {
                continue;
            }
            $report = $this->reports->build($owner, $month);
            if ($report['empty']) {
                continue;
            }
            if (null !== $this->em->getRepository(OwnerReportDispatch::class)->findOneBy(['owner' => $owner, 'period' => $month])) {
                $io->text(sprintf('Déjà envoyé : %s %s (%s).', $owner->getFirstname(), $owner->getLastname(), $month));
                ++$skipped;
                continue;
            }
            $dispatch = new OwnerReportDispatch($owner, $month);
            try {
                $this->em->persist($dispatch);
                $this->em->flush();
            } catch (UniqueConstraintViolationException) {
                // Un autre passage l'a enregistré entre-temps : on ne l'envoie pas une seconde fois.
                $this->doctrine->resetManager();
                ++$skipped;
                $io->text('Déjà envoyé (passage simultané).');

                return Command::SUCCESS;
            }
            try {
                $this->mail->sendOwnerMonthlyReport((string) $owner->getEmail(), (string) $owner->getFirstname(), $report['label'], $this->reports->pdf($owner, $month), OwnerMonthlyReport::filename($month));
                ++$sent;
            } catch (\Throwable $e) {
                $this->em->remove($dispatch);
                $this->em->flush();
                ++$failed;
                $io->warning(sprintf('Échec pour l\'utilisateur n° %d : %s', (int) $owner->getId(), $e::class));
            }
        }
        if ($sent > 0) {
            $this->journal->log('Rapports mensuels envoyés automatiquement', sprintf('%s : %d envoyé(s)', OwnerMonthlyReport::label($month), $sent));
        }
        $io->success(sprintf('%s : %d rapport(s) envoyé(s), %d déjà envoyé(s), %d en échec.', OwnerMonthlyReport::label($month), $sent, $skipped, $failed));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
