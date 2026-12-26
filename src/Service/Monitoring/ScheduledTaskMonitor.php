<?php

namespace App\Service\Monitoring;

use App\Entity\Notification;
use App\Entity\ScheduledTaskRun;
use App\Repository\ScheduledTaskRunRepository;
use App\Service\AppMode;
use App\Service\Google\GoogleAuthState;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Point E30 : suivi des tâches planifiées.
 *
 * Pour chaque tâche de TASKS : dernière exécution, résultat, durée (heure de Paris).
 * Deux exécutions de la même tâche ne se chevauchent jamais (verrou PostgreSQL
 * partagé par tous les conteneurs) : la seconde est notée « ignorée » et ne fait rien.
 * Alerte aux administrateurs : UNE par série d'échecs (après ALERT_AFTER échecs
 * consécutifs), jamais une par passage ; motif court, sans secret.
 */
final class ScheduledTaskMonitor
{
    /**
     * commande => [libellé, intervalle prévu en minutes (null = pas planifiée par défaut), échecs consécutifs avant alerte].
     *
     * @var array<string, array{0: string, 1: ?int, 2: int}>
     */
    public const TASKS = [
        'app:sync-google-pull' => ['Synchronisation Google Agenda', 15, 3],
        'app:google-watch' => ['Renouvellement du webhook Google', 1440, 1],
        'app:notify-pending-missions' => ['Relance des missions en attente', 1440, 1],
        'app:sync-log-purge' => ['Purge des journaux', 10080, 1],
        'app:monthly-follow-up' => ['Relance mensuelle des prospects', null, 1],
        // Session 4, point A1 : le 1er du mois ; ne fait rien tant que l'option est décochée.
        'app:owner-reports:send-monthly' => ['Rapports mensuels des propriétaires', 44640, 1],
        // Session 4, point A2 : chaque matin ; ne fait rien tant que l'option est décochée.
        'app:quote-reminders:send' => ['Relances des devis', 1440, 2],
        'app:demo:reset' => ['Remise à zéro de la démo', 360, 1],
        // LOT 3 : chaque nuit ; ne fait rien tant que l'option est décochée dans Paramètres.
        'app:mission-photos:purge' => ['Effacement des photos de fin (90 jours)', 1440, 1],
        // Session 4, point B10 : la sauvegarde tourne sur l'hôte (bin/ops/backup.sh), qui
        // signale ici son résultat ; le contrôle horaire alerte au-delà de 26 h.
        'app:backup:record' => ['Sauvegarde quotidienne (hôte)', 1440, 1],
        'app:backup:check' => ['Contrôle de la sauvegarde (moins de 26 h)', 60, 1],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ScheduledTaskRunRepository $runs,
        private readonly NotificationService $notifications,
        private readonly GoogleAuthState $googleAuth,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
        private readonly AppMode $appMode,
    ) {
    }

    /** @var array<string, string> commande => raison (session 4, point B6) */
    private array $notConfigured = [];

    /** À appeler par une commande dont la fonction n'est pas configurée ou est désactivée : fin propre, sans alerte. */
    public function notConfigured(string $command, string $reason): void
    {
        $this->notConfigured[$command] = mb_substr($reason, 0, 255);
    }

    /** @var array<string, string> commande => motif d'échec lisible (session 4, point B10) */
    private array $failureReasons = [];

    /** @var array<string, string> commande => message d'une exécution réussie (session 4, point B10) */
    private array $successMessages = [];

    /** Motif affiché et envoyé dans l'alerte si la commande se termine en échec (au lieu de « Code de sortie 1 »). */
    public function failureReason(string $command, string $reason): void
    {
        $this->failureReasons[$command] = mb_substr($reason, 0, 255);
    }

    public function successMessage(string $command, string $message): void
    {
        $this->successMessages[$command] = mb_substr($message, 0, 255);
    }

    public static function isMonitored(string $command): bool
    {
        return isset(self::TASKS[$command]);
    }

    /** Démarre le suivi ; null si une exécution de la même tâche tourne encore. */
    public function start(string $command): ?ScheduledTaskRun
    {
        $now = new \DateTimeImmutable();
        if (!$this->lock($command)) {
            $skipped = new ScheduledTaskRun($command, $now, ScheduledTaskRun::STATUS_SKIPPED);
            $skipped->finish(ScheduledTaskRun::STATUS_SKIPPED, 0, 0, 'Exécution précédente encore en cours : passage ignoré.', $now);
            $this->em->persist($skipped);
            $this->em->flush();

            return null;
        }
        $run = new ScheduledTaskRun($command, $now);
        $this->em->persist($run);
        $this->em->flush();

        return $run;
    }

    public function finish(ScheduledTaskRun $run, int $exitCode, int $durationMs, ?\Throwable $error = null): void
    {
        $status = 0 === $exitCode && null === $error ? ScheduledTaskRun::STATUS_SUCCESS : ScheduledTaskRun::STATUS_FAILURE;
        $message = match (true) {
            null !== $error => 'Erreur '.(new \ReflectionClass($error))->getShortName(),
            0 !== $exitCode => 'Code de sortie '.$exitCode,
            default => null,
        };
        $failureReason = $this->failureReasons[$run->getCommand()] ?? null;
        $successMessage = $this->successMessages[$run->getCommand()] ?? null;
        unset($this->failureReasons[$run->getCommand()], $this->successMessages[$run->getCommand()]);
        if (null !== $failureReason && ScheduledTaskRun::STATUS_FAILURE === $status && null === $error) {
            $message = $failureReason;
        }
        if (null !== $successMessage && ScheduledTaskRun::STATUS_SUCCESS === $status) {
            $message = $successMessage;
        }
        $reason = $this->notConfigured[$run->getCommand()] ?? null;
        unset($this->notConfigured[$run->getCommand()]);
        if (null !== $reason && ScheduledTaskRun::STATUS_SUCCESS === $status) {
            $status = ScheduledTaskRun::STATUS_NOT_CONFIGURED;
            $message = $reason;
        }
        try {
            if ($this->em->isOpen()) {
                $run->finish($status, $exitCode, $durationMs, $message, new \DateTimeImmutable());
                $this->em->flush();
            } else {
                // Gestionnaire fermé par une erreur de base : écriture directe.
                $this->em->getConnection()->update('scheduled_task_run', [
                    'status' => $status, 'exit_code' => $exitCode, 'duration_ms' => $durationMs,
                    'message' => $message, 'finished_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                ], ['id' => $run->getId()]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('ScheduledTaskMonitor: fin d\'exécution non enregistrée', ['command' => $run->getCommand(), 'exception' => $e::class]);
        } finally {
            $this->unlock($run->getCommand());
        }

        if (ScheduledTaskRun::STATUS_FAILURE === $status) {
            $this->alertIfNeeded($run->getCommand());
        }
    }

    private function alertIfNeeded(string $command): void
    {
        if (!$this->em->isOpen()) {
            return;
        }
        try {
            $streak = $this->runs->findCurrentFailureStreak($command);
            $threshold = self::TASKS[$command][2] ?? 1;
            if (count($streak) < $threshold) {
                return;
            }
            foreach ($streak as $failed) {
                if ($failed->isAlerted()) {
                    return; // déjà signalé pour cette série
                }
            }
            if ('app:sync-google-pull' === $command && $this->googleAuth->isRevoked()) {
                return; // déjà signalé par GoogleAuthState (connexion Google à refaire)
            }
            $last = $streak[0];
            $this->notifications->notifyAdmins(
                Notification::TYPE_TASK_FAILED,
                sprintf('Tâche planifiée en échec : « %s » (%d échec(s) de suite, dernier le %s, %s).', self::TASKS[$command][0], count($streak), $last->getStartedAt()->format('d/m/Y à H:i'), $last->getMessage() ?? 'motif inconnu'),
                $this->urls->generate('app_sync_status'),
            );
            $last->markAlerted();
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->logger->error('ScheduledTaskMonitor: alerte non envoyée', ['command' => $command, 'exception' => $e::class]);
        }
    }

    /**
     * État de chaque tâche pour l'écran de diagnostic.
     *
     * @return list<array{command: string, label: string, last: ?ScheduledTaskRun, lastFinished: ?ScheduledTaskRun, failures: int, late: bool, scheduled: bool}>
     */
    public function overview(): array
    {
        $now = new \DateTimeImmutable();
        $rows = [];
        foreach ($this->commandsForThisInstall() as $command) {
            [$label, $every] = self::TASKS[$command];
            $last = $this->runs->findLast($command);
            $late = null !== $every && (null === $last || $last->getStartedAt() < $now->modify(sprintf('-%d minutes', 2 * $every + 5)));
            $rows[] = [
                'command' => $command,
                'label' => $label,
                'last' => $last,
                'lastFinished' => $this->runs->findLastFinished($command),
                'failures' => count($this->runs->findCurrentFailureStreak($command)),
                'late' => $late,
                'scheduled' => null !== $every,
            ];
        }

        return $rows;
    }

    /** Tâches prévues par la crontab de CETTE installation (docker/prod/crontab ou crontab.demo). */
    public const DEMO_ONLY = ['app:demo:reset'];

    /** @return list<string> */
    private function commandsForThisInstall(): array
    {
        $demo = $this->appMode->isDemo();

        return array_values(array_filter(array_keys(self::TASKS), fn (string $c) => $demo === in_array($c, self::DEMO_ONLY, true)));
    }

    /** Nombre de tâches dont la série d'échecs en cours a donné lieu à une alerte. */
    public function countFailing(): int
    {
        $n = 0;
        foreach (array_keys(self::TASKS) as $command) {
            $streak = $this->runs->findCurrentFailureStreak($command);
            if (count($streak) >= self::TASKS[$command][2]) {
                ++$n;
            }
        }

        return $n;
    }

    private function lock(string $command): bool
    {
        try {
            return (bool) $this->em->getConnection()->fetchOne('SELECT pg_try_advisory_lock(?)', [self::lockKey($command)]);
        } catch (\Throwable) {
            return true;
        }
    }

    private function unlock(string $command): void
    {
        try {
            $this->em->getConnection()->fetchOne('SELECT pg_advisory_unlock(?)', [self::lockKey($command)]);
        } catch (\Throwable) {
        }
    }

    public static function lockKey(string $command): int
    {
        return crc32('dp-task:'.$command);
    }
}
