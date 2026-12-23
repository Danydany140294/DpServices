<?php

namespace App\Entity;

use App\Repository\ProspectionSendRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Traçabilité de chaque tentative d'envoi de prospection (décision 5) :
 * envoyé, simulé, bloqué (et pourquoi) ou en erreur.
 */
#[ORM\Entity(repositoryClass: ProspectionSendRepository::class)]
#[ORM\Index(columns: ['channel', 'created_at'])]
class ProspectionSend
{
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_SMS = 'sms';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_SIMULATED = 'simulated';
    public const STATUS_BLOCKED = 'blocked';
    public const STATUS_ERROR = 'error';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Lead $lead = null;

    #[ORM\Column(length: 10)]
    private string $channel;

    #[ORM\Column(length: 12)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reason = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $subject = null;

    /** Empreintes de l'e-mail et du téléphone au moment de l'envoi (pour l'opposition). */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $emailHash = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $phoneHash = null;

    /** manual, group, auto (commande planifiée), relance (relance de devis, session 4) */
    #[ORM\Column(length: 10)]
    private string $origin;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(?Lead $lead, string $channel, string $origin)
    {
        $this->lead = $lead;
        $this->channel = $channel;
        $this->origin = $origin;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLead(): ?Lead
    {
        return $this->lead;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getEmailHash(): ?string
    {
        return $this->emailHash;
    }

    public function getPhoneHash(): ?string
    {
        return $this->phoneHash;
    }

    public function getOrigin(): string
    {
        return $this->origin;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setOutcome(string $status, ?string $reason = null): static
    {
        $this->status = $status;
        $this->reason = null === $reason ? null : mb_substr($reason, 0, 255);

        return $this;
    }

    public function setSubject(?string $subject): static
    {
        $this->subject = null === $subject ? null : mb_substr($subject, 0, 255);

        return $this;
    }

    public function setHashes(?string $emailHash, ?string $phoneHash): static
    {
        $this->emailHash = $emailHash;
        $this->phoneHash = $phoneHash;

        return $this;
    }
}
