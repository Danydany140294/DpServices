<?php

namespace App\Entity;

use App\Repository\GoogleWatchChannelRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Canal de notification « push » enregistré auprès de Google (décision 6).
 * Google l'expire au bout de 7 jours au plus : la commande app:google-watch
 * le renouvelle.
 */
#[ORM\Entity(repositoryClass: GoogleWatchChannelRepository::class)]
class GoogleWatchChannel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $channelId;

    #[ORM\Column(length: 255)]
    private string $resourceId;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private bool $active = true;

    public function __construct(string $channelId, string $resourceId, \DateTimeImmutable $expiresAt)
    {
        $this->channelId = $channelId;
        $this->resourceId = $resourceId;
        $this->expiresAt = $expiresAt;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannelId(): string
    {
        return $this->channelId;
    }

    public function getResourceId(): string
    {
        return $this->resourceId;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }
}
