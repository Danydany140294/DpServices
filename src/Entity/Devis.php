<?php

namespace App\Entity;

use App\Repository\DevisRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: DevisRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_devis_numero', columns: ['numero'])]
#[ORM\Index(name: 'idx_devis_status_envoi', columns: ['status', 'sent_at'])]
class Devis
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'devis')]
    private ?Lead $lead = null;

    #[ORM\Column]
    #[Assert\PositiveOrZero]
    private ?float $total = null;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    private ?float $discount = null;

    #[ORM\Column(length: 20)]
    private ?string $status = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    /** Session 4, point A2 : relances automatiques (2 au plus). */
    #[ORM\Column(options: ['default' => 0])]
    private int $reminderCount = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstReminderAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $secondReminderAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reminderStoppedAt = null;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $reminderStopReason = null;

    /** Partie 2 a (28/12/2026) : numéro DEV-AAAA-NNN (les devis plus anciens n'en ont pas : « N° 12 »). */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $numero = null;

    /** Date de validité figée à la création (anciens devis : date + durée réglée dans Paramètres). */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $valableJusquAu = null;

    /** Conditions copiées depuis Paramètres à la création : changer les réglages ne modifie pas un devis fait. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $conditions = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $logementAdresse = null;

    #[ORM\Column(nullable: true)]
    private ?int $logementSurface = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $datePrevue = null;

    public function getReminderCount(): int
    {
        return $this->reminderCount;
    }

    public function getFirstReminderAt(): ?\DateTimeImmutable
    {
        return $this->firstReminderAt;
    }

    public function getSecondReminderAt(): ?\DateTimeImmutable
    {
        return $this->secondReminderAt;
    }

    public function markReminderSent(\DateTimeImmutable $at): static
    {
        if (0 === $this->reminderCount) {
            $this->firstReminderAt = $at;
        } else {
            $this->secondReminderAt = $at;
        }
        ++$this->reminderCount;

        return $this;
    }

    public function getReminderStoppedAt(): ?\DateTimeImmutable
    {
        return $this->reminderStoppedAt;
    }

    public function getReminderStopReason(): ?string
    {
        return $this->reminderStopReason;
    }

    public function stopReminders(string $reason, ?\DateTimeImmutable $at = null): static
    {
        if (null === $this->reminderStoppedAt) {
            $this->reminderStoppedAt = $at ?? new \DateTimeImmutable();
            $this->reminderStopReason = mb_substr($reason, 0, 160);
        }

        return $this;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function setSentAt(?\DateTimeImmutable $sentAt): static
    {
        $this->sentAt = $sentAt;

        return $this;
    }

    /**
     * @var Collection<int, DevisLigne>
     */
    #[ORM\OneToMany(targetEntity: DevisLigne::class, mappedBy: 'devis', orphanRemoval: true)]
    private Collection $devisLignes;

    public function __construct()
    {
        $this->devisLignes = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLead(): ?Lead
    {
        return $this->lead;
    }

    public function setLead(?Lead $lead): static
    {
        $this->lead = $lead;

        return $this;
    }

    public function getTotal(): ?float
    {
        return $this->total;
    }

    public function setTotal(float $total): static
    {
        $this->total = $total;

        return $this;
    }

    public function getDiscount(): ?float
    {
        return $this->discount;
    }

    public function setDiscount(?float $discount): static
    {
        $this->discount = $discount;

        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;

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

    /**
     * @return Collection<int, DevisLigne>
     */
    public function getDevisLignes(): Collection
    {
        return $this->devisLignes;
    }

    public function addDevisLigne(DevisLigne $devisLigne): static
    {
        if (!$this->devisLignes->contains($devisLigne)) {
            $this->devisLignes->add($devisLigne);
            $devisLigne->setDevis($this);
        }

        return $this;
    }

    public function removeDevisLigne(DevisLigne $devisLigne): static
    {
        if ($this->devisLignes->removeElement($devisLigne)) {
            // set the owning side to null (unless already changed)
            if ($devisLigne->getDevis() === $this) {
                $devisLigne->setDevis(null);
            }
        }

        return $this;
    }

    public function getNumero(): ?string
    {
        return $this->numero;
    }

    public function setNumero(?string $v): static
    {
        $this->numero = $v;

        return $this;
    }

    public function getValableJusquAu(): ?\DateTimeImmutable
    {
        return $this->valableJusquAu;
    }

    public function setValableJusquAu(?\DateTimeImmutable $v): static
    {
        $this->valableJusquAu = $v;

        return $this;
    }

    public function getConditions(): ?string
    {
        return $this->conditions;
    }

    public function setConditions(?string $v): static
    {
        $this->conditions = $v;

        return $this;
    }

    public function getLogementAdresse(): ?string
    {
        return $this->logementAdresse;
    }

    public function setLogementAdresse(?string $v): static
    {
        $this->logementAdresse = $v;

        return $this;
    }

    public function getLogementSurface(): ?int
    {
        return $this->logementSurface;
    }

    public function setLogementSurface(?int $v): static
    {
        $this->logementSurface = $v;

        return $this;
    }

    public function getDatePrevue(): ?\DateTimeImmutable
    {
        return $this->datePrevue;
    }

    public function setDatePrevue(?\DateTimeImmutable $v): static
    {
        $this->datePrevue = $v;

        return $this;
    }

    /** Numéro affiché : DEV-AAAA-NNN, ou « N° 12 » pour un devis d'avant la numérotation. */
    public function getNumeroAffiche(): string
    {
        return $this->numero ?? 'N° '.$this->id;
    }
}
