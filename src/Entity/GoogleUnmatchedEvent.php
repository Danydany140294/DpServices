<?php

namespace App\Entity;

use App\Repository\GoogleUnmatchedEventRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Événement Google qui n'a pas pu être rattaché à un logement (décision 12).
 * Affiché dans l'écran de diagnostic de la synchronisation.
 */
#[ORM\Entity(repositoryClass: GoogleUnmatchedEventRepository::class)]
class GoogleUnmatchedEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255, unique: true)]
    private string $googleEventId;

    #[ORM\Column(length: 255)]
    private string $summary = '';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(length: 255)]
    private string $reason = '';

    #[ORM\Column]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeenAt;

    public function __construct(string $googleEventId)
    {
        $this->googleEventId = $googleEventId;
        $this->firstSeenAt = new \DateTimeImmutable();
        $this->lastSeenAt = $this->firstSeenAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGoogleEventId(): string
    {
        return $this->googleEventId;
    }

    public function getSummary(): string
    {
        return $this->summary;
    }

    public function getStartsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getFirstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function refresh(string $summary, ?\DateTimeImmutable $startsAt, string $reason): void
    {
        $this->summary = mb_substr($summary, 0, 255);
        $this->startsAt = $startsAt;
        $this->reason = mb_substr($reason, 0, 255);
        $this->lastSeenAt = new \DateTimeImmutable();
    }
}
