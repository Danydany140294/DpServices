<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * LOT 8 : réglages de la vitrine publique (Paramètres → Vitrine). Une seule ligne (id = 1).
 * Tout champ vide n'est pas affiché. Rien n'est inventé dans le code : textes, prestations, prix,
 * zone, horaires et mentions légales viennent de l'administrateur. Les coordonnées (téléphone, e-mail,
 * adresse, SIRET) restent dans CompanySettings, pour ne pas les saisir deux fois.
 */
#[ORM\Entity]
#[ORM\Table(name: 'vitrine')]
class Vitrine
{
    public const SINGLE_ID = 1;
    public const MAX_PRESTATIONS = 6;
    public const MAX_POURQUOI = 3;
    public const POURQUOI_MAX_CAR = 160;
    /** Textes proposés dans le formulaire (jamais publiés tant que l'administrateur ne les a pas enregistrés). */
    public const POURQUOI_PROPOSES = [
        'Disponibles : une question, un imprévu, nous répondons.',
        'Réactifs : une réponse dans la journée.',
        'Une équipe de confiance : un travail soigné et contrôlé à chaque passage.',
    ];

    #[ORM\Id]
    #[ORM\Column]
    private int $id = self::SINGLE_ID;

    /** Décoché par défaut : la vitrine n'est visible que par l'administrateur (aperçu, non indexé). */
    #[ORM\Column(options: ['default' => false])]
    private bool $publiee = false;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $titre = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $accroche = null;

    /** @var list<array{nom: string, texte: ?string, prix: ?string}> */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $prestations = [];

    /** Codes postaux ou débuts de code postal, séparés par des virgules ou des espaces (« 34000, 34070, 30 »). Vide : pas de vérification. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $zoneCodesPostaux = null;

    /** Phrase lisible par le visiteur (« Montpellier et alentours »). */
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $zoneTexte = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $horaires = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $delaiReponse = null;

    /**
     * Lot 11, partie 4 : « Pourquoi nous », jusqu'à 3 points écrits par l'administrateur. Vide : section cachée.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $pourquoi = [];

    // Mentions légales (loi pour la confiance dans l'économie numérique, article 6).
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $editeur = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $formeCapital = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $rcs = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $directeurPublication = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $hebergeurNom = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $hebergeurAdresse = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $hebergeurTelephone = null;

    /** Avant / après : noms des fichiers ré-encodés (public/uploads/site/paire). Vide : la section n'apparaît pas. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $paireAvant = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $paireApres = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $paireLegende = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function isPubliee(): bool
    {
        return $this->publiee;
    }

    public function setPubliee(bool $v): static
    {
        $this->publiee = $v;

        return $this;
    }

    public function getTitre(): ?string
    {
        return $this->titre;
    }

    public function setTitre(?string $v): static
    {
        $this->titre = self::clean($v, 120);

        return $this;
    }

    public function getAccroche(): ?string
    {
        return $this->accroche;
    }

    public function setAccroche(?string $v): static
    {
        $this->accroche = self::clean($v, 300);

        return $this;
    }

    /** @return list<array{nom: string, texte: ?string, prix: ?string}> */
    public function getPrestations(): array
    {
        return $this->prestations;
    }

    /** @param iterable<mixed> $lignes lignes du formulaire ; une ligne sans nom est ignorée */
    public function setPrestations(iterable $lignes): static
    {
        $out = [];
        foreach ($lignes as $l) {
            if (!\is_array($l)) {
                continue;
            }
            $nom = self::clean(\is_string($l['nom'] ?? null) ? $l['nom'] : null, 80);
            if (null === $nom) {
                continue;
            }
            $out[] = [
                'nom' => $nom,
                'texte' => self::clean(\is_string($l['texte'] ?? null) ? $l['texte'] : null, 400),
                'prix' => self::clean(\is_string($l['prix'] ?? null) ? $l['prix'] : null, 80),
            ];
            if (\count($out) >= self::MAX_PRESTATIONS) {
                break;
            }
        }
        $this->prestations = $out;

        return $this;
    }

    public function getZoneCodesPostaux(): ?string
    {
        return $this->zoneCodesPostaux;
    }

    public function setZoneCodesPostaux(?string $v): static
    {
        $codes = self::codes($v);
        $this->zoneCodesPostaux = [] === $codes ? null : implode(', ', $codes);

        return $this;
    }

    /** @return list<string> codes ou débuts de codes (2 à 5 chiffres), sans doublon */
    public function getZoneCodes(): array
    {
        return self::codes($this->zoneCodesPostaux);
    }

    public function getZoneTexte(): ?string
    {
        return $this->zoneTexte;
    }

    public function setZoneTexte(?string $v): static
    {
        $this->zoneTexte = self::clean($v, 200);

        return $this;
    }

    public function getHoraires(): ?string
    {
        return $this->horaires;
    }

    public function setHoraires(?string $v): static
    {
        $this->horaires = self::clean($v, 200);

        return $this;
    }

    public function getDelaiReponse(): ?string
    {
        return $this->delaiReponse;
    }

    public function setDelaiReponse(?string $v): static
    {
        $this->delaiReponse = self::clean($v, 120);

        return $this;
    }

    /**
     * Phrase du formulaire de devis. « Dans la journée » donne « Réponse dans la journée » ; un texte qui
     * commence déjà par « Réponse » est gardé tel quel (jamais « Réponse Réponse »). Sans point final doublé.
     */
    public function getPhraseReponse(): ?string
    {
        $t = rtrim((string) $this->delaiReponse, " .\u{00A0}");
        if ('' === $t) {
            return null;
        }
        if (1 === preg_match('/^r[ée]ponse\b/iu', $t)) {
            return mb_strtoupper(mb_substr($t, 0, 1)).mb_substr($t, 1);
        }
        // Minuscule seulement pour un mot ordinaire (« Dans ») : un sigle (« SMS ») reste en capitales.
        $premier = mb_substr($t, 0, 1);
        $second = mb_substr($t, 1, 1);
        if ('' !== $second && $second === mb_strtolower($second) && $second !== mb_strtoupper($second)) {
            $premier = mb_strtolower($premier);
        }

        return 'Réponse '.$premier.mb_substr($t, 1);
    }

    /** @return list<string> */
    public function getPourquoi(): array
    {
        return array_values(array_filter($this->pourquoi, static fn (string $p): bool => '' !== $p));
    }

    /** @param array<mixed> $points */
    public function setPourquoi(array $points): static
    {
        $propres = [];
        foreach ($points as $p) {
            $p = \is_string($p) ? self::clean($p, self::POURQUOI_MAX_CAR) : null;
            if (null !== $p && \count($propres) < self::MAX_POURQUOI) {
                $propres[] = $p;
            }
        }
        $this->pourquoi = $propres;

        return $this;
    }

    public function getEditeur(): ?string
    {
        return $this->editeur;
    }

    public function setEditeur(?string $v): static
    {
        $this->editeur = self::clean($v, 200);

        return $this;
    }

    public function getFormeCapital(): ?string
    {
        return $this->formeCapital;
    }

    public function setFormeCapital(?string $v): static
    {
        $this->formeCapital = self::clean($v, 200);

        return $this;
    }

    public function getRcs(): ?string
    {
        return $this->rcs;
    }

    public function setRcs(?string $v): static
    {
        $this->rcs = self::clean($v, 200);

        return $this;
    }

    public function getDirecteurPublication(): ?string
    {
        return $this->directeurPublication;
    }

    public function setDirecteurPublication(?string $v): static
    {
        $this->directeurPublication = self::clean($v, 200);

        return $this;
    }

    public function getHebergeurNom(): ?string
    {
        return $this->hebergeurNom;
    }

    public function setHebergeurNom(?string $v): static
    {
        $this->hebergeurNom = self::clean($v, 200);

        return $this;
    }

    public function getHebergeurAdresse(): ?string
    {
        return $this->hebergeurAdresse;
    }

    public function setHebergeurAdresse(?string $v): static
    {
        $this->hebergeurAdresse = self::clean($v, 300);

        return $this;
    }

    public function getHebergeurTelephone(): ?string
    {
        return $this->hebergeurTelephone;
    }

    public function setHebergeurTelephone(?string $v): static
    {
        $this->hebergeurTelephone = self::clean($v, 40);

        return $this;
    }

    public function getPaireAvant(): ?string
    {
        return $this->paireAvant;
    }

    public function getPaireApres(): ?string
    {
        return $this->paireApres;
    }

    public function setPaire(?string $avant, ?string $apres): static
    {
        $this->paireAvant = $avant;
        $this->paireApres = $apres;

        return $this;
    }

    public function hasPaire(): bool
    {
        return null !== $this->paireAvant && null !== $this->paireApres;
    }

    public function getPaireLegende(): ?string
    {
        return $this->paireLegende;
    }

    public function setPaireLegende(?string $v): static
    {
        $this->paireLegende = self::clean($v, 200);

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

    /** @return list<string> */
    private static function codes(?string $v): array
    {
        preg_match_all('/\b\d{2,5}\b/', (string) $v, $m);

        return array_values(array_unique($m[0]));
    }

    private static function clean(?string $v, int $max): ?string
    {
        $v = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');

        return '' === $v ? null : mb_substr($v, 0, $max);
    }
}
