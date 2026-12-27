<?php

namespace App\Entity;

use App\Repository\MissionChecklistItemRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * LOT 3 : une tâche de la checklist d'UNE mission. Copiée du modèle de la prestation et des tâches du
 * logement au moment de la validation : changer le modèle ensuite ne la modifie pas.
 */
#[ORM\Entity(repositoryClass: MissionChecklistItemRepository::class)]
#[ORM\Table(name: 'mission_checklist_item')]
#[ORM\Index(columns: ['mission_id', 'position'], name: 'idx_mission_checklist_position')]
class MissionChecklistItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CleaningRequest $mission;

    #[ORM\Column(length: 80)]
    private string $room;

    #[ORM\Column(length: 160)]
    private string $label;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(options: ['default' => false])]
    private bool $done = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;

    /** Partie 1 b (28/12/2026) : commentaire court de l'agent sur la tâche. Vu seulement par l'admin (Contrôler). */
    public const COMMENT_MAX = 300;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $comment = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $commentedAt = null;

    public function __construct(CleaningRequest $mission, string $room, string $label, int $position)
    {
        $this->mission = $mission;
        $this->room = mb_substr($room, 0, 80);
        $this->label = mb_substr($label, 0, 160);
        $this->position = $position;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMission(): CleaningRequest
    {
        return $this->mission;
    }

    public function getRoom(): string
    {
        return $this->room;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    public function getDoneAt(): ?\DateTimeImmutable
    {
        return $this->doneAt;
    }

    /** Fixe l'état (jamais une bascule) : un renvoi depuis la file hors ligne donne le même résultat. */
    public function setDone(bool $done, \DateTimeImmutable $now): static
    {
        if ($done !== $this->done) {
            $this->done = $done;
            $this->doneAt = $done ? $now : null;
        }

        return $this;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function getCommentedAt(): ?\DateTimeImmutable
    {
        return $this->commentedAt;
    }

    /** Fixe le texte (vide = effacé). Même texte renvoyé deux fois : rien ne change (file hors ligne). */
    public function setComment(?string $comment, \DateTimeImmutable $now): static
    {
        $comment = null === $comment ? null : trim(preg_replace('/\s+/u', ' ', $comment) ?? '');
        $comment = (null === $comment || '' === $comment) ? null : mb_substr($comment, 0, self::COMMENT_MAX);
        if ($comment !== $this->comment) {
            $this->comment = $comment;
            $this->commentedAt = null === $comment ? null : $now;
        }

        return $this;
    }
}
