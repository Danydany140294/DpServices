<?php

namespace App\Entity;

use App\Repository\CleaningServiceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: CleaningServiceRepository::class)]
class CleaningService
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $name = null;

    #[ORM\Column]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(1440)]
    private ?int $duration = null;

    /**
     * LOT 3 : modèle de checklist de la prestation, une tâche par ligne « Pièce : tâche ».
     * Copié dans chaque mission à sa validation (MissionChecklistItem) : le changer ne modifie
     * pas les missions déjà validées ou commencées.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 8000)]
    private ?string $checklistTemplate = null;

    /**
     * @var Collection<int, CleaningRequest>
     */
    #[ORM\OneToMany(targetEntity: CleaningRequest::class, mappedBy: 'service')]
    private Collection $cleaningRequests;

    /** Plus de 90 m², ménage approfondi : pas de durée fixe, l'admin la fixe pour chaque mission en planifiant. */
    #[ORM\Column(name: 'duree_a_fixer', options: ['default' => false])]
    private bool $dureeAFixer = false;

    public function __construct()
    {
        $this->cleaningRequests = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getDuration(): ?int
    {
        return $this->duration;
    }

    public function setDuration(int $duration): static
    {
        $this->duration = $duration;

        return $this;
    }

    /**
     * @return Collection<int, CleaningRequest>
     */
    public function getCleaningRequests(): Collection
    {
        return $this->cleaningRequests;
    }

    public function addCleaningRequest(CleaningRequest $cleaningRequest): static
    {
        if (!$this->cleaningRequests->contains($cleaningRequest)) {
            $this->cleaningRequests->add($cleaningRequest);
            $cleaningRequest->setService($this);
        }

        return $this;
    }

    public function removeCleaningRequest(CleaningRequest $cleaningRequest): static
    {
        if ($this->cleaningRequests->removeElement($cleaningRequest)) {
            // set the owning side to null (unless already changed)
            if ($cleaningRequest->getService() === $this) {
                $cleaningRequest->setService(null);
            }
        }

        return $this;
    }

    public function getChecklistTemplate(): ?string
    {
        return $this->checklistTemplate;
    }

    public function setChecklistTemplate(?string $v): static
    {
        $v = null === $v ? null : trim($v);
        $this->checklistTemplate = '' === $v ? null : $v;

        return $this;
    }

    public function isDureeAFixer(): bool
    {
        return $this->dureeAFixer;
    }

    public function setDureeAFixer(bool $dureeAFixer): static
    {
        $this->dureeAFixer = $dureeAFixer;

        return $this;
    }

    /** Libellé pour les listes : « Nom (1 h 30) » ou « Nom (durée fixée en planifiant) ». */
    public function getLibelleDuree(): string
    {
        if ($this->dureeAFixer) {
            return $this->name.' (durée fixée en planifiant)';
        }
        $m = (int) $this->duration;

        return $this->name.' ('.($m < 60 ? $m.' min' : intdiv($m, 60).' h'.($m % 60 ? sprintf(' %02d', $m % 60) : '')).')';
    }
}
