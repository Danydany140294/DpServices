<?php

namespace App\Entity;

use App\Repository\NotificationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: NotificationRepository::class)]
class Notification
{
    public const TYPE_MISSION_ASSIGNED = 'mission_assigned';
    public const TYPE_MODIFICATION_PENDING = 'modification_pending';
    public const TYPE_MISSION_CANCELLED = 'mission_cancelled';
    public const TYPE_MISSION_REMINDER = 'mission_reminder';
    public const TYPE_MISSION_COMPLETED = 'mission_completed';
    public const TYPE_USER_DEACTIVATED = 'user_deactivated';
    public const TYPE_MISSION_AWAITING_VALIDATION = 'mission_awaiting_validation';
    public const TYPE_MISSION_REJECTED = 'mission_rejected';
    public const TYPE_GOOGLE_CHANGE = 'google_change';
    public const TYPE_MISSION_CHANGED = 'mission_changed';
    public const TYPE_MISSION_VALIDATED = 'mission_validated';
    public const TYPE_GOOGLE_AUTH_REVOKED = 'google_auth_revoked';
    public const TYPE_TASK_FAILED = 'scheduled_task_failed';
    public const TYPE_CRITICAL_ERROR = 'critical_error';
    // Partie 2 f : problème signalé par un agent.
    public const TYPE_INCIDENT_REPORTED = 'incident_reported';
    // LOT 3 : fin envoyée avec des tâches non cochées ou des photos manquantes (raison de l'agent).
    public const TYPE_FINISH_WITH_REASON = 'mission_finish_reason';
    public const TYPE_REQUEST_CREATED = 'request_created_by_owner';
    public const TYPE_REQUEST_CANCELLED = 'request_cancelled_by_owner';
    public const TYPE_REQUEST_UPDATED = 'request_updated_by_owner';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $recipient = null;

    #[ORM\Column(length: 30)]
    private ?string $type = null;

    #[ORM\Column(type: Types::TEXT)]
    private ?string $message = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $link = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $isRead = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRecipient(): ?User
    {
        return $this->recipient;
    }

    public function setRecipient(?User $recipient): static
    {
        $this->recipient = $recipient;

        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function setMessage(string $message): static
    {
        $this->message = $message;

        return $this;
    }

    public function getLink(): ?string
    {
        return $this->link;
    }

    public function setLink(?string $link): static
    {
        $this->link = $link;

        return $this;
    }

    public function isRead(): bool
    {
        return $this->isRead;
    }

    public function setIsRead(bool $isRead): static
    {
        $this->isRead = $isRead;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }
}
