<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * SUITE B7 : modèle d'e-mail ou de SMS, avec des variables entre accolades ({prenom}, {entreprise}…).
 * Voir App\Service\Acquisition\ModelesMessages pour la liste des variables et l'aperçu.
 */
#[ORM\Entity]
#[ORM\Table(name: 'modele_message')]
class ModeleMessage
{
    public const EMAIL = 'email';
    public const SMS = 'sms';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank(message: 'Donnez un nom au modèle.')]
    #[Assert\Length(max: 80)]
    private string $nom = '';

    #[ORM\Column(length: 10)]
    #[Assert\Choice(choices: [self::EMAIL, self::SMS])]
    private string $canal = self::EMAIL;

    #[ORM\Column(length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $objet = null;

    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank(message: 'Le texte du modèle est vide.')]
    #[Assert\Length(max: 5000)]
    private string $corps = '';

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    public function setNom(string $nom): static
    {
        $this->nom = trim($nom);

        return $this;
    }

    public function getCanal(): string
    {
        return $this->canal;
    }

    public function setCanal(string $canal): static
    {
        $this->canal = $canal;

        return $this;
    }

    public function getObjet(): ?string
    {
        return $this->objet;
    }

    public function setObjet(?string $objet): static
    {
        $this->objet = null !== $objet && '' !== trim($objet) ? trim($objet) : null;

        return $this;
    }

    public function getCorps(): string
    {
        return $this->corps;
    }

    public function setCorps(string $corps): static
    {
        $this->corps = trim($corps);

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
