<?php

namespace App\Command;

use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Prospection\QuoteReminderService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Session 4, point A2 : relances des devis sans réponse (désactivées par défaut dans Paramètres). */
#[AsCommand(name: 'app:quote-reminders:send', description: 'Relance par e-mail les devis envoyés sans réponse (si activé dans Paramètres).')]
final class QuoteRemindersSendCommand extends Command
{
    public function __construct(
        private readonly CompanySettingsProvider $company,
        private readonly QuoteReminderService $reminders,
        private readonly ActivityLogService $journal,
        private readonly \App\Service\Monitoring\ScheduledTaskMonitor $monitor,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->company->get()->isQuoteReminderEnabled()) {
            $io->note('Relances automatiques des devis désactivées (Paramètres) : rien n\'est envoyé.');
            $this->monitor->notConfigured('app:quote-reminders:send', 'Désactivé dans Paramètres');

            return Command::SUCCESS;
        }
        $now = new \DateTimeImmutable();
        $counts = array_fill_keys([QuoteReminderService::OUTCOME_SENT, QuoteReminderService::OUTCOME_STOPPED, QuoteReminderService::OUTCOME_MANUAL, QuoteReminderService::OUTCOME_POSTPONED, QuoteReminderService::OUTCOME_NOT_DUE], 0);
        foreach ($this->reminders->candidates() as $devis) {
            ++$counts[$this->reminders->process($devis, $now)];
        }
        if ($counts[QuoteReminderService::OUTCOME_SENT] + $counts[QuoteReminderService::OUTCOME_MANUAL] + $counts[QuoteReminderService::OUTCOME_STOPPED] > 0) {
            $this->journal->log('Relances de devis', sprintf('%d relance(s) envoyée(s), %d à faire à la main, %d arrêtée(s), %d reportée(s)',
                $counts[QuoteReminderService::OUTCOME_SENT], $counts[QuoteReminderService::OUTCOME_MANUAL], $counts[QuoteReminderService::OUTCOME_STOPPED], $counts[QuoteReminderService::OUTCOME_POSTPONED]));
        }
        $io->success(sprintf('%d relance(s) envoyée(s) ou simulée(s), %d à faire à la main (« À relancer »), %d arrêtée(s), %d reportée(s) (plafond ou échec).',
            $counts[QuoteReminderService::OUTCOME_SENT], $counts[QuoteReminderService::OUTCOME_MANUAL], $counts[QuoteReminderService::OUTCOME_STOPPED], $counts[QuoteReminderService::OUTCOME_POSTPONED]));

        return Command::SUCCESS;
    }
}
