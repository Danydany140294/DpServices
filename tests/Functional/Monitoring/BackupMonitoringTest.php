<?php

namespace App\Tests\Functional\Monitoring;

use App\Entity\Notification;
use App\Entity\ScheduledTaskRun;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Session 4, point B10 : la sauvegarde quotidienne (script de l'hôte) signale son
 * résultat ; une tâche horaire alerte les administrateurs si la dernière
 * sauvegarde réussie a plus de 26 h (une alerte par série, pas une par heure).
 */
final class BackupMonitoringTest extends AppWebTestCase
{
    /** @param array<string, mixed> $args */
    private function runTask(string $command, array $args = []): int
    {
        $app = new Application(self::$kernel);
        $cmd = $app->find($command);
        $input = new ArrayInput(['command' => $command] + $args);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->dispatch(new ConsoleCommandEvent($cmd, $input, $output), ConsoleEvents::COMMAND);
        $code = $cmd->run($input, $output);
        $dispatcher->dispatch(new ConsoleTerminateEvent($cmd, $input, $output, $code), ConsoleEvents::TERMINATE);

        return $code;
    }

    private function last(string $command): ScheduledTaskRun
    {
        $this->em->clear();

        return $this->em->getRepository(ScheduledTaskRun::class)->findOneBy(['command' => $command], ['id' => 'DESC']);
    }

    private function alerts(): int
    {
        return count($this->em->getRepository(Notification::class)->findBy(['type' => Notification::TYPE_TASK_FAILED]));
    }

    private function pastBackup(string $ago): void
    {
        $at = new \DateTimeImmutable($ago);
        $run = new ScheduledTaskRun('app:backup:record', $at);
        $run->finish(ScheduledTaskRun::STATUS_SUCCESS, 0, 1000, 'sauvegarde ancienne', $at);
        $this->em->persist($run);
        $this->em->flush();
    }

    public function testRecordOkAndFailed(): void
    {
        $this->createUser('ROLE_ADMIN');
        self::assertSame(0, $this->runTask('app:backup:record', ['status' => 'ok', '--detail' => 'base 2 Mo, fichiers 5 Mo, copie externe : oui']));
        $ok = $this->last('app:backup:record');
        self::assertSame(ScheduledTaskRun::STATUS_SUCCESS, $ok->getStatus());
        self::assertStringContainsString('copie externe : oui', (string) $ok->getMessage());

        self::assertSame(1, $this->runTask('app:backup:record', ['status' => 'failed', '--detail' => 'disque presque plein']));
        $ko = $this->last('app:backup:record');
        self::assertSame(ScheduledTaskRun::STATUS_FAILURE, $ko->getStatus());
        self::assertStringContainsString('disque presque plein', (string) $ko->getMessage(), 'motif lisible, pas seulement « code de sortie 1 »');
        self::assertSame(1, $this->alerts());
    }

    public function testCheckAlertsOnceWhenLastBackupIsOlderThan26Hours(): void
    {
        $this->createUser('ROLE_ADMIN');
        $this->pastBackup('-27 hours');
        self::assertSame(1, $this->runTask('app:backup:check'));
        self::assertStringContainsString('26 h', (string) $this->last('app:backup:check')->getMessage());
        self::assertSame(1, $this->alerts());
        self::assertSame(1, $this->runTask('app:backup:check'));
        self::assertSame(1, $this->alerts(), 'une seule alerte par série');

        // Une nouvelle sauvegarde réussie termine la série.
        $this->runTask('app:backup:record', ['status' => 'ok']);
        self::assertSame(0, $this->runTask('app:backup:check'));
        self::assertSame(ScheduledTaskRun::STATUS_SUCCESS, $this->last('app:backup:check')->getStatus());
    }

    public function testRecentBackupIsFineAndNoBackupAtAllAlerts(): void
    {
        $this->createUser('ROLE_ADMIN');
        self::assertSame(1, $this->runTask('app:backup:check'), 'aucune sauvegarde : alerte');
        self::assertStringContainsString('Aucune sauvegarde', (string) $this->last('app:backup:check')->getMessage());

        $this->pastBackup('-25 hours');
        self::assertSame(0, $this->runTask('app:backup:check'));
    }

    public function testFailedBackupAfterSuccessIsStillLateOnlyAfter26Hours(): void
    {
        $this->pastBackup('-2 hours');
        $this->runTask('app:backup:record', ['status' => 'failed', '--detail' => 'copie externe impossible']);
        self::assertSame(0, $this->runTask('app:backup:check'), 'la dernière RÉUSSIE date de 2 h');
    }

    public function testShownOnTheTaskScreenOfTheRealSiteOnly(): void
    {
        $this->pastBackup('-1 hour');
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/sync-status');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-task="app:backup:record"]'));
        self::assertCount(1, $crawler->filter('[data-task="app:backup:check"]'));
    }
}
