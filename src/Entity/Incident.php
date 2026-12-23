<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Partie 2 f : problème signalé par un agent sur une mission (casse, oubli…).
 * La photo est rangée HORS de public/ (var/uploads/incidents) et n'est servie
 * qu'après contrôle d'accès (IncidentController::photo).
 */
#[ORM\Entity(repositoryClass: \App\Repository\IncidentRepository::class)]
#[ORM\Index(columns: ['status'], name: 'idx_incident_status')]
class Incident
{
    public const TYPES = [
        'breakage' => 'Casse ou dégât',
        'missing' => 'Produit, linge ou matériel manquant',
        'access' => 'Problème d\'accès au logement',
        'dirty' => 'Logement très sale ou état inhabituel',
        'delay' => 'Retard',
        'other' => 'Autre',
    ];
    public const STATUS_OPEN = 'open';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUSES = [
        self::STATUS_OPEN => 'Nouveau',
        self::STATUS_IN_PROGRESS => 'En cours',
        self::STATUS_RESOLVED => 'Résolu',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CleaningRequest $mission = null;

    /** Auteur ; null si le compte a été supprimé (le signalement reste). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $reporter = null;

    #[ORM\Column(length: 20)]
    #[Assert\Choice(choices: ['breakage', 'missing', 'access', 'dirty', 'delay', 'other'])]
    private string $type = 'other';

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(message: 'Décrivez le problème.')]
    #[Assert\Length(max: 2000)]
    private string $description = '';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $photo = null;

    #[ORM\Column(length: 20)]
    private string $status = self::STATUS_OPEN;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 2000)]
    private ?string $resolutionNote = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMission(): ?CleaningRequest
    {
        return $this->mission;
    }

    public function setMission(CleaningRequest $m): static
    {
        $this->mission = $m;

        return $this;
    }

    public function getReporter(): ?User
    {
        return $this->reporter;
    }

    public function setReporter(?User $u): static
    {
        $this->reporter = $u;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $t): static
    {
        $this->type = $t;

        return $this;
    }

    public function getTypeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(?string $d): static
    {
        $this->description = trim((string) $d);

        return $this;
    }

    public function getPhoto(): ?string
    {
        return $this->photo;
    }

    public function setPhoto(?string $p): static
    {
        $this->photo = $p;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $s): static
    {
        $this->status = $s;

        return $this;
    }

    public function getStatusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function getResolutionNote(): ?string
    {
        return $this->resolutionNote;
    }

    public function setResolutionNote(?string $n): static
    {
        $n = trim((string) $n);
        $this->resolutionNote = '' === $n ? null : $n;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function setResolvedAt(?\DateTimeImmutable $d): static
    {
        $this->resolvedAt = $d;

        return $this;
    }
}
