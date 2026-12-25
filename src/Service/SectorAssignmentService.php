<?php

namespace App\Service;

use App\Entity\Property;
use App\Entity\User;
use App\Repository\SectorRepository;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * Service d'affectation automatique d'un salarié à une mission,
 * basé sur le secteur géographique du bien (Property).
 *
 * Règle métier : 1 salarié fixe par secteur. Lot 2 : les secteurs (Nimes, Montpellier au départ)
 * sont gérés dans l'administration (table sector) ; si la table est vide, les deux secteurs d'origine servent.
 *
 * Logique de résolution du secteur d'un bien :
 *   1. Si Property.sector est renseigné, on l'utilise directement.
 *   2. Sinon, on déduit le secteur depuis Property.city (sans accent, insensible à la casse).
 *   3. Si aucun secteur n'est déterminable, aucune affectation automatique n'est faite.
 *
 * NOTE IMPORTANTE : la comparaison des secteurs (Property.sector <-> User.sector)
 * est volontairement insensible à la casse et aux accents, car les données existantes
 * ne sont pas uniformes (ex: User.sector = "nimes" en minuscule, alors que le secteur
 * "canonique" utilisé ailleurs dans le code est "Nimes"). On compare donc toujours
 * des versions normalisées, plutôt que d'imposer une casse stricte en base.
 */
class SectorAssignmentService
{
    /** Secteurs d'origine, utilisés seulement si aucun secteur n'est enregistré. */
    private const DEFAULT_SECTORS = ['nimes' => 'Nimes', 'montpellier' => 'Montpellier'];

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly LoggerInterface $logger,
        private readonly SectorRepository $sectors,
    ) {
    }

    /**
     * Détermine le secteur d'un bien : sector si renseigné, sinon déduit de city.
     * Retourne toujours la forme canonique (ex: "Nimes"), peu importe la casse d'origine.
     */
    public function resolveSector(Property $property): ?string
    {
        if (!empty($property->getSector())) {
            return $this->canonicalizeSector($property->getSector());
        }

        $city = $property->getCity();
        if (empty($city)) {
            return null;
        }

        return $this->guessSectorFromText($city);
    }

    /**
     * Déduit un secteur à partir d'un texte libre (ex : titre d'un événement Google
     * comme "Ménage Nîmes" ou "Ménage immeuble Nîmes (appartement 1 et 3)").
     * Recherche la présence d'un mot-clé de secteur connu dans le texte,
     * insensible à la casse et aux accents. Retourne la forme canonique.
     */
    public function guessSectorFromText(string $text): ?string
    {
        $normalized = $this->normalize($text);

        foreach ($this->keywordToSector() as $keyword => $sector) {
            if (str_contains($normalized, $keyword)) {
                return $sector;
            }
        }

        return null;
    }

    /**
     * Ramène un secteur quelconque (ex: "nimes", "NIMES", "Nîmes") à sa forme canonique
     * ("Nimes"). Retourne la valeur d'origine si elle ne correspond à aucun secteur connu.
     */
    private function canonicalizeSector(string $sector): string
    {
        $normalized = $this->normalize($sector);

        return $this->keywordToSector()[$normalized] ?? $sector;
    }

    /**
     * Trouve le salarié (User) rattaché à un secteur donné, en comparant
     * de façon insensible à la casse et aux accents (voir note de classe).
     * Retourne null si aucun salarié n'est trouvé pour ce secteur,
     * ou si plusieurs salariés partagent le même secteur (cas ambigu, log d'alerte).
     */
    public function findCleanerForSector(string $sector): ?User
    {
        $targetNormalized = $this->normalize($sector);

        // findBy() est sensible à la casse en SQL standard : on filtre nous-mêmes
        // en PHP après récupération de tous les salariés ayant un secteur renseigné,
        // ce qui reste très léger (faible volume d'utilisateurs).
        //
        // IMPORTANT : le champ "sector" existe aussi bien sur les cleaners que sur
        // les owners (ex: Julien et Manon peuvent avoir sector="Nimes" pour indiquer
        // la localisation de leur bien). On ne veut affecter QUE des salariés
        // (ROLE_CLEANER) aux missions, jamais un propriétaire par erreur — d'où le
        // filtre explicite sur les rôles ci-dessous.
        $allCleaners = array_filter(
            $this->userRepository->createQueryBuilder('u')
                ->where('u.sector IS NOT NULL')
                ->getQuery()
                ->getResult(),
            fn (User $user) => in_array('ROLE_CLEANER', $user->getRoles(), true)
        );

        $matches = array_values(array_filter(
            $allCleaners,
            fn (User $user) => $this->normalize((string) $user->getSector()) === $targetNormalized
        ));

        if (0 === count($matches)) {
            $this->logger->warning('SectorAssignmentService: aucun salarié trouvé pour le secteur', [
                'sector' => $sector,
            ]);

            return null;
        }

        if (count($matches) > 1) {
            $this->logger->warning('SectorAssignmentService: plusieurs salariés trouvés pour le même secteur, le premier est utilisé', [
                'sector' => $sector,
                'nb_users' => count($matches),
            ]);
        }

        return $matches[0];
    }

    /**
     * Détermine et retourne directement le salarié à affecter pour un bien donné.
     * Combine resolveSector() + findCleanerForSector().
     */
    public function findCleanerForProperty(Property $property): ?User
    {
        $sector = $this->resolveSector($property);

        if (null === $sector) {
            $this->logger->warning('SectorAssignmentService: secteur indéterminable pour le bien', [
                'property_id' => $property->getId(),
                'property_name' => $property->getName(),
                'city' => $property->getCity(),
            ]);

            return null;
        }

        return $this->findCleanerForSector($sector);
    }

    /** @return array<string, string> nom normalisé => nom du secteur */
    private function keywordToSector(): array
    {
        $map = [];
        foreach ($this->sectors->byNormalizedName() as $key => $sector) {
            $map[$key] = $sector->getName();
        }

        return [] === $map ? self::DEFAULT_SECTORS : $map;
    }

    /**
     * Normalise une chaîne pour la comparaison : minuscules, sans accents, sans espaces superflus.
     */
    private function normalize(string $value): string
    {
        $value = trim($value);
        $value = mb_strtolower($value);

        $transliteration = [
            'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ];

        return strtr($value, $transliteration);
    }
}
