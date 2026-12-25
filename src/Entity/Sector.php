<?php

namespace App\Entity;

use App\Repository\SectorRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Lot 2 (partie 6, point 7) : secteur géré dans l'administration, avec son fuseau horaire.
 * Le nom est celui écrit dans « secteur » des logements et des agents (comparé sans accents ni majuscules).
 * Le fuseau sert à tout ce qui dépend de l'heure locale du logement (« aujourd'hui », codes d'accès, annulation…).
 */
#[ORM\Entity(repositoryClass: SectorRepository::class)]
#[UniqueEntity(fields: ['name'], message: 'Ce secteur existe déjà.')]
class Sector
{
    public const TIMEZONES = [
        'Europe/Paris' => 'France métropolitaine (Europe/Paris)',
        'Indian/Reunion' => 'La Réunion (Indian/Reunion)',
    ];
    public const DEFAULT_TIMEZONE = 'Europe/Paris';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80, unique: true)]
    #[Assert\NotBlank(message: 'Indiquez le nom du secteur.')]
    #[Assert\Length(max: 80)]
    private string $name = '';

    #[ORM\Column(length: 40)]
    #[Assert\Choice(choices: ['Europe/Paris', 'Indian/Reunion'], message: 'Fuseau horaire non proposé.')]
    private string $timezone = self::DEFAULT_TIMEZONE;

    public function __construct(string $name = '', string $timezone = self::DEFAULT_TIMEZONE)
    {
        $this->name = $name;
        $this->timezone = $timezone;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getTimezoneLabel(): string
    {
        return self::TIMEZONES[$this->timezone] ?? $this->timezone;
    }

    /** Forme de comparaison : minuscules, sans accents ni espaces autour. */
    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));

        return strtr($value, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);
    }
}
