<?php

namespace App\Entity;

use App\Repository\MissionPhotoRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * LOT 3 : photo de fin de ménage. Fichier HORS de public/ (var/uploads/missions), réencodé, sans
 * métadonnées. client_id : identifiant donné par le téléphone, unique par mission, pour qu'un renvoi
 * depuis la file hors ligne ne crée jamais de doublon.
 */
#[ORM\Entity(repositoryClass: MissionPhotoRepository::class)]
#[ORM\Table(name: 'mission_photo')]
#[ORM\UniqueConstraint(name: 'uniq_mission_photo_client', columns: ['mission_id', 'client_id'])]
class MissionPhoto
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CleaningRequest $mission;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $uploader;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $room;

    #[ORM\Column(length: 64)]
    private string $filename;

    #[ORM\Column(length: 64)]
    private string $clientId;

    #[ORM\Column]
    private int $width;

    #[ORM\Column]
    private int $height;

    #[ORM\Column]
    private int $size;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(CleaningRequest $mission, ?User $uploader, ?string $room, string $filename, string $clientId, int $width, int $height, int $size, \DateTimeImmutable $createdAt)
    {
        $this->mission = $mission;
        $this->uploader = $uploader;
        $this->room = null === $room || '' === trim($room) ? null : mb_substr(trim($room), 0, 80);
        $this->filename = $filename;
        $this->clientId = $clientId;
        $this->width = $width;
        $this->height = $height;
        $this->size = $size;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMission(): CleaningRequest
    {
        return $this->mission;
    }

    public function getUploader(): ?User
    {
        return $this->uploader;
    }

    public function getRoom(): ?string
    {
        return $this->room;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
