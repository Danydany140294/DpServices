<?php

namespace App\Service\Sector;

use App\Entity\Sector;
use App\Repository\SectorRepository;

/**
 * Partie 5 (27/12/2026) : choix « Secteur » des formulaires logement et utilisateur, tirés de
 * Réglages → Secteurs et fuseaux (avant : Montpellier et Nîmes écrits dans le code, donc un secteur
 * ajouté, comme La Réunion, ne pouvait pas être choisi). La valeur enregistrée reste le nom simplifié
 * (minuscules, sans accent), comme avant. Une valeur déjà enregistrée hors de la liste reste proposée :
 * modifier une fiche n'efface jamais son secteur sans le dire.
 */
final class SecteurChoix
{
    public function __construct(private readonly SectorRepository $sectors)
    {
    }

    /** @return array<string, string> libellé => valeur */
    public function choix(?string $actuel = null): array
    {
        $out = [];
        foreach ($this->sectors->findAllOrdered() as $s) {
            $out[$s->getName()] = Sector::normalize($s->getName());
        }
        if (null !== $actuel && '' !== trim($actuel) && !\in_array($actuel, $out, true)) {
            $out[ucfirst($actuel)] = $actuel;
        }

        return $out;
    }
}
