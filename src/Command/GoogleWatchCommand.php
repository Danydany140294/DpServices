<?php

namespace App\Command;

use App\Entity\GoogleWatchChannel;
use App\Repository\GoogleWatchChannelRepository;
use App\Service\AppMode;
use App\Service\Google\CalendarGatewayInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Enregistre ou renouvelle le canal de notification Google (décision 6).
 *
 * Cron conseillé : une fois par jour. Sans --force, ne fait rien tant que le
 * canal actif expire dans plus de 48 h. Refuse de tourner en démo.
 */
#[AsCommand(name: 'app:google-watch', description: 'Enregistre ou renouvelle le canal webhook Google Agenda.')]
class GoogleWatchCommand extends Command
{
    public function __construct(
        private readonly CalendarGatewayInterface $calendar,
        private readonly GoogleWatchChannelRepository $channels,
        private readonly EntityManagerInterface $em,
        private readonly AppMode $appMode,
        private readonly \App\Service\Google\GoogleConfiguration $google,
        private readonly \App\Service\Monitoring\ScheduledTaskMonitor $monitor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Renouvelle même si le canal actif est encore valable');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->appMode->isDemo()) {
            $io->warning('Mode démo : le webhook Google est désactivé, aucun canal n\'est enregistré.');

            return Command::SUCCESS;
        }
        // Session 4, point B6 : non configuré = fin propre, état « non configurée », aucune alerte.
        if (null !== ($reason = $this->google->webhookNotConfiguredReason())) {
            $this->monitor->notConfigured('app:google-watch', $reason);
            $io->note($reason);

            return Command::SUCCESS;
        }
        if (strlen($this->google->webhookToken()) < 32) {
            $io->error('GOOGLE_WEBHOOK_CHANNEL_TOKEN doit contenir au moins 32 caractères aléatoires.');

            return Command::FAILURE;
        }
        $url = $this->google->webhookUrl();
        if (!str_starts_with($url, 'https://')) {
            $io->error('GOOGLE_WEBHOOK_URL doit être une adresse https publique (ex. https://dpservicessud.fr/webhook/google-calendar).');

            return Command::FAILURE;
        }

        $current = $this->channels->findCurrent();
        if (null !== $current && !$input->getOption('force') && $current->getExpiresAt() > new \DateTimeImmutable('+48 hours')) {
            $io->success(sprintf('Canal actif valable jusqu\'au %s : rien à faire.', $current->getExpiresAt()->format('d/m/Y H:i')));

            return Command::SUCCESS;
        }

        $channelId = bin2hex(random_bytes(16));
        try {
            $result = $this->calendar->watch($channelId, $this->google->webhookToken(), $url);
        } catch (\Throwable $e) {
            $io->error('Enregistrement du canal refusé par Google : '.$e->getMessage());

            return Command::FAILURE;
        }

        $expiresAt = isset($result['expiration']) && '' !== (string) $result['expiration']
            ? (new \DateTimeImmutable())->setTimestamp(intdiv((int) $result['expiration'], 1000))
            : new \DateTimeImmutable('+7 days');
        $channel = new GoogleWatchChannel($channelId, (string) ($result['resourceId'] ?? ''), $expiresAt);
        $this->em->persist($channel);

        // Les anciens canaux sont arrêtés (au mieux) et désactivés.
        foreach ($this->channels->findActive() as $old) {
            if ($old === $channel) {
                continue;
            }
            try {
                $this->calendar->stopChannel($old->getChannelId(), $old->getResourceId());
            } catch (\Throwable) {
                // Le canal expirera de lui-même.
            }
            $old->deactivate();
        }
        $this->em->flush();

        $io->success(sprintf('Canal %s enregistré, valable jusqu\'au %s.', $channelId, $expiresAt->format('d/m/Y H:i')));

        return Command::SUCCESS;
    }
}
