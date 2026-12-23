<?php

namespace App\Entity;

use App\Repository\ScheduledTaskRunRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Point E30 : une exécution d'une tâche planifiée (commande lancée par cron).
 * Heures en Europe/Paris (fuseau de l'application).
 */
#[ORM\Entity(repositoryClass: ScheduledTaskRunRepository::class)]
#[ORM\Index(name: 'idx_task_run_command_started', columns: ['command', 'started_at'])]
class ScheduledTaskRun
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILURE = 'failure';
    /** Une exécution précédente tournait encore : celle-ci n'a rien fait. */
    public const STATUS_SKIPPED = 'skipped';
    /** Session 4, point B6 : fonction non configurée ou désactivée (ni succès ni échec, jamais d'alerte). */
    public const STATUS_NOT_CONFIGURED = 'off';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $command;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $durationMs = null;

    #[ORM\Column(length: 10)]
    private string $status = self::STATUS_RUNNING;

    #[ORM\Column(nullable: true)]
    private ?int $exitCode = null;

    /** Motif court, sans secret (classe d'erreur ou code de sortie). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $message = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $alerted = false;

    public function __construct(string $command, \DateTimeImmutable $startedAt, string $status = self::STATUS_RUNNING)
    {
        $this->command = $command;
        $this->startedAt = $startedAt;
        $this->status = $status;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCommand(): string
    {
        return $this->command;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function isAlerted(): bool
    {
        return $this->alerted;
    }

    public function finish(string $status, int $exitCode, int $durationMs, ?string $message, \DateTimeImmutable $at): void
    {
        $this->status = $status;
        $this->exitCode = $exitCode;
        $this->durationMs = $durationMs;
        $this->message = null !== $message ? mb_substr($message, 0, 255) : null;
        $this->finishedAt = $at;
    }

    public function markAlerted(): void
    {
        $this->alerted = true;
    }
}
