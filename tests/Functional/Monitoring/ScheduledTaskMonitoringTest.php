<?php

namespace App\Tests\Functional\Monitoring;

use App\Entity\CleaningService;
use App\Entity\Notification;
use App\Entity\ScheduledTaskRun;
use App\Entity\User;
use App\Service\Google\GoogleAuthRevokedException;
use App\Service\GoogleSyncService;
use App\Service\Monitoring\ScheduledTaskMonitor;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Point E30 : suivi des tâches planifiées et alertes sans avalanche. */
final class ScheduledTaskMonitoringTest extends AppWebTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('ROLE_ADMIN');
    }

    public function testEachRunIsRecordedWithResultAndDuration(): void
    {
        self::assertSame(0, $this->runTask('app:sync-log-purge'));
        $run = $this->last('app:sync-log-purge');
        self::assertSame(ScheduledTaskRun::STATUS_SUCCESS, $run->getStatus());
        self::assertNotNull($run->getDurationMs());
        self::assertNotNull($run->getFinishedAt());
        self::assertSame('Europe/Paris', date_default_timezone_get());
        self::assertEqualsWithDelta(time(), $run->getStartedAt()->getTimestamp(), 120, 'heure locale cohérente');
    }

    public function testFrequentTaskAlertsOnceAfterThreeFailuresInARow(): void
    {
        $this->defaultService();
        $this->calendar()->failListingWith(new \RuntimeException('cURL error 28: timeout'));
        for ($i = 1; $i <= 2; ++$i) {
            self::assertSame(1, $this->runTask('app:sync-google-pull'));
        }
        self::assertSame(0, $this->alerts(Notification::TYPE_TASK_FAILED), 'pas d\'alerte pour un incident passager');
        $this->runTask('app:sync-google-pull');
        $this->runTask('app:sync-google-pull');
        $this->runTask('app:sync-google-pull');
        self::assertSame(1, $this->alerts(Notification::TYPE_TASK_FAILED), 'une seule alerte pour la série');
        $message = $this->em->getRepository(Notification::class)->findOneBy(['type' => Notification::TYPE_TASK_FAILED])->getMessage();
        self::assertStringContainsString('Synchronisation Google Agenda', $message);
        self::assertStringNotContainsString('cURL', $message, 'motif court, pas le message brut');

        // Reprise, puis nouvelle série : nouvelle alerte.
        $this->calendar()->failListingWith(null);
        self::assertSame(0, $this->runTask('app:sync-google-pull'));
        $this->calendar()->failListingWith(new \RuntimeException('500'));
        for ($i = 0; $i < 3; ++$i) {
            $this->runTask('app:sync-google-pull');
        }
        self::assertSame(2, $this->alerts(Notification::TYPE_TASK_FAILED));
    }

    public function testDailyTaskAlertsOnFirstFailureOnly(): void
    {
        $this->calendar()->failWritesWith(new \RuntimeException('Google indisponible'));
        self::assertSame(1, $this->runTask('app:google-watch'));
        self::assertSame(1, $this->runTask('app:google-watch'));
        self::assertSame(1, $this->alerts(Notification::TYPE_TASK_FAILED));
    }

    public function testRevokedGoogleAccessIsNotAlertedTwice(): void
    {
        $this->defaultService();
        $this->calendar()->failListingWith(new GoogleAuthRevokedException());
        for ($i = 0; $i < 4; ++$i) {
            $this->runTask('app:sync-google-pull');
        }
        self::assertSame(1, $this->alerts(Notification::TYPE_GOOGLE_AUTH_REVOKED));
        self::assertSame(0, $this->alerts(Notification::TYPE_TASK_FAILED));
    }

    public function testOverlappingRunIsSkipped(): void
    {
        $params = $this->em->getConnection()->getParams();
        $other = DriverManager::getConnection($params);
        self::assertTrue((bool) $other->fetchOne('SELECT pg_try_advisory_lock(?)', [ScheduledTaskMonitor::lockKey('app:sync-log-purge')]));
        try {
            $code = $this->runTask('app:sync-log-purge', $display);
        } finally {
            $other->fetchOne('SELECT pg_advisory_unlock(?)', [ScheduledTaskMonitor::lockKey('app:sync-log-purge')]);
            $other->close();
        }
        self::assertSame(113, $code, 'commande désactivée');
        self::assertStringContainsString('passage ignoré', $display);
        self::assertStringNotContainsString('supprimé', $display, 'la tâche n\'a rien fait');
        self::assertSame(ScheduledTaskRun::STATUS_SKIPPED, $this->last('app:sync-log-purge')->getStatus());
    }

    public function testDiagnosticPageAndDashboardShowTasks(): void
    {
        $this->calendar()->failWritesWith(new \RuntimeException('Google indisponible'));
        $this->runTask('app:google-watch');
        $this->login($this->reload($this->admin));
        $this->client->request('GET', '/admin/sync-status');
        self::assertSelectorTextContains('.task-monitor', 'Renouvellement du webhook Google');
        self::assertSelectorTextContains('.task-monitor', 'Échec');
        self::assertSelectorTextContains('.task-monitor', 'jamais');
        self::assertSelectorTextNotContains('.task-monitor', 'Remise à zéro de la démo', 'tâche de la démo absente du vrai site');
        $this->client->request('GET', '/admin');
        self::assertSelectorTextContains('.dash-todo', 'tâche planifiée en échec');
    }

    /**
     * Lance la commande en déclenchant les VRAIS événements console (COMMAND, ERROR,
     * TERMINATE) par le répartiteur de l'application, comme le fait bin/console.
     * (ApplicationTester n'est pas utilisé : il fait sortir les données du test de
     * la transaction annulée en fin de test.).
     */
    private function runTask(string $command, ?string &$display = null): int
    {
        $app = new Application(self::$kernel);
        $cmd = $app->find($command);
        $input = new ArrayInput(['command' => $command]);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $event = new ConsoleCommandEvent($cmd, $input, $output);
        $dispatcher->dispatch($event, ConsoleEvents::COMMAND);
        if (!$event->commandShouldRun()) {
            $code = ConsoleCommandEvent::RETURN_CODE_DISABLED;
        } else {
            try {
                $code = $cmd->run($input, $output);
            } catch (\Throwable $e) {
                $dispatcher->dispatch(new ConsoleErrorEvent($input, $output, $e, $cmd), ConsoleEvents::ERROR);
                $code = 1;
            }
        }
        $dispatcher->dispatch(new ConsoleTerminateEvent($cmd, $input, $output, $code), ConsoleEvents::TERMINATE);
        $display = $output->fetch();

        return $code;
    }

    private function last(string $command): ScheduledTaskRun
    {
        $this->em->clear();

        return $this->em->getRepository(ScheduledTaskRun::class)->findOneBy(['command' => $command], ['id' => 'DESC']);
    }

    private function alerts(string $type): int
    {
        return count($this->em->getRepository(Notification::class)->findBy(['recipient' => $this->admin->getId(), 'type' => $type]));
    }

    private function defaultService(): void
    {
        $s = new CleaningService();
        $s->setName(GoogleSyncService::DEFAULT_SERVICE_NAME);
        $s->setDuration(120);
        $this->em->persist($s);
        $this->em->flush();
    }
}
