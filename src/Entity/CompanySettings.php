<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Partie 2 a : coordonnées de l'entreprise, modifiables par l'admin, utilisées
 * sur le devis PDF et dans les e-mails. Une seule ligne (id = 1).
 * AUCUNE clé d'API ni aucun secret ici : ils restent dans l'environnement.
 */
#[ORM\Entity]
#[ORM\Table(name: 'company_settings')]
class CompanySettings
{
    public const SINGLE_ID = 1;

    /** Valeurs utilisées tant que l'admin n'a rien enregistré (celles d'avant la partie 2 a). */
    public const DEFAULTS = [
        'name' => 'DP Services Sud',
        // Aucun numéro dans le code : il se règle seulement dans Paramètres (vide = rien ne s'affiche).
        'phone' => null,
        // Aucune adresse dans le code : elle se règle seulement dans Paramètres (vide = rien ne s'affiche).
        'email' => null,
        'address' => null,
        'siret' => null,
        'tagline' => 'Disponible 7j/7 — Intervention rapide',
        'vatMention' => 'TVA non applicable — Art. 293 B du CGI',
        'quoteValidityDays' => 30,
        'emailSignature' => 'L\'équipe DP Services',
    ];

    #[ORM\Id]
    #[ORM\Column]
    private int $id = self::SINGLE_ID;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name = self::DEFAULTS['name'];

    #[ORM\Column(length: 30, nullable: true)]
    #[Assert\Length(max: 30)]
    #[Assert\Regex(pattern: '/^[0-9+ ().-]*$/', message: 'Numéro de téléphone invalide.')]
    private ?string $phone = self::DEFAULTS['phone'];

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    private ?string $email = self::DEFAULTS['email'];

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $address = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Regex(pattern: '/^[0-9 ]{9,17}$/', message: 'SIREN ou SIRET : 9 ou 14 chiffres.')]
    private ?string $siret = null;

    #[ORM\Column(length: 150, nullable: true)]
    #[Assert\Length(max: 150)]
    private ?string $tagline = self::DEFAULTS['tagline'];

    #[ORM\Column(length: 150, nullable: true)]
    #[Assert\Length(max: 150)]
    private ?string $vatMention = self::DEFAULTS['vatMention'];

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 365)]
    private int $quoteValidityDays = self::DEFAULTS['quoteValidityDays'];

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $emailSignature = self::DEFAULTS['emailSignature'];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    /** Session 4, point A1 : envoi automatique des rapports mensuels le 1er du mois. Désactivé par défaut. */
    #[ORM\Column(options: ['default' => false])]
    private bool $monthlyReportAutoSend = false;

    /** Session 4, point A2 : relances automatiques des devis. Désactivées par défaut. */
    /** SUITE B11 : durée de conservation des prospects sans échange, en mois. Vide = désactivée (par défaut). */
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 6, max: 120)]
    private ?int $prospectConservationMois = null;

    /** SUITE B3 : réglages du score (villes de la zone, points). Lus par App\Service\Acquisition\ReglagesScore. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $scoreReglages = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $quoteReminderEnabled = false;

    #[ORM\Column(options: ['default' => 7])]
    #[Assert\Range(min: 1, max: 90)]
    private int $quoteReminderFirstDays = 7;

    #[ORM\Column(options: ['default' => 14])]
    #[Assert\Range(min: 2, max: 120)]
    #[Assert\Expression('value > this.getQuoteReminderFirstDays()', message: 'La seconde relance doit venir après la première.')]
    private int $quoteReminderSecondDays = 14;

    /**
     * LOT 3 : effacement automatique des photos de fin 90 jours après la validation de la fin
     * (fichier et ligne en base ; gardées si un problème est ouvert sur la mission). Désactivé par défaut.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $missionPhotoPurgeEnabled = false;

    /** Session 4, point B5 : prestation des missions créées depuis Google Agenda. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CleaningService $defaultService = null;

    /** Partie 2 a (28/12/2026) : conditions imprimées sur les devis (copiées dans chaque devis à sa création). */
    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 3000)]
    private ?string $quoteConditions = null;

    /** Partie 5 : e-mail aux administrateurs à chaque demande de la vitrine, en plus de la notification. */
    #[ORM\Column(options: ['default' => true])]
    private bool $vitrineEmailAdmins = true;

    /** Partie 5 : effacer les demandes de la vitrine sans suite 12 mois après le dernier échange (désactivé par défaut). */
    #[ORM\Column(options: ['default' => false])]
    private bool $vitrinePurgeEnabled = false;

    /** Temps de trajet entre deux missions d'un même agent (minutes), pris en compte dans les conflits et l'agent proposé. */
    #[ORM\Column(options: ['default' => 0])]
    #[Assert\Range(min: 0, max: 240, notInRangeMessage: 'Le temps de trajet doit être compris entre 0 et 240 minutes.')]
    private int $tempsTrajetMinutes = 0;

    public function getId(): int
    {
        return $this->id;
    }

    public function isMissionPhotoPurgeEnabled(): bool
    {
        return $this->missionPhotoPurgeEnabled;
    }

    public function setMissionPhotoPurgeEnabled(bool $enabled): static
    {
        $this->missionPhotoPurgeEnabled = $enabled;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(?string $v): static
    {
        $this->name = trim((string) $v);

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $v): static
    {
        $this->phone = self::clean($v);

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $v): static
    {
        $this->email = self::clean($v);

        return $this;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $v): static
    {
        $this->address = self::clean($v);

        return $this;
    }

    public function getSiret(): ?string
    {
        return $this->siret;
    }

    public function setSiret(?string $v): static
    {
        $this->siret = self::clean($v);

        return $this;
    }

    public function getTagline(): ?string
    {
        return $this->tagline;
    }

    public function setTagline(?string $v): static
    {
        $this->tagline = self::clean($v);

        return $this;
    }

    public function getVatMention(): ?string
    {
        return $this->vatMention;
    }

    public function setVatMention(?string $v): static
    {
        $this->vatMention = self::clean($v);

        return $this;
    }

    public function getQuoteValidityDays(): int
    {
        return $this->quoteValidityDays;
    }

    public function setQuoteValidityDays(?int $v): static
    {
        $this->quoteValidityDays = (int) $v;

        return $this;
    }

    public function getEmailSignature(): string
    {
        return $this->emailSignature;
    }

    public function setEmailSignature(?string $v): static
    {
        $this->emailSignature = trim((string) $v);

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $v): static
    {
        $this->updatedAt = $v;

        return $this;
    }

    public function isMonthlyReportAutoSend(): bool
    {
        return $this->monthlyReportAutoSend;
    }

    public function setMonthlyReportAutoSend(bool $v): static
    {
        $this->monthlyReportAutoSend = $v;

        return $this;
    }

    public function getDefaultService(): ?CleaningService
    {
        return $this->defaultService;
    }

    public function setDefaultService(?CleaningService $service): static
    {
        $this->defaultService = $service;

        return $this;
    }

    public function isQuoteReminderEnabled(): bool
    {
        return $this->quoteReminderEnabled;
    }

    public function setQuoteReminderEnabled(bool $v): static
    {
        $this->quoteReminderEnabled = $v;

        return $this;
    }

    public function getQuoteReminderFirstDays(): int
    {
        return $this->quoteReminderFirstDays;
    }

    public function setQuoteReminderFirstDays(?int $v): static
    {
        $this->quoteReminderFirstDays = (int) $v;

        return $this;
    }

    public function getQuoteReminderSecondDays(): int
    {
        return $this->quoteReminderSecondDays;
    }

    public function setQuoteReminderSecondDays(?int $v): static
    {
        $this->quoteReminderSecondDays = (int) $v;

        return $this;
    }

    /** @return array<string, string|int|null> pour comparer avant et après (journal). */
    public function toArray(): array
    {
        return [
            'name' => $this->name, 'phone' => $this->phone, 'email' => $this->email, 'address' => $this->address,
            'siret' => $this->siret, 'tagline' => $this->tagline, 'vatMention' => $this->vatMention,
            'quoteValidityDays' => $this->quoteValidityDays, 'emailSignature' => $this->emailSignature,
            'monthlyReportAutoSend' => $this->monthlyReportAutoSend ? 'oui' : 'non',
            'quoteReminderEnabled' => $this->quoteReminderEnabled ? 'oui' : 'non',
            'defaultService' => $this->defaultService?->getName(),
            'quoteReminderFirstDays' => $this->quoteReminderFirstDays, 'quoteReminderSecondDays' => $this->quoteReminderSecondDays,
        ];
    }

    private static function clean(?string $v): ?string
    {
        $v = trim((string) $v);

        return '' === $v ? null : $v;
    }

    public function getTempsTrajetMinutes(): int
    {
        return $this->tempsTrajetMinutes;
    }

    public function setTempsTrajetMinutes(?int $minutes): static
    {
        $this->tempsTrajetMinutes = max(0, (int) $minutes);

        return $this;
    }

    public function isVitrineEmailAdmins(): bool
    {
        return $this->vitrineEmailAdmins;
    }

    public function setVitrineEmailAdmins(bool $v): static
    {
        $this->vitrineEmailAdmins = $v;

        return $this;
    }

    public function isVitrinePurgeEnabled(): bool
    {
        return $this->vitrinePurgeEnabled;
    }

    public function setVitrinePurgeEnabled(bool $v): static
    {
        $this->vitrinePurgeEnabled = $v;

        return $this;
    }

    public function getQuoteConditions(): ?string
    {
        return $this->quoteConditions;
    }

    public function setQuoteConditions(?string $v): static
    {
        $v = null === $v ? null : trim($v);
        $this->quoteConditions = '' === $v ? null : $v;

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getScoreReglages(): ?array
    {
        return $this->scoreReglages;
    }

    /** @param array<string, mixed>|null $reglages */
    public function setScoreReglages(?array $reglages): static
    {
        $this->scoreReglages = $reglages;

        return $this;
    }

    public function getProspectConservationMois(): ?int
    {
        return $this->prospectConservationMois;
    }

    public function setProspectConservationMois(?int $mois): static
    {
        $this->prospectConservationMois = $mois;

        return $this;
    }
}
