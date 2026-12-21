<?php

namespace App\Entity;

use App\Repository\ProspectOppositionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Liste d'opposition à la prospection (décision 5).
 *
 * Seule l'empreinte SHA-256 de l'e-mail ou du téléphone normalisé est gardée :
 * l'opposition survit à la suppression du prospect et à sa réimportation,
 * sans conserver la donnée personnelle elle-même.
 */
#[ORM\Entity(repositoryClass: ProspectOppositionRepository::class)]
class ProspectOpposition
{
    public const KIND_EMAIL = 'email';
    public const KIND_PHONE = 'phone';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $valueHash;

    #[ORM\Column(length: 10)]
    private string $kind;

    /** lien de désinscription, bouton admin… */
    #[ORM\Column(length: 30)]
    private string $source;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $valueHash, string $kind, string $source)
    {
        $this->valueHash = $valueHash;
        $this->kind = $kind;
        $this->source = $source;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getValueHash(): string
    {
        return $this->valueHash;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
