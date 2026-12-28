<?php

namespace App\Entity;

use App\Repository\LeadRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: LeadRepository::class)]
// SUITE B12 : index pour les listes, « À faire aujourd'hui » et les chiffres (2 000 prospects et plus).
#[ORM\Index(name: 'idx_lead_status_suivi', columns: ['status', 'next_follow_up'])]
#[ORM\Index(name: 'idx_lead_source_cree', columns: ['source', 'created_at'])]
#[ORM\Index(name: 'idx_lead_score', columns: ['score'])]
class Lead
{
    /** Seuls statuts autorisés (liste blanche, validée côté serveur). */
    public const STATUSES = ['NEW', 'CONTACTED', 'DISCUSSION', 'QUOTE_SENT', 'TO_FOLLOW_UP', 'CLIENT', 'LOST'];

    /** Décision 5 : seule une entreprise (professionnel) peut recevoir de la prospection. */
    public const TYPE_PROFESSIONAL = 'professional';
    public const TYPE_INDIVIDUAL = 'individual';
    public const TYPE_UNKNOWN = 'unknown';
    public const TYPES = [self::TYPE_PROFESSIONAL, self::TYPE_INDIVIDUAL, self::TYPE_UNKNOWN];

    /** Partie 5 : demande de la vitrine hors zone. Statut à part, jamais prospecté, hors du tableau de suivi. */
    public const STATUS_HORS_ZONE = 'OUT_OF_AREA';
    public const ALL_STATUSES = [...self::STATUSES, self::STATUS_HORS_ZONE];

    public static function isValidStatus(?string $status): bool
    {
        return in_array($status, self::STATUSES, true);
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $companyName = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $contactName = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    private ?string $phone = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Email]
    #[Assert\Length(max: 255)]
    private ?string $email = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private ?string $city = null;

    #[ORM\Column(length: 50, nullable: true)]
    #[Assert\Length(max: 50)]
    private ?string $source = null;

    #[ORM\Column]
    private ?int $score = null;

    #[ORM\Column(length: 20)]
    #[Assert\Choice(choices: self::ALL_STATUSES)]
    private ?string $status = null;

    #[ORM\Column(length: 20, options: ['default' => 'unknown'])]
    #[Assert\Choice(choices: self::TYPES)]
    private string $prospectType = self::TYPE_UNKNOWN;

    /** « Ne plus contacter » : bouton admin ou lien de désinscription. */
    #[ORM\Column(options: ['default' => false])]
    private bool $doNotContact = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: true)]
    #[Assert\Length(max: 255)]
    private ?string $website = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 0, max: 5)]
    private ?float $googleRating = null;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    private ?int $googleReviews = null;

    #[ORM\Column]
    private ?bool $hasAirbnb = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTime $nextFollowUp = null;

    /** SUITE B2 : libellé de la prochaine action (« Rappeler », « Envoyer un devis »…), avec la date nextFollowUp. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $nextAction = null;

    /** SUITE B2 : raison obligatoire quand le prospect passe « Perdu ». */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $lostReason = null;

    #[ORM\ManyToOne(inversedBy: 'leads')]
    private ?LeadCategory $category = null;

    /**
     * @var Collection<int, LeadActivity>
     */
    #[ORM\OneToMany(targetEntity: LeadActivity::class, mappedBy: 'lead', orphanRemoval: true)]
    private Collection $leadActivities;

    /**
     * @var Collection<int, Devis>
     */
    #[ORM\OneToMany(targetEntity: Devis::class, mappedBy: 'lead')]
    private Collection $devis;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->score = 0;
        $this->status = 'NEW';
        $this->hasAirbnb = false;
        $this->leadActivities = new ArrayCollection();
        $this->devis = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProspectType(): string
    {
        return $this->prospectType;
    }

    public function setProspectType(string $prospectType): static
    {
        $this->prospectType = $prospectType;

        return $this;
    }

    public function isDoNotContact(): bool
    {
        return $this->doNotContact;
    }

    public function setDoNotContact(bool $doNotContact): static
    {
        $this->doNotContact = $doNotContact;

        return $this;
    }

    public function getCompanyName(): ?string
    {
        return $this->companyName;
    }

    public function setCompanyName(string $companyName): static
    {
        $this->companyName = $companyName;

        return $this;
    }

    public function getContactName(): ?string
    {
        return $this->contactName;
    }

    public function setContactName(?string $contactName): static
    {
        $this->contactName = $contactName;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): static
    {
        $this->phone = $phone;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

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

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getScore(): ?int
    {
        return $this->score;
    }

    public function setScore(int $score): static
    {
        $this->score = $score;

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

    public function getWebsite(): ?string
    {
        return $this->website;
    }

    public function setWebsite(?string $website): static
    {
        $this->website = $website;

        return $this;
    }

    public function getGoogleRating(): ?float
    {
        return $this->googleRating;
    }

    public function setGoogleRating(?float $googleRating): static
    {
        $this->googleRating = $googleRating;

        return $this;
    }

    public function getGoogleReviews(): ?int
    {
        return $this->googleReviews;
    }

    public function setGoogleReviews(?int $googleReviews): static
    {
        $this->googleReviews = $googleReviews;

        return $this;
    }

    public function hasAirbnb(): ?bool
    {
        return $this->hasAirbnb;
    }

    public function setHasAirbnb(bool $hasAirbnb): static
    {
        $this->hasAirbnb = $hasAirbnb;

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

    public function getNextFollowUp(): ?\DateTime
    {
        return $this->nextFollowUp;
    }

    public function setNextFollowUp(?\DateTime $nextFollowUp): static
    {
        $this->nextFollowUp = $nextFollowUp;

        return $this;
    }

    public function getCategory(): ?LeadCategory
    {
        return $this->category;
    }

    public function setCategory(?LeadCategory $category): static
    {
        $this->category = $category;

        return $this;
    }

    /**
     * @return Collection<int, LeadActivity>
     */
    public function getLeadActivities(): Collection
    {
        return $this->leadActivities;
    }

    public function addLeadActivity(LeadActivity $leadActivity): static
    {
        if (!$this->leadActivities->contains($leadActivity)) {
            $this->leadActivities->add($leadActivity);
            $leadActivity->setLead($this);
        }

        return $this;
    }

    public function removeLeadActivity(LeadActivity $leadActivity): static
    {
        if ($this->leadActivities->removeElement($leadActivity)) {
            // set the owning side to null (unless already changed)
            if ($leadActivity->getLead() === $this) {
                $leadActivity->setLead(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Devis>
     */
    public function getDevis(): Collection
    {
        return $this->devis;
    }

    public function addDevi(Devis $devi): static
    {
        if (!$this->devis->contains($devi)) {
            $this->devis->add($devi);
            $devi->setLead($this);
        }

        return $this;
    }

    public function removeDevi(Devis $devi): static
    {
        if ($this->devis->removeElement($devi)) {
            // set the owning side to null (unless already changed)
            if ($devi->getLead() === $this) {
                $devi->setLead(null);
            }
        }

        return $this;
    }

    public function getNextAction(): ?string
    {
        return $this->nextAction;
    }

    public function setNextAction(?string $nextAction): static
    {
        $this->nextAction = null !== $nextAction && '' !== trim($nextAction) ? mb_substr(trim($nextAction), 0, 120) : null;

        return $this;
    }

    public function getLostReason(): ?string
    {
        return $this->lostReason;
    }

    public function setLostReason(?string $lostReason): static
    {
        $this->lostReason = null !== $lostReason && '' !== trim($lostReason) ? mb_substr(trim($lostReason), 0, 255) : null;

        return $this;
    }
}
