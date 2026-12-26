<?php

namespace App\Entity;

use App\Repository\CleaningRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: CleaningRequestRepository::class)]
// Session 4, point A3 : un événement Google ne peut être rattaché qu'à une seule mission (les valeurs vides restent permises).
#[ORM\UniqueConstraint(name: 'uniq_cleaning_request_google_event', columns: ['google_event_id'])]
class CleaningRequest
{
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_VALIDATED = 'VALIDATED';
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_CANCELLED = 'CANCELLED';
    /** Terminée par l'agent, en attente de la validation finale de l'admin (décision 11). */
    public const STATUS_AWAITING_VALIDATION = 'AWAITING_VALIDATION';
    /** Modification venue de Google en attente (ancien circuit, conservé pour les données existantes). */
    public const STATUS_PENDING_MODIFICATION = 'pending_modification';

    /** Libellés affichés : seul endroit où un statut est traduit (Twig : |mission_status). */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Demande à valider',
        self::STATUS_VALIDATED => 'Validée',
        self::STATUS_AWAITING_VALIDATION => 'Fin à valider',
        self::STATUS_COMPLETED => 'Terminée',
        self::STATUS_CANCELLED => 'Annulée',
        self::STATUS_PENDING_MODIFICATION => 'Modification à examiner',
    ];

    /**
     * Libellés vus par l'agent : une demande pas encore validée n'est pas « à valider » par lui
     * (test iPhone du LOT 3). Les autres statuts gardent le libellé commun.
     */
    public const AGENT_STATUS_LABELS = [
        self::STATUS_PENDING => 'En attente de confirmation',
        self::STATUS_PENDING_MODIFICATION => 'En attente de confirmation',
    ];

    /** LOT 5 : libellés vus par le propriétaire (il ne valide rien lui-même). */
    public const OWNER_STATUS_LABELS = [
        self::STATUS_PENDING => 'En attente de confirmation',
        self::STATUS_PENDING_MODIFICATION => 'En attente de confirmation',
        self::STATUS_AWAITING_VALIDATION => 'Contrôle en cours',
    ];

    public static function ownerStatusLabel(?string $status): string
    {
        return self::OWNER_STATUS_LABELS[$status] ?? self::statusLabel($status);
    }

    public static function agentStatusLabel(?string $status): string
    {
        return self::AGENT_STATUS_LABELS[$status] ?? self::statusLabel($status);
    }

    public static function statusLabel(?string $status): string
    {
        return self::STATUS_LABELS[$status] ?? 'Statut inconnu';
    }

    public function getStatusLabel(): string
    {
        return self::statusLabel($this->status);
    }

    /**
     * Date et heure prévues, à l'heure locale du logement. Le fuseau vient de son secteur
     * (voir App\Service\Time\LocalTime::scheduledAt) ; sans précision : Europe/Paris.
     */
    public function getScheduledAt(?\DateTimeZone $zone = null): ?\DateTimeImmutable
    {
        if (null === $this->scheduledDate) {
            return null;
        }

        return new \DateTimeImmutable($this->scheduledDate->format('Y-m-d').' '.($this->scheduledTime?->format('H:i:s') ?? '00:00:00'), $zone ?? new \DateTimeZone('Europe/Paris'));
    }

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_VALIDATED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_AWAITING_VALIDATION,
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private ?\DateTime $scheduledDate = null;

    #[ORM\Column(type: Types::TIME_MUTABLE)]
    private ?\DateTime $scheduledTime = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 2000)]
    private ?string $comment = null;

    #[ORM\Column(length: 40)]
    #[Assert\Choice(choices: [self::STATUS_PENDING, self::STATUS_VALIDATED, self::STATUS_COMPLETED, self::STATUS_CANCELLED, self::STATUS_AWAITING_VALIDATION, self::STATUS_PENDING_MODIFICATION])]
    private ?string $status = null;

    #[ORM\ManyToOne(inversedBy: 'cleaningRequests')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Property $property = null;

    #[ORM\ManyToOne(inversedBy: 'cleaningRequests')]
    #[ORM\JoinColumn(nullable: false)]
    private ?CleaningService $service = null;

    #[ORM\ManyToOne(inversedBy: 'cleaningRequests')]
    private ?User $assignedCleaner = null;

    // ---- Champs de synchronisation Google Calendar (V3) ----

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $googleEventId = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTime $lastSyncAt = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $syncSource = null;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $syncStatus = null;

    /** Dernière modification faite dans l'application (sert à départager un conflit avec Google). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $localChangedAt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $needsConfirmation = false;

    // ---- Champs de gestion des conflits (V3 - Semaine 4) ----

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTime $pendingScheduledDate = null;

    #[ORM\Column(type: Types::TIME_MUTABLE, nullable: true)]
    private ?\DateTime $pendingScheduledTime = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $pendingComment = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $syncInProgress = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTime $openedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTime $assignedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTime $reminderSentAt = null;

    /** Partie 2 e : heure réelle de début, enregistrée par le serveur (bouton « Commencer »). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    /** Partie 2 e : heure réelle de fin, enregistrée par le serveur (bouton « Terminer »). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /** LOT 3 : mission urgente (case réservée à l'admin) : badge et place en tête de la journée de l'agent. */
    #[ORM\Column(options: ['default' => false])]
    private bool $urgent = false;

    /** LOT 3 : raison donnée par l'agent quand des tâches ne sont pas cochées ou qu'il manque des photos. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $finishReason = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 1000)]
    private ?string $finishNote = null;

    /** LOT 3 : moment où la checklist a été copiée dans la mission (à sa validation), même vide. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $checklistCopiedAt = null;

    /**
     * LOT 3 : moment où la mission est devenue « terminée » (fin validée par l'admin), posé par
     * MissionCompletedAtListener. Sert à effacer les photos de fin 90 jours après la validation.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    /** A3 (27/12/2026) : ouverture « Votre logement est prêt » déjà montrée au propriétaire (une seule fois par ménage). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ownerReadyShownAt = null;

    /** A3 : photos de ce ménage ouvertes par le propriétaire (la carte dorée de l'accueil disparaît ensuite). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ownerPhotosSeenAt = null;

    /** Durée de cette seule mission, fixée par l'admin (vide : durée de la prestation). */
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 15, max: 720, notInRangeMessage: 'La durée doit être comprise entre 15 minutes et 12 heures.')]
    private ?int $dureeMinutes = null;

    public function getOwnerReadyShownAt(): ?\DateTimeImmutable
    {
        return $this->ownerReadyShownAt;
    }

    public function setOwnerReadyShownAt(?\DateTimeImmutable $at): static
    {
        $this->ownerReadyShownAt = $at;

        return $this;
    }

    public function getOwnerPhotosSeenAt(): ?\DateTimeImmutable
    {
        return $this->ownerPhotosSeenAt;
    }

    public function setOwnerPhotosSeenAt(?\DateTimeImmutable $at): static
    {
        $this->ownerPhotosSeenAt = $at;

        return $this;
    }

    public function getCompletedAt(): ?\DateTimeImmutable
    {
        return $this->completedAt;
    }

    public function setCompletedAt(?\DateTimeImmutable $completedAt): static
    {
        $this->completedAt = $completedAt;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getScheduledDate(): ?\DateTime
    {
        return $this->scheduledDate;
    }

    public function setScheduledDate(?\DateTime $scheduledDate): static
    {
        $this->scheduledDate = $scheduledDate;

        return $this;
    }

    public function getScheduledTime(): ?\DateTime
    {
        return $this->scheduledTime;
    }

    public function setScheduledTime(?\DateTime $scheduledTime): static
    {
        $this->scheduledTime = $scheduledTime;

        return $this;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function setComment(?string $comment): static
    {
        $this->comment = $comment;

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

    public function isCancelled(): bool
    {
        return self::STATUS_CANCELLED === $this->status;
    }

    public function getProperty(): ?Property
    {
        return $this->property;
    }

    public function setProperty(?Property $property): static
    {
        $this->property = $property;

        return $this;
    }

    public function getService(): ?CleaningService
    {
        return $this->service;
    }

    public function setService(?CleaningService $service): static
    {
        $this->service = $service;

        return $this;
    }

    public function getAssignedCleaner(): ?User
    {
        return $this->assignedCleaner;
    }

    public function setAssignedCleaner(?User $assignedCleaner): static
    {
        $this->assignedCleaner = $assignedCleaner;

        return $this;
    }

    public function getGoogleEventId(): ?string
    {
        return $this->googleEventId;
    }

    public function setGoogleEventId(?string $googleEventId): static
    {
        // Vide = pas d'événement : enregistré NULL, ce qui laisse l'index unique les accepter en nombre.
        $this->googleEventId = (null === $googleEventId || '' === trim($googleEventId)) ? null : $googleEventId;

        return $this;
    }

    public function getLastSyncAt(): ?\DateTime
    {
        return $this->lastSyncAt;
    }

    public function setLastSyncAt(?\DateTime $lastSyncAt): static
    {
        $this->lastSyncAt = $lastSyncAt;

        return $this;
    }

    public function getSyncSource(): ?string
    {
        return $this->syncSource;
    }

    public function setSyncSource(?string $syncSource): static
    {
        $this->syncSource = $syncSource;

        return $this;
    }

    public function getSyncStatus(): ?string
    {
        return $this->syncStatus;
    }

    public function getLocalChangedAt(): ?\DateTimeImmutable
    {
        return $this->localChangedAt;
    }

    public function setLocalChangedAt(?\DateTimeImmutable $localChangedAt): static
    {
        $this->localChangedAt = $localChangedAt;

        return $this;
    }

    public function setSyncStatus(?string $syncStatus): static
    {
        $this->syncStatus = $syncStatus;

        return $this;
    }

    public function isNeedsConfirmation(): bool
    {
        return $this->needsConfirmation;
    }

    public function setNeedsConfirmation(bool $needsConfirmation): static
    {
        $this->needsConfirmation = $needsConfirmation;

        return $this;
    }

    public function getPendingScheduledDate(): ?\DateTime
    {
        return $this->pendingScheduledDate;
    }

    public function setPendingScheduledDate(?\DateTime $pendingScheduledDate): static
    {
        $this->pendingScheduledDate = $pendingScheduledDate;

        return $this;
    }

    public function getPendingScheduledTime(): ?\DateTime
    {
        return $this->pendingScheduledTime;
    }

    public function setPendingScheduledTime(?\DateTime $pendingScheduledTime): static
    {
        $this->pendingScheduledTime = $pendingScheduledTime;

        return $this;
    }

    public function getPendingComment(): ?string
    {
        return $this->pendingComment;
    }

    public function setPendingComment(?string $pendingComment): static
    {
        $this->pendingComment = $pendingComment;

        return $this;
    }

    public function isSyncInProgress(): bool
    {
        return $this->syncInProgress;
    }

    public function setSyncInProgress(bool $syncInProgress): static
    {
        $this->syncInProgress = $syncInProgress;

        return $this;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function setStartedAt(?\DateTimeImmutable $startedAt): static
    {
        $this->startedAt = $startedAt;

        return $this;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?\DateTimeImmutable $finishedAt): static
    {
        $this->finishedAt = $finishedAt;

        return $this;
    }

    /** Durée réelle en minutes, si début et fin sont connus. */
    public function getRealMinutes(): ?int
    {
        if (null === $this->startedAt || null === $this->finishedAt) {
            return null;
        }

        return intdiv($this->finishedAt->getTimestamp() - $this->startedAt->getTimestamp(), 60);
    }

    public function getOpenedAt(): ?\DateTime
    {
        return $this->openedAt;
    }

    public function setOpenedAt(?\DateTime $openedAt): static
    {
        $this->openedAt = $openedAt;

        return $this;
    }

    public function getAssignedAt(): ?\DateTime
    {
        return $this->assignedAt;
    }

    public function setAssignedAt(?\DateTime $assignedAt): static
    {
        $this->assignedAt = $assignedAt;

        return $this;
    }

    public function getReminderSentAt(): ?\DateTime
    {
        return $this->reminderSentAt;
    }

    public function setReminderSentAt(?\DateTime $reminderSentAt): static
    {
        $this->reminderSentAt = $reminderSentAt;

        return $this;
    }

    public function isUrgent(): bool
    {
        return $this->urgent;
    }

    public function setUrgent(bool $urgent): static
    {
        $this->urgent = $urgent;

        return $this;
    }

    public function getFinishReason(): ?string
    {
        return $this->finishReason;
    }

    public function setFinishReason(?string $v): static
    {
        $this->finishReason = $v;

        return $this;
    }

    public function getFinishNote(): ?string
    {
        return $this->finishNote;
    }

    public function setFinishNote(?string $v): static
    {
        $v = null === $v ? null : trim($v);
        $this->finishNote = null === $v || '' === $v ? null : mb_substr($v, 0, 1000);

        return $this;
    }

    public function getChecklistCopiedAt(): ?\DateTimeImmutable
    {
        return $this->checklistCopiedAt;
    }

    public function setChecklistCopiedAt(?\DateTimeImmutable $v): static
    {
        $this->checklistCopiedAt = $v;

        return $this;
    }

    public function getDureeMinutes(): ?int
    {
        return $this->dureeMinutes;
    }

    public function setDureeMinutes(?int $dureeMinutes): static
    {
        $this->dureeMinutes = $dureeMinutes;

        return $this;
    }

    /** Durée retenue pour le planning : celle de la mission, sinon celle de la prestation ; null si inconnue (à fixer). */
    public function getDureeEffective(): ?int
    {
        if (null !== $this->dureeMinutes) {
            return $this->dureeMinutes;
        }
        $s = $this->service;
        if (null === $s || $s->isDureeAFixer()) {
            return null;
        }

        return $s->getDuration() ?: null;
    }
}
