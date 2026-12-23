<?php

namespace App\Tests\Functional\Monitoring;

use App\Entity\Notification;
use App\Entity\ScheduledTaskRun;
use App\Service\AppMode;
use App\Service\Google\GoogleConfiguration;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Session 4, point B6 : une fonction non configurée se termine proprement, état « non configuré », aucune alerte. */
final class NotConfiguredTasksTest extends AppWebTestCase
{
    private function runTask(string $command): int
    {
        $app = new Application(self::$kernel);
        $cmd = $app->find($command);
        $input = new ArrayInput(['command' => $command]);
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

    private function google(string $webhookUrl, string $token, bool $simulated, string $refreshToken = ''): void
    {
        static::getContainer()->set(GoogleConfiguration::class, new GoogleConfiguration(
            new AppMode(false, $simulated), 'client-id', 'secret', $refreshToken, $token, $webhookUrl,
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function unconfigured(): iterable
    {
        yield 'webhook Google sans adresse' => ['app:google-watch'];
        yield 'synchronisation Google sans jeton' => ['app:sync-google-pull'];
        yield 'rapports mensuels désactivés' => ['app:owner-reports:send-monthly'];
        yield 'relances de devis désactivées' => ['app:quote-reminders:send'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unconfigured')]
    public function testEndsCleanlyWithoutAlert(string $command): void
    {
        $this->createUser('ROLE_ADMIN');
        $this->google('', '', false);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(0, $this->runTask($command), 'aucun code d\'erreur');
        }
        $run = $this->last($command);
        self::assertSame(ScheduledTaskRun::STATUS_NOT_CONFIGURED, $run->getStatus());
        self::assertNotEmpty($run->getMessage(), 'raison notée');
        self::assertSame(0, $this->em->getRepository(Notification::class)->count(['type' => Notification::TYPE_TASK_FAILED]));

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/sync-status');
        self::assertStringContainsString('Non configurée', $crawler->filter('[data-task="'.$command.'"]')->text());
        self::assertCount(0, $crawler->filter('[data-task="'.$command.'"].table-danger'));
    }

    public function testMisconfiguredWebhookStillFails(): void
    {
        $this->google('http://pas-https.test/webhook', str_repeat('a', 40), false);
        self::assertSame(1, $this->runTask('app:google-watch'), 'une adresse renseignée mais invalide est une vraie erreur');
        self::assertSame(ScheduledTaskRun::STATUS_FAILURE, $this->last('app:google-watch')->getStatus());
    }

    public function testNotConfiguredBreaksAFailureStreak(): void
    {
        // Un échec précédent (configuration invalide), puis la fonction est retirée : la série d'échecs s'arrête.
        $failed = new ScheduledTaskRun('app:google-watch', new \DateTimeImmutable('-1 day'));
        $failed->finish(ScheduledTaskRun::STATUS_FAILURE, 1, 10, 'Code de sortie 1', new \DateTimeImmutable('-1 day'));
        $this->em->persist($failed);
        $this->em->flush();
        $repo = static::getContainer()->get(\App\Repository\ScheduledTaskRunRepository::class);
        self::assertCount(1, $repo->findCurrentFailureStreak('app:google-watch'));
        $this->google('', '', false);
        $this->runTask('app:google-watch');
        self::assertCount(0, $repo->findCurrentFailureStreak('app:google-watch'));
    }
}
