<?php

namespace App\Entity;

use App\Repository\ActivityLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ActivityLogRepository::class)]
class ActivityLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private ?string $action = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\ManyToOne]
    private ?User $author = null;

    /** Partie 2 g : objet concerné, ex. « Mission n° 12 », « Utilisateur n° 4 ». */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $subject = null;

    /**
     * Partie 2 g : champs changés, ancienne et nouvelle valeur (secrets masqués).
     *
     * @var list<array{field: string, old: ?string, new: ?string}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $changes = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAction(): ?string
    {
        return $this->action;
    }

    public function setAction(string $action): static
    {
        $this->action = $action;

        return $this;
    }

    public function getDescription(): ?string
    {
        // Session 3, point 18 : anciennes lignes « PENDING → CANCELLED » traduites à l'affichage.
        return \App\Service\StatusVocabulary::translate($this->description);
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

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

    public function getAuthor(): ?User
    {
        return $this->author;
    }

    public function setAuthor(?User $author): static
    {
        $this->author = $author;

        return $this;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function setSubject(?string $subject): static
    {
        $this->subject = null === $subject ? null : mb_substr($subject, 0, 120);

        return $this;
    }

    /** @return list<array{field: string, old: ?string, new: ?string}> */
    public function getChanges(): array
    {
        // Session 3, point 3 : masque aussi, à la lecture, les lignes écrites avant
        // que les consignes ne soient protégées (elles pouvaient contenir un code).
        $changes = \App\Service\ActivityLogService::sanitize($this->changes ?? []);
        foreach ($changes as $i => $c) {
            if (preg_match('/statut|status/i', (string) $c['field'])) {
                $changes[$i]['old'] = \App\Service\StatusVocabulary::value($c['old']);
                $changes[$i]['new'] = \App\Service\StatusVocabulary::value($c['new']);
            }
        }

        return $changes;
    }

    /** @param list<array{field: string, old: ?string, new: ?string}> $changes */
    public function setChanges(array $changes): static
    {
        $this->changes = [] === $changes ? null : $changes;

        return $this;
    }
}
