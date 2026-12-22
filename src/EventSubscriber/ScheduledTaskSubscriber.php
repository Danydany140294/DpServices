<?php

namespace App\EventSubscriber;

use App\Entity\ScheduledTaskRun;
use App\Service\Monitoring\ScheduledTaskMonitor;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Point E30 : chaque tâche planifiée (ScheduledTaskMonitor::TASKS) est suivie
 * automatiquement, quelle que soit la façon dont elle est lancée (cron ou à la main).
 */
final class ScheduledTaskSubscriber implements EventSubscriberInterface
{
    /** @var array<string, array{run: ScheduledTaskRun, t0: float, error: ?\Throwable}> */
    private array $current = [];

    public function __construct(private readonly ScheduledTaskMonitor $monitor)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onCommand', -100],
            ConsoleEvents::ERROR => 'onError',
            ConsoleEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $name = (string) $event->getCommand()?->getName();
        if (!ScheduledTaskMonitor::isMonitored($name) || $event->getInput()->hasParameterOption(['--help', '-h'], true)) {
            return;
        }
        $run = $this->monitor->start($name);
        if (null === $run) {
            $event->getOutput()->writeln('<comment>Une exécution précédente de cette tâche tourne encore : passage ignoré.</comment>');
            $event->disableCommand();

            return;
        }
        $this->current[$name] = ['run' => $run, 't0' => microtime(true), 'error' => null];
    }

    public function onError(ConsoleErrorEvent $event): void
    {
        $name = (string) $event->getCommand()?->getName();
        if (isset($this->current[$name])) {
            $this->current[$name]['error'] = $event->getError();
        }
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $name = (string) $event->getCommand()?->getName();
        if (!isset($this->current[$name])) {
            return;
        }
        ['run' => $run, 't0' => $t0, 'error' => $error] = $this->current[$name];
        unset($this->current[$name]);
        $this->monitor->finish($run, $event->getExitCode(), (int) round((microtime(true) - $t0) * 1000), $error);
    }
}
