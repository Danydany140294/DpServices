<?php

namespace App\Entity;

use App\Repository\PropertyRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: PropertyRepository::class)]
class Property
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 7)]
    #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}$/', message: 'Couleur invalide (format #RRGGBB).')]
    private ?string $color = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private ?string $city = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\ManyToOne(inversedBy: 'properties')]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $owner = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $photo = null;

    /**
     * Partie 2 c : codes d'accès (digicode, boîte à clés…), CHIFFRÉS (AccessCodeCipher).
     * Jamais le texte en clair : il ne passe que par le formulaire et l'affichage.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $accessCodesEncrypted = null;

    /** Partie 2 c : consignes non sensibles (stationnement, linge, poubelles…). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 2000)]
    private ?string $instructions = null;

    /** LOT 3 : tâches propres à ce logement, ajoutées au modèle de la prestation (« Pièce : tâche » par ligne). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 4000)]
    private ?string $checklistExtra = null;

    /** LOT 3 : équipements sur place, un par ligne (jamais de mot de passe ici : il irait dans les codes d'accès). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 2000)]
    private ?string $equipment = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $address = null;

    /**
     * @var Collection<int, CleaningRequest>
     */
    #[ORM\OneToMany(targetEntity: CleaningRequest::class, mappedBy: 'property')]
    private Collection $cleaningRequests;

    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    private ?string $sector = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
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

    public function getColor(): ?string
    {
        return $this->color;
    }

    public function setColor(string $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(string $city): static
    {
        $this->city = $city;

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

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): static
    {
        $this->owner = $owner;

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
            $cleaningRequest->setProperty($this);
        }

        return $this;
    }

    public function removeCleaningRequest(CleaningRequest $cleaningRequest): static
    {
        if ($this->cleaningRequests->removeElement($cleaningRequest)) {
            // set the owning side to null (unless already changed)
            if ($cleaningRequest->getProperty() === $this) {
                $cleaningRequest->setProperty(null);
            }
        }

        return $this;
    }

    public function getSector(): ?string
    {
        return $this->sector;
    }

    public function setSector(?string $sector): static
    {
        $this->sector = $sector;

        return $this;
    }

    public function getPhoto(): ?string
    {
        return $this->photo;
    }

    public function setPhoto(?string $photo): static
    {
        $this->photo = $photo;

        return $this;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function getAccessCodesEncrypted(): ?string
    {
        return $this->accessCodesEncrypted;
    }

    public function setAccessCodesEncrypted(?string $value): static
    {
        $this->accessCodesEncrypted = $value;

        return $this;
    }

    public function getInstructions(): ?string
    {
        return $this->instructions;
    }

    public function setInstructions(?string $instructions): static
    {
        $instructions = trim((string) $instructions);
        $this->instructions = '' === $instructions ? null : $instructions;

        return $this;
    }

    public function getChecklistExtra(): ?string
    {
        return $this->checklistExtra;
    }

    public function setChecklistExtra(?string $v): static
    {
        $v = null === $v ? null : trim($v);
        $this->checklistExtra = '' === $v ? null : $v;

        return $this;
    }

    public function getEquipment(): ?string
    {
        return $this->equipment;
    }

    public function setEquipment(?string $v): static
    {
        $v = null === $v ? null : trim($v);
        $this->equipment = '' === $v ? null : $v;

        return $this;
    }

    /** @return list<string> équipements, un par ligne, sans lignes vides */
    public function getEquipmentList(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $this->equipment) ?: []), fn (string $l) => '' !== $l));
    }
}
